<?php

namespace Tests\Feature\Industry;

use App\Models\Asset;
use App\Models\Client;
use App\Models\CustomFieldDef;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Assets of service (spec §4.2): the CRUD by the rights of the client area
 * (DECISIONS), the isolation like the rest of the catalog (criterion 11.7).
 */
class AssetTest extends TestCase
{
    use CreatesWorkspace, RefreshDatabase;

    public function test_asset_is_created_updated_and_deleted(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        $client = Client::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Иван Петров']);

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/assets', [
                'client_id' => $client->id,
                'title' => 'Toyota Camry 2015',
                'custom_fields' => ['plate_number' => 'А123ВС77', 'mileage' => 185000],
            ])
            ->assertCreated()
            ->assertJsonPath('data.title', 'Toyota Camry 2015')
            ->assertJsonPath('data.client_name', 'Иван Петров')
            ->assertJsonPath('data.custom_fields.plate_number', 'А123ВС77');

        // The default type is the car of an auto repair shop (spec §4.2).
        $this->assertSame(Asset::TYPE_VEHICLE, $response->json('data.type'));

        $assetId = $response->json('data.id');

        $this->actAsMember($owner, $tenant)
            ->patchJson("/assets/{$assetId}", ['title' => 'Toyota Camry 2016', 'mileage' => 190000])
            ->assertOk()
            ->assertJsonPath('data.title', 'Toyota Camry 2016');

        $this->actAsMember($owner, $tenant)->getJson('/assets')->assertOk()->assertJsonCount(1, 'data');

        $this->actAsMember($owner, $tenant)->deleteJson("/assets/{$assetId}")->assertOk();
        $this->assertSame(0, Asset::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_asset_requires_a_title(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        $this->actAsMember($owner, $tenant)
            ->postJson('/assets', ['client_id' => Client::factory()->create(['tenant_id' => $tenant->id])->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('title');
    }

    public function test_client_of_another_workspace_is_not_a_valid_owner(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [, $tenantB] = $this->createWorkspace();
        $foreign = Client::factory()->create(['tenant_id' => $tenantB->id]);

        $this->actAsMember($owner, $tenant)
            ->postJson('/assets', ['client_id' => $foreign->id, 'title' => 'Чужая машина'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('client_id');
    }

    public function test_workspace_b_cannot_reach_the_assets_of_workspace_a(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();

        $asset = Asset::factory()->create(['tenant_id' => $tenantA->id, 'title' => 'Машина мастерской А']);

        $this->actAsMember($ownerB, $tenantB)->getJson('/assets')->assertOk()->assertJsonMissing(['title' => 'Машина мастерской А']);

        $this->actAsMember($ownerB, $tenantB)
            ->patchJson("/assets/{$asset->id}", ['title' => 'Переименовано извне'])
            ->assertNotFound();

        $this->actAsMember($ownerB, $tenantB)->deleteJson("/assets/{$asset->id}")->assertNotFound();
        $this->assertSame('Машина мастерской А', $asset->fresh()->title);
    }

    public function test_queries_of_workspace_b_return_no_custom_field_defs_of_workspace_a(): void
    {
        [$ownerA, $tenantA] = $this->createWorkspace();
        [$ownerB, $tenantB] = $this->createWorkspace();

        CustomFieldDef::factory()->count(2)->create(['tenant_id' => $tenantA->id, 'entity' => 'asset']);
        Asset::factory()->count(2)->create(['tenant_id' => $tenantA->id]);

        $membershipB = $ownerB->memberships()->where('tenant_id', $tenantB->id)->firstOrFail();
        app(TenantContext::class)->setMembership($membershipB);

        $this->assertSame(0, CustomFieldDef::count());
        $this->assertSame(0, Asset::count());
    }

    public function test_assets_follow_the_client_rights(): void
    {
        [$owner, $tenant] = $this->createWorkspace();

        // The warehouse keeper sees no clients — and no assets either.
        $keeper = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));
        $this->actAsMember($keeper, $tenant)->getJson('/assets')->assertForbidden();
        $this->actAsMember($keeper, $tenant)->postJson('/assets', ['title' => 'Машина'])->assertForbidden();

        // The read right alone does not allow to change.
        $reader = $this->memberWithRole($tenant, ['clients.view' => 'all']);
        $this->actAsMember($reader, $tenant)->getJson('/assets')->assertOk();
        $this->actAsMember($reader, $tenant)->postJson('/assets', ['title' => 'Машина'])->assertForbidden();

        // The editor right allows to create.
        $editor = $this->memberWithRole($tenant, ['clients.view' => 'all', 'clients.edit' => 'all']);
        $this->actAsMember($editor, $tenant)->postJson('/assets', ['title' => 'Машина'])->assertCreated();
    }
}
