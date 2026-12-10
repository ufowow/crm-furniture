<?php

namespace Tests\Feature\Catalog;

use App\Models\Operation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OperationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * The operations reference of the tech card (spec §4.2, addendum №1 §1) and
 * its rights (§6.3, addendum №1 §1.7): the manager uses the screen, the
 * executor and the warehouse roles have no operations.
 */
class OperationsTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_workspace_is_created_with_the_system_work_operation(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/tenants', ['name' => 'Мастерская А']);

        $tenant = Tenant::query()->where('name', 'Мастерская А')->sole();
        $work = $tenant->operations()->where('is_system', true)->sole();

        $this->assertSame('Работа', $work->name);
        $this->assertSame('ч', $work->unit);
        // The default price is the hourly rate of the workspace (addendum №1 §1.4).
        $this->assertSame(100000, $work->price);
        $this->assertSame('internal', $work->kind);
        $this->assertTrue($work->is_active);
    }

    public function test_work_operation_price_comes_from_the_hourly_rate(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $tenant->update(['settings' => ['hourly_rate' => 80000]]);
        $this->setTenantContext($user, $tenant);

        $operation = app(OperationService::class)->ensureWorkOperation($tenant);

        $this->assertSame(80000, $operation->price);
        $this->assertSame(1, $tenant->operations()->where('is_system', true)->count());
    }

    public function test_work_operation_is_created_only_once(): void
    {
        [$user, $tenant] = $this->createWorkspace();
        $this->setTenantContext($user, $tenant);

        $service = app(OperationService::class);
        $first = $service->ensureWorkOperation($tenant);
        $second = $service->ensureWorkOperation($tenant);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Operation::query()->where('is_system', true)->count());
    }

    public function test_operations_are_created_updated_and_deleted(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/operations', [
                'name' => 'Порошковая покраска',
                'unit' => 'м²',
                'price' => 150000,
                'kind' => 'external',
                'note' => 'Подрядчик, минимальный тираж 10 м²',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Порошковая покраска')
            ->assertJsonPath('data.kind', 'external');

        $operation = Operation::query()->where('tenant_id', $tenant->id)->sole();
        $this->assertSame(150000, $operation->price);
        $this->assertSame('Подрядчик, минимальный тираж 10 м²', $operation->note);

        $this->actAsMember($owner, $tenant)
            ->patchJson("/operations/{$operation->id}", [
                'name' => 'Порошковая покраска',
                'unit' => 'изделие',
                'price' => 120000,
                'kind' => 'external',
            ])
            ->assertOk()
            ->assertJsonPath('data.unit', 'изделие');

        $this->actAsMember($owner, $tenant)
            ->deleteJson("/operations/{$operation->id}")
            ->assertOk();

        $this->assertSoftDeleted($operation);
    }

    public function test_system_operation_cannot_be_deleted(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $work = app(OperationService::class)->ensureWorkOperation($tenant);

        $this->actAsMember($owner, $tenant)
            ->deleteJson("/operations/{$work->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('operation');

        $this->assertNull($work->fresh()->deleted_at);

        // …and the HTML form does not offer the deletion of «Работа».
        $screen = $this->actAsMember($owner, $tenant)->get('/operations')->assertOk();
        $this->assertStringNotContainsString(route('operations.destroy', $work), $screen->getContent());
    }

    public function test_operations_screen_lists_operations_for_the_owner(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        Operation::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Лазерная резка', 'unit' => 'см реза', 'price' => 1500]);
        Operation::factory()->external()->create(['tenant_id' => $tenant->id, 'name' => 'Хромирование']);
        $work = app(OperationService::class)->ensureWorkOperation($tenant);

        $this->actAsMember($owner, $tenant)
            ->get('/operations')
            ->assertOk()
            ->assertSee('Операции')
            ->assertSee('Лазерная резка')
            ->assertSee('Работа')
            ->assertSee('системная')
            ->assertSee('подрядчик', false)
            ->assertSee(route('operations.index', ['edit' => $work->id]));
    }

    public function test_operations_of_another_workspace_are_invisible(): void
    {
        [, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();
        Operation::factory()->create(['tenant_id' => $tenantA->id, 'name' => 'Операция мастерской А']);

        $this->actAsMember($ownerB, $tenantB)
            ->getJson('/operations')
            ->assertOk()
            ->assertJsonMissing(['name' => 'Операция мастерской А']);

        // The foreign operation stays in workspace A (the context of the request is workspace B).
        $this->assertSame(1, DB::table('operations')->where('tenant_id', $tenantA->id)->count());
    }

    public function test_manager_preset_can_maintain_operations(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $manager = $this->addMember($tenant, $this->roleByName($tenant, 'Менеджер'));

        $this->actAsMember($manager, $tenant)
            ->get('/operations')
            ->assertOk()
            ->assertSee('Операции')
            ->assertDontSee('Добавить операцию'); // the prices, and with them the nomenclature, are hidden without view_cost

        $this->actAsMember($manager, $tenant)
            ->postJson('/operations', ['name' => 'Гибка', 'unit' => 'изделие', 'price' => 5000])
            ->assertCreated()
            ->assertJsonPath('data.kind', 'internal');

        $operation = Operation::query()->where('tenant_id', $tenant->id)->sole();

        $this->actAsMember($manager, $tenant)
            ->patchJson("/operations/{$operation->id}", ['name' => 'Гибка', 'unit' => 'изделие', 'price' => 6000])
            ->assertOk();

        $this->assertSame(6000, $operation->fresh()->price);

        // The operations item of the navigation is visible with operations.view.
        $this->actAsMember($manager, $tenant)
            ->get('/products')
            ->assertOk()
            ->assertSee(route('operations.index'));
    }

    public function test_members_without_operations_rights_are_forbidden(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $worker = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $storekeeper = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));
        $accountant = $this->addMember($tenant, $this->roleByName($tenant, 'Бухгалтер'));

        foreach ([$worker, $storekeeper, $accountant] as $member) {
            $this->actAsMember($member, $tenant)->get('/operations')->assertForbidden();
            $this->actAsMember($member, $tenant)
                ->postJson('/operations', ['name' => 'Сверловка', 'unit' => 'изделие', 'price' => 1])
                ->assertForbidden();
        }

        $this->assertSame(0, Operation::query()->where('is_system', false)->count());
    }

    public function test_operation_price_is_hidden_without_cost_rights(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $member = $this->memberWithRole($tenant, ['operations.view' => 'all']);
        Operation::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Сварка', 'unit' => 'см', 'price' => 9900]);

        $item = $this->actAsMember($member, $tenant)->getJson('/operations')->assertOk()->json('data.0');

        $this->assertSame('Сварка', $item['name']);
        $this->assertArrayNotHasKey('price', $item);

        // The screen hides the nomenclature editing together with the prices.
        $this->actAsMember($member, $tenant)->get('/operations')->assertDontSee('Добавить операцию');

        // The owner sees the prices.
        $item = $this->actAsMember($owner, $tenant)->getJson('/operations')->assertOk()->json('data.0');
        $this->assertSame(9900, $item['price']);
    }
}
