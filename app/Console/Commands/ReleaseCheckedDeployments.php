<?php

namespace App\Console\Commands;

use App\Enums\DeploymentStatus;
use App\Models\Deployment;
use App\Sites\ChecksGate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel:release-checked-deploys')]
#[Description('Deploy pushed commits whose GitHub checks have passed, and skip those whose checks failed')]
class ReleaseCheckedDeployments extends Command
{
    public function handle(ChecksGate $gate): int
    {
        Deployment::query()
            ->where('status', DeploymentStatus::Waiting)
            ->with('site')
            ->get()
            ->each(fn (Deployment $deployment) => $gate->evaluate($deployment));

        return self::SUCCESS;
    }
}
