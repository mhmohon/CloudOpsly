<?php

namespace App\Jobs;

use App\Models\Server;
use App\Monitoring\ServerMonitor;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class MonitorServer implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    /** A check still waiting from the last round is not doubled up. */
    public int $uniqueFor = 280;

    public function __construct(public Server $server) {}

    public function uniqueId(): string
    {
        return (string) $this->server->id;
    }

    public function handle(ServerMonitor $monitor): void
    {
        $monitor->check($this->server);
    }
}
