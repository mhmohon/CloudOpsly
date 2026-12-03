<?php

namespace App\Jobs;

use App\Monitoring\MissedPushes;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class WatchPushes implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public int $uniqueFor = 280;

    public function handle(MissedPushes $pushes): void
    {
        $pushes->checkAll();
    }
}
