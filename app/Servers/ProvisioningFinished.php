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

        if (SshKey::query()->inWorkspace((int) $server->workspace_id)->exists()) {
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
        $node = [];
        $defaults = [];

        foreach ($facts as $key => $version) {
            if ($version === '' || in_array($key, ['os_name', 'runtimes'], true)) {
                continue;
            }

            if (str_starts_with($key, 'php.')) {
                $php[substr($key, 4)] = $version;
            } elseif (str_starts_with($key, 'node.')) {
                $node[substr($key, 5)] = $version;
            } elseif (in_array($key, ['php_default', 'node_default'], true)) {
                $defaults[substr($key, 0, -8)] = $version;
            } else {
                $software[$key] = $version;
            }
        }

        // Node.js versions are keyed "22", which PHP turns into integer keys, so keys are
        // compared as strings here and read back with strval.
        foreach (['php' => $php, 'node_versions' => $node] as $key => $versions) {
            if ($versions !== []) {
                uksort($versions, fn (int|string $a, int|string $b) => version_compare((string) $a, (string) $b));
                $software[$key] = $versions;
            }
        }

        if ($defaults !== []) {
            $software['defaults'] = $defaults;
        }

        return $software;
    }
}
