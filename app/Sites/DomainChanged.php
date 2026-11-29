<?php

namespace App\Sites;

use App\Enums\TaskStatus;
use App\Models\Site;
use App\Models\Task;
use App\Tasks\TaskCallback;

/**
 * Saves the new domain once the server answers for it, then issues SSL when it can.
 */
final class DomainChanged implements TaskCallback
{
    public function __construct(private SiteManager $manager, private SiteCreator $creator) {}

    public function handle(Task $task): void
    {
        $site = Site::query()->with('server')->whereKey((int) ($task->meta['site_id'] ?? 0))->first();
        $domain = (string) ($task->meta['domain'] ?? '');

        if ($site === null || $domain === '' || $task->status !== TaskStatus::Succeeded) {
            return;
        }

        $site->update([
            'domain' => $domain,
            'aliases' => array_values(array_diff($site->aliases ?? [], [$domain])),
            'ssl_status' => 'none',
            'ssl_error' => null,
        ]);

        if ($this->creator->canIssueSsl($site)) {
            $this->manager->issueSsl($site, $task->user);
        }
    }
}
