<?php

namespace App\Backups;

use App\Enums\SiteStatus;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\Database;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Starts a backup run: dumps the plan's databases and archives its sites' files on the
 * server, then uploads each one straight to the bucket through a signed link.
 */
class BackupRunner
{
    /** Signed upload links last this long: the task may wait for a lock before it starts. */
    public const LINK_SECONDS = 12 * 3600;

    /**
     * @throws RuntimeException when there is nothing to back up or a run is still going
     */
    public function run(BackupPlan $plan, ?User $user = null): Backup
    {
        if ($plan->backups()->where('status', Backup::RUNNING)->exists()) {
            throw new RuntimeException('The last backup of this plan is still running.');
        }

        $server = $plan->server;
        $storage = $plan->storage;
        $folder = self::folder($plan, now()->format('Y-m-d-His'));
        $files = [];

        $databases = Database::query()->whereIn('id', $plan->databases)->where('server_id', $server->id)
            ->where('status', Database::STATUS_ACTIVE)->orderBy('name')->get();
        foreach ($databases as $database) {
            $files[] = [
                'type' => 'database',
                'id' => $database->id,
                'name' => $database->name,
                'engine' => $database->engine->value,
                'key' => "{$folder}/database-{$database->name}.sql.gz",
                'size' => null,
            ];
        }

        $sites = Site::query()->whereIn('id', $plan->sites)->where('server_id', $server->id)
            ->where('status', SiteStatus::Active)->orderBy('domain')->get();
        foreach ($sites as $site) {
            $files[] = [
                'type' => 'site',
                'id' => $site->id,
                'name' => $site->domain,
                'key' => "{$folder}/site-{$site->domain}.tar.gz",
                'size' => null,
            ];
        }

        if ($files === []) {
            throw new RuntimeException('The plan has nothing to back up: its databases and sites were removed.');
        }

        $backup = Backup::create([
            'backup_plan_id' => $plan->id,
            'server_id' => $server->id,
            'user_id' => $user?->id,
            'status' => Backup::RUNNING,
            'files' => $files,
        ]);

        $client = $storage->client();
        $sitesById = $sites->keyBy('id');

        $items = array_map(fn (array $file) => [
            'type' => $file['type'],
            'label' => self::label($file),
            'name' => $file['name'],
            'engine' => $file['engine'] ?? '',
            'root' => $file['type'] === 'site' ? $sitesById[$file['id']]->rootPath() : '',
            // Code is deployed from Git, so only a deployed site's shared files (.env, uploads, storage) are kept.
            'sharedOnly' => $file['type'] === 'site' && $sitesById[$file['id']]->type->usesReleases(),
            'file' => basename($file['key']),
            'url' => $client->presign('PUT', $file['key'], self::LINK_SECONDS),
        ], $files);

        $task = Task::queue(
            server: $server,
            name: "Back up {$plan->name}",
            script: Script::render('scripts.backups.run', ['items' => $items]),
            lockKey: 'backup-plan:'.$plan->id,
            onFinish: BackupFinished::class,
            meta: ['kind' => 'backup', 'backup_id' => $backup->id],
            timeout: 4 * 3600,
            user: $user,
        );

        $backup->update(['task_id' => $task->id]);
        $plan->forceFill(['last_run_at' => now()])->save();

        return $backup;
    }

    public static function folder(BackupPlan $plan, string $stamp): string
    {
        $server = $plan->server;
        $prefix = $plan->storage->prefix();
        $path = Str::slug($server->name)."-{$server->id}/plan-{$plan->id}/{$stamp}";

        return $prefix === '' ? $path : "{$prefix}/{$path}";
    }

    /**
     * A step name: literal text in the script, so only safe characters.
     *
     * @param  array{type: string, name: string}  $file
     */
    public static function label(array $file): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '', $file['name']);

        return $file['type'] === 'database' ? "Backing up database {$name}" : "Backing up files of {$name}";
    }
}
