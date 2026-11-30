<?php

namespace App\Backups;

use App\Models\Backup;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Removes a backup's files from the bucket, then the record of it.
 */
class BackupDeleter
{
    /**
     * @throws RuntimeException when the bucket refuses, so the record is kept and it can be tried again
     */
    public function delete(Backup $backup, bool $throw = false): void
    {
        $client = $backup->plan->storage->client();

        foreach ($backup->files as $file) {
            try {
                $client->delete($file['key']);
            } catch (Throwable $e) {
                Log::warning("Could not delete {$file['key']} from backup storage.", ['exception' => $e]);

                if ($throw) {
                    throw new RuntimeException($e->getMessage(), previous: $e);
                }

                return;
            }
        }

        $backup->delete();
    }
}
