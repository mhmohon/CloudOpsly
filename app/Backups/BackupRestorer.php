<?php

namespace App\Backups;

use App\Models\Backup;
use App\Models\Database;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use RuntimeException;

/**
 * Puts one file of a backup back on its server: a database dump is loaded into the
 * database, a site archive is unpacked over the site's folder.
 */
class BackupRestorer
{
    /**
     * @throws RuntimeException when what the file came from is gone
     */
    public function restore(Backup $backup, int $index, ?User $user = null): Task
    {
        $file = $backup->files[$index] ?? throw new RuntimeException('That file is not part of this backup.');
        $link = $backup->plan->storage->client()->presign('GET', $file['key'], BackupRunner::LINK_SECONDS);

        if ($file['type'] === 'database') {
            $database = Database::query()->where('server_id', $backup->server_id)->find($file['id'])
                ?? throw new RuntimeException("The database {$file['name']} no longer exists on this server. Create it again with the same name, then restore.");

            return Task::queue(
                server: $backup->server,
                name: "Restore database {$database->name}",
                script: Script::render('scripts.backups.restore', [
                    'type' => 'database',
                    'engine' => $database->engine->value,
                    'name' => $database->name,
                    'owner' => $database->username,
                    'url' => $link,
                ]),
                meta: ['kind' => 'backup-restore', 'backup_id' => $backup->id, 'file' => $index],
                timeout: 4 * 3600,
                user: $user,
            );
        }

        $site = Site::query()->where('server_id', $backup->server_id)->find($file['id'])
            ?? throw new RuntimeException("The site {$file['name']} no longer exists on this server.");

        return Task::queue(
            server: $backup->server,
            name: "Restore files of {$site->domain}",
            script: Script::render('scripts.backups.restore', [
                'type' => 'site',
                'root' => $site->rootPath(),
                'user' => $site->system_user,
                'url' => $link,
            ]),
            // Not while the site deploys: a deploy reads the shared folder this writes.
            lockKey: $site->lockKey(),
            meta: ['kind' => 'backup-restore', 'backup_id' => $backup->id, 'file' => $index],
            timeout: 4 * 3600,
            user: $user,
        );
    }
}
