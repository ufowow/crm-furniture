<?php

namespace Tests\Feature\Orders;

use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesOrders;
use Tests\Concerns\CreatesWorkspace;
use Tests\TestCase;

/**
 * Tasks of executors: take into work and complete (spec §8.1, criterion 11.5).
 */
class TasksTest extends TestCase
{
    use CreatesOrders, CreatesWorkspace, RefreshDatabase;

    private function createTask(User $user, Tenant $tenant, Order $order, array $extra = []): Task
    {
        $this->actAsMember($user, $tenant)
            ->postJson('/tasks', $extra + ['order_id' => $order->id, 'title' => 'Сварить каркас'])
            ->assertCreated();

        return Task::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
    }

    public function test_task_is_created_assigned_taken_and_completed(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));

        $response = $this->actAsMember($owner, $tenant)
            ->postJson('/tasks', ['order_id' => $order->id, 'title' => 'Сварить каркас'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'todo')
            ->assertJsonPath('data.assignee_id', null)
            ->assertJsonPath('data.order_number', $order->number);

        $task = Task::query()->sole();

        // The manager assigns the executor (tasks.assign).
        $this->actAsMember($owner, $tenant)
            ->postJson("/tasks/{$task->id}/assign", ['user_id' => $executor->id])
            ->assertOk()
            ->assertJsonPath('data.assignee_id', $executor->id);

        // The executor takes their task into work.
        $taken = $this->actAsMember($executor, $tenant)
            ->postJson("/tasks/{$task->id}/take")
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.assignee_id', $executor->id)
            ->json('data');

        $this->assertNotNull($taken['started_at']);

        // …and completes it.
        $done = $this->actAsMember($executor, $tenant)
            ->postJson("/tasks/{$task->id}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->json('data');

        $this->assertNotNull($done['finished_at']);
        $this->assertNotNull($task->fresh()->finished_at);

        $this->assertSame(
            ['task.created', 'task.assigned', 'task.taken', 'task.completed'],
            AuditLog::query()->whereIn('action', ['task.created', 'task.assigned', 'task.taken', 'task.completed'])
                ->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_executor_takes_a_free_task_and_becomes_the_assignee(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $task = $this->createTask($owner, $tenant, $order);

        $this->actAsMember($executor, $tenant)
            ->postJson("/tasks/{$task->id}/take")
            ->assertOk()
            ->assertJsonPath('data.assignee_id', $executor->id)
            ->assertJsonPath('data.status', 'in_progress');
    }

    public function test_a_task_of_another_executor_cannot_be_taken(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $role = $this->roleByName($tenant, 'Исполнитель');
        $first = $this->addMember($tenant, $role);
        $second = $this->addMember($tenant, $role);
        $task = $this->createTask($owner, $tenant, $order, ['assignee_id' => $first->id]);

        $this->actAsMember($second, $tenant)->postJson("/tasks/{$task->id}/take")->assertForbidden();

        $this->assertSame($first->id, $task->fresh()->assignee_id);
        $this->assertSame('todo', $task->fresh()->status);
    }

    public function test_a_done_task_cannot_be_taken_or_completed_again(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $task = $this->createTask($owner, $tenant, $order, ['assignee_id' => $executor->id]);

        $this->actAsMember($executor, $tenant)->postJson("/tasks/{$task->id}/take")->assertOk();
        $this->actAsMember($executor, $tenant)->postJson("/tasks/{$task->id}/complete")->assertOk();

        $this->actAsMember($executor, $tenant)->postJson("/tasks/{$task->id}/take")->assertStatus(422);
        $this->actAsMember($executor, $tenant)->postJson("/tasks/{$task->id}/complete")->assertStatus(422);
        $this->actAsMember($owner, $tenant)
            ->postJson("/tasks/{$task->id}/assign", ['user_id' => $executor->id])
            ->assertStatus(422);

        $this->assertSame('done', $task->fresh()->status);
    }

    public function test_a_task_in_todo_cannot_be_completed(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $task = $this->createTask($owner, $tenant, $order, ['assignee_id' => $executor->id]);

        $this->actAsMember($executor, $tenant)->postJson("/tasks/{$task->id}/complete")->assertStatus(422);

        $this->assertSame('todo', $task->fresh()->status);
    }

    public function test_tasks_are_listed_by_the_scope(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $role = $this->roleByName($tenant, 'Исполнитель');
        $first = $this->addMember($tenant, $role);
        $second = $this->addMember($tenant, $role);

        $ownTask = $this->createTask($owner, $tenant, $order, ['assignee_id' => $first->id]);
        $this->createTask($owner, $tenant, $order, ['assignee_id' => $second->id]);

        $this->actAsMember($first, $tenant)
            ->getJson('/tasks')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownTask->id);

        // The owner (scope 'all') sees every task of the workspace.
        $this->actAsMember($owner, $tenant)->getJson('/tasks')->assertOk()->assertJsonCount(2, 'data');

        // The filter by status works.
        $this->actAsMember($first, $tenant)
            ->getJson('/tasks?status=done')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_assignment_requires_tasks_assign(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $executor = $this->addMember($tenant, $this->roleByName($tenant, 'Исполнитель'));
        $task = $this->createTask($owner, $tenant, $order);

        $this->actAsMember($executor, $tenant)
            ->postJson("/tasks/{$task->id}/assign", ['user_id' => $executor->id])
            ->assertForbidden();

        $this->assertNull($task->fresh()->assignee_id);
    }

    public function test_task_without_tasks_view_is_rejected(): void
    {
        [$owner, $tenant] = $this->createWorkspace();
        [$product] = $this->createPricedProduct($tenant);
        $order = $this->createOrder($owner, $tenant, [['product_id' => $product->id, 'qty' => 1]]);
        $storekeeper = $this->addMember($tenant, $this->roleByName($tenant, 'Кладовщик'));

        $this->actAsMember($storekeeper, $tenant)->getJson('/tasks')->assertForbidden();
    }
}
