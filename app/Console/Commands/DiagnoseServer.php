<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Models\Task;
use App\Scripts\Script;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:diagnose {server : The server id}')]
#[Description('Queue a read-only diagnostics task on a server')]
class DiagnoseServer extends Command
{
    public function handle(): int
    {
        $server = Server::find($this->argument('server'));

        if ($server === null) {
            $this->components->error('No server with that id.');

            return self::FAILURE;
        }

        $task = Task::queue($server, 'Run diagnostics', Script::render('scripts.diagnostics'), timeout: 120);

        $this->components->info("Task #{$task->id} queued. Follow it at ".route('tasks.show', $task));

        return self::SUCCESS;
    }
}
