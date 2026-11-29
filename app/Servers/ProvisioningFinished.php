<?php

namespace App\Servers;

use App\Enums\ServerStatus;
use App\Enums\TaskStatus;
use App\Models\SshKey;
use App\Models\Task;
use App\Tasks\TaskCallback;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Marks a server active or failed once its provisioning task ends, and records
 * the installed versions the script printed as `::fact:: key=value` lines.
 */
final class ProvisioningFinished implements TaskCallback
{
    public function handle(Task $task): void
    {
        $server = $task->server;

        // A newer provisioning attempt has taken over; this result is stale.
        if ($server === null || $server->provision_task_id !== $task->id) {
            return;
        }

        if ($task->status !== TaskStatus::Succeeded) {
            $server->forceFill(['status' => ServerStatus::Failed])->save();

            return;
        }

        $facts = self::facts($task->output ?? '');

        $server->forceFill([
            'status' => ServerStatus::Active,
            'provisioned_at' => now(),
            'software' => self::software($facts),
            'os_name' => $facts['os_name'] ?? $server->os_name,
        ])->save();

        try {
            app(ServerStats::class)->refresh($server);
        } catch (Throwable $e) {
            Log::warning("Server {$server->id} is ready, but its stats could not be read.", ['exception' => $e]);
        }

        if (SshKey::query()->exists()) {
            SshKeySync::queue($server, $task->user);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function facts(string $output): array
    {
        $facts = [];

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^::fact:: ([a-z0-9_.]+)=(.*)$/', trim($line), $match) && $match[2] !== '') {
                $facts[$match[1]] = trim($match[2]);
            }
        }

        return $facts;
    }

    /**
     * @param  array<string, string>  $facts
     * @return array<string, mixed>
     */
    public static function software(array $facts): array
    {
        $software = [];
        $php = [];

        foreach ($facts as $key => $version) {
            if (str_starts_with($key, 'php.')) {
                $php[substr($key, 4)] = $version;
            } elseif ($key !== 'os_name') {
                $software[$key] = $version;
            }
        }

        if ($php !== []) {
            uksort($php, fn (string $a, string $b) => version_compare($a, $b));
            $software['php'] = $php;
        }

        return $software;
    }
}
