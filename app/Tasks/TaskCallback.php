<?php

namespace App\Tasks;

use App\Models\Task;

/**
 * Runs after a task has finished, whether it succeeded or failed.
 *
 * Used to update the server, site or database the task was acting on.
 */
interface TaskCallback
{
    public function handle(Task $task): void;
}
