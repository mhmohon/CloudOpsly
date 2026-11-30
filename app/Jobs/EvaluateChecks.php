<?php

namespace App\Jobs;

use App\Models\Deployment;
use App\Sites\ChecksGate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Looks at a waiting deployment's checks as soon as GitHub reports CI news for its commit,
 * rather than at the next minute's run of panel:release-checked-deploys.
 */
class EvaluateChecks implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $deploymentId) {}

    public function handle(ChecksGate $gate): void
    {
        $deployment = Deployment::query()->find($this->deploymentId);

        if ($deployment !== null) {
            $gate->evaluate($deployment);
        }
    }
}
