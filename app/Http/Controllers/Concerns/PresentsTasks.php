<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Task;

/**
 * Presentation of a task for the tasks screen and the order card (spec §8.1).
 */
trait PresentsTasks
{
    /**
     * @return array<string, mixed>
     */
    protected function presentTask(Task $task): array
    {
        return [
            'id' => $task->id,
            'order_id' => $task->order_id,
            'order_number' => $task->order?->number,
            'title' => $task->title,
            'assignee_id' => $task->assignee_id,
            'assignee_name' => $task->assignee?->name,
            'status' => $task->status,
            'started_at' => $task->started_at?->toISOString(),
            'finished_at' => $task->finished_at?->toISOString(),
        ];
    }
}
