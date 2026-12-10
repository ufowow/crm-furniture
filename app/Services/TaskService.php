<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Task;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\NotificationEvents;
use Illuminate\Validation\ValidationException;

/**
 * Tasks for executors (spec §4.3, §8.1): create, take into work, complete,
 * assign. Rights are checked in the controller (routes and the own scope).
 */
class TaskService
{
    public function __construct(
        protected AuditLogger $audit,
        protected NotificationService $notifications,
    ) {}

    /**
     * @param  User|null  $assignee  null — the task is free, any executor can take it
     */
    public function create(Order $order, string $title, ?User $assignee, User $user): Task
    {
        $task = $order->tasks()->create([
            'title' => $title,
            'assignee_id' => $assignee?->id,
            'status' => Task::STATUS_TODO,
        ]);

        $this->audit->log('task.created', 'task', $task->id, [
            'order_number' => $order->number,
            'title' => $title,
            'assignee_id' => $assignee?->id,
        ]);

        return $task;
    }

    /**
     * Take a free task or the task already assigned to the user:
     * todo → in_progress, the taker becomes the assignee.
     */
    public function take(Task $task, User $user): Task
    {
        if ($task->status === Task::STATUS_DONE) {
            throw ValidationException::withMessages([
                'task' => __('Завершённое задание взять в работу нельзя.'),
            ]);
        }

        if ($task->assignee_id !== null && (int) $task->assignee_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'task' => __('Задание уже взято другим исполнителем.'),
            ]);
        }

        if ($task->status === Task::STATUS_IN_PROGRESS) {
            return $task; // already the work of this user
        }

        $task->update([
            'status' => Task::STATUS_IN_PROGRESS,
            'assignee_id' => $user->id,
            'started_at' => now(),
        ]);

        $this->audit->log('task.taken', 'task', $task->id, [
            'title' => $task->title,
            'assignee_id' => $user->id,
        ]);

        return $task;
    }

    /**
     * Complete the work: in_progress → done (spec §8.1). A task is completed
     * once — taking or completing it again is rejected.
     */
    public function complete(Task $task, User $user): Task
    {
        if ($task->status !== Task::STATUS_IN_PROGRESS) {
            throw ValidationException::withMessages([
                'task' => __('Завершить можно только задание в работе.'),
            ]);
        }

        $task->update([
            'status' => Task::STATUS_DONE,
            'finished_at' => now(),
        ]);

        $this->audit->log('task.completed', 'task', $task->id, ['title' => $task->title]);

        return $task;
    }

    /**
     * Assign an executor (the managers right `tasks.assign`, spec §6.3).
     * The assignee gets the message about HIS task (spec §15.2).
     */
    public function assign(Task $task, User $assignee, User $user): Task
    {
        if ($task->status === Task::STATUS_DONE) {
            throw ValidationException::withMessages([
                'task' => __('Завершённому заданию нельзя назначить исполнителя.'),
            ]);
        }

        $old = $task->assignee_id;

        $task->update(['assignee_id' => $assignee->id]);

        $this->audit->log('task.assigned', 'task', $task->id, [
            'title' => $task->title,
            'old_assignee_id' => $old,
            'new_assignee_id' => $assignee->id,
        ]);

        // A reassignment to the same person is not a new event.
        if ((int) $old !== (int) $assignee->id) {
            $order = $task->order;

            $this->notifications->notify(
                $order->tenant,
                NotificationEvents::TASK_ASSIGNED,
                [
                    'title' => $task->title,
                    'number' => $order->number,
                ],
                url: route('orders.show', $order),
                recipient: $assignee,
                // The task is personal: the audience with the 'all' scope
                // does not get it, only the assignee (§15.2).
                audience: false,
            );
        }

        return $task;
    }
}
