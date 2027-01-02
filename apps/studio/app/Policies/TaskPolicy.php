<?php

namespace App\Policies;

use App\Crm\Models\Task;
use App\Enums\Capability;
use App\Models\User;

class TaskPolicy
{
    public function __construct(private readonly ClientCasePolicy $projects) {}

    public function view(User $user, Task $task): bool
    {
        if ($task->case !== null) {
            return $this->projects->view($user, $task->case);
        }

        return $user->can(Capability::ViewAllCases->value) || $task->assignee_id === $user->id;
    }

    public function update(User $user, Task $task): bool
    {
        if ($task->case !== null) {
            return $this->projects->manageTasks($user, $task->case);
        }

        return $user->can(Capability::ManageTasks->value)
            && ($user->can(Capability::ViewAllCases->value) || $task->assignee_id === $user->id);
    }

    public function create(User $user): bool
    {
        return $user->can(Capability::ManageTasks->value);
    }
}
