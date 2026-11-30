<?php

namespace App\Enums;

enum DeploymentStatus: string
{
    /** Pushed, and waiting for the commit's GitHub checks before it is deployed. */
    case Waiting = 'waiting';
    case Queued = 'queued';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    /** Never deployed: its checks failed, or a newer push replaced it. */
    case Skipped = 'skipped';

    public function isFinal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Skipped], true);
    }
}
