<?php

namespace App\Crm\Actions;

use App\Crm\Models\Task;
use Illuminate\Support\Arr;

/** Only the keys present change. */
class UpdateTask
{
    /** @param array{title?: string, description?: ?string, due_on?: ?string} $changes */
    public function __invoke(Task $task, array $changes): Task
    {
        $task->fill(Arr::only($changes, ['title', 'description']));

        // A resolved anchor date is sent back unchanged; only a different day
        // replaces the anchor, or saving the title would pin every anchored task.
        if (array_key_exists('due_on', $changes) && $changes['due_on'] !== $task->due_on?->format('Y-m-d')) {
            $task->fill(['due_on' => $changes['due_on'], 'due_anchor' => null, 'due_offset_days' => null]);
        }

        $task->save();

        return $task;
    }
}
