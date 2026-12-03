<?php

namespace App\Servers;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Illuminate\Support\Facades\DB;

/**
 * Takes a connected server through preflight checks and into provisioning.
 */
final class Provisioner
{
    /** PHP versions offered when connecting a server. */
    public const PHP_VERSIONS = ['8.2', '8.3', '8.4', '8.5', '8.6'];

    public const DEFAULT_PHP_VERSIONS = ['8.4', '8.5'];

    /** Node.js versions offered when connecting a server. */
    public const NODE_VERSIONS = ['20', '22', '24', '26'];

    public const DEFAULT_NODE_VERSIONS = ['24'];

    public const TIMEOUT = 3600;

    /** The steps a fresh setup runs before provisioning, removing what was on the server. */
    public const REMOVAL_STEPS = [
        'Removing databases and their data',
        'Uninstalling software',
        'Removing package sources',
        'Removing swap and firewall rules',
    ];

    public function __construct(private SshConnector $ssh) {}

    /**
     * Log in with the panel's key, run preflight, and start provisioning when it passes.
     *
     * Returns false when the key is not accepted yet: the user has not pasted the command.
     *
     * @throws SshException for anything other than the key being refused
     */
    public function check(Server $server, ?User $user = null): bool
    {
        try {
            $session = $this->ssh->connect($server);
        } catch (SshException $e) {
            if (str_contains($e->getMessage(), 'rejected the panel\'s SSH key')) {
                return false;
            }

            throw $e;
        }

        try {
            $result = Preflight::run($session);
        } finally {
            $session->disconnect();
        }

        $server->forceFill([
            'preflight' => [
                'passed' => $result['passed'],
                'needs_confirmation' => $result['needs_confirmation'],
                'checks' => $result['checks'],
            ],
            'os_name' => $result['facts']['os_name'] ?? null,
            'os_version' => $result['facts']['os_version'] ?? null,
        ])->save();

        if ($result['passed'] && ! $result['needs_confirmation']) {
            $this->provision($server, $user);
        }

        return true;
    }

    /**
     * Queue the provisioning task. Safe to call twice: only the first call starts one.
     *
     * With $fresh, the software already on the server is uninstalled first, with its data.
     */
    public function provision(Server $server, ?User $user = null, bool $fresh = false): ?Task
    {
        return DB::transaction(function () use ($server, $user, $fresh) {
            $claimed = Server::query()
                ->whereKey($server->id)
                ->whereIn('status', [ServerStatus::Connecting, ServerStatus::Failed])
                ->update(['status' => ServerStatus::Provisioning]);

            if ($claimed === 0) {
                return null;
            }

            $task = Task::queue(
                server: $server,
                name: $fresh ? 'Wipe and provision server' : 'Provision server',
                script: $this->script($server, $fresh),
                onFinish: ProvisioningFinished::class,
                meta: ['kind' => 'provision', 'fresh' => $fresh],
                timeout: self::TIMEOUT,
                user: $user,
            );

            $server->forceFill(['status' => ServerStatus::Provisioning, 'provision_task_id' => $task->id])->save();

            return $task;
        });
    }

    /**
     * Whether a retry after $failed must remove the old software again: only when that
     * was a fresh setup that stopped before the removal had finished.
     */
    public static function retryIsFresh(?Task $failed): bool
    {
        if ($failed === null || ($failed->meta['fresh'] ?? false) !== true) {
            return false;
        }

        foreach (self::REMOVAL_STEPS as $step) {
            if ($failed->stepStatus($step) !== Task::STEP_DONE) {
                return true;
            }
        }

        return false;
    }

    public function script(Server $server, bool $fresh = false): Script
    {
        $options = $server->options ?? self::defaultOptions();
        $php = array_values(array_intersect(self::PHP_VERSIONS, $options['php']));
        $node = self::nodeOption($options['node']);

        return Script::render('scripts.provision', [
            'fresh' => $fresh,
            'sshPort' => $server->ssh_port,
            'php' => $php,
            'defaultPhp' => $php === [] ? null : end($php),
            'node' => $node,
            'defaultNode' => $node === [] ? null : end($node),
            'nodeRoot' => Script::raw(Runtimes::NODE_ROOT),
            'mysql' => $options['mysql'],
            'postgresql' => $options['postgresql'],
            'redis' => $options['redis'],
        ]);
    }

    /**
     * The Node.js versions to install, oldest first. Servers added before several versions
     * could be chosen saved `true` for the one version offered then.
     *
     * @return list<string>
     */
    public static function nodeOption(mixed $node): array
    {
        return match (true) {
            $node === true => self::DEFAULT_NODE_VERSIONS,
            is_array($node) => array_values(array_intersect(self::NODE_VERSIONS, array_map('strval', $node))),
            default => [],
        };
    }

    /**
     * @return array{php: list<string>, node: list<string>, mysql: bool, postgresql: bool, redis: bool}
     */
    public static function defaultOptions(): array
    {
        return [
            'php' => self::DEFAULT_PHP_VERSIONS,
            'node' => self::DEFAULT_NODE_VERSIONS,
            'mysql' => true,
            'postgresql' => true,
            'redis' => true,
        ];
    }
}
