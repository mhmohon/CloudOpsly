<?php

namespace App\Servers;

use App\Enums\TaskStatus;
use App\Models\Server;
use App\Models\Task;
use App\Models\User;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use InvalidArgumentException;

/**
 * Finds what fills a server's disk, and frees space.
 *
 * Large files are only looked for, and only ever removed, under folders where removing
 * a file cannot break the system: home folders, logs, caches and temporary files.
 * Files a site depends on (its .env, an SQLite database, SSH keys) are listed but
 * cannot be removed here. Every removal is recorded as a task in Recent activity.
 */
class StorageManager
{
    /** Folders whose files may be removed. System folders such as /usr, /etc and /var/lib are not among them. */
    public const REMOVABLE_ROOTS = ['/home', '/root', '/var/log', '/var/cache', '/var/backups', '/tmp', '/var/tmp', '/srv', '/opt', '/var/www'];

    /** Files smaller than this are not listed. */
    public const MIN_FILE_BYTES = 10 * 1024 * 1024;

    public const MAX_FILES = 60;

    /** Places that usually hold most of a server's data, measured on every scan. */
    private const FOLDERS = ['/home/*', '/root', '/var/log', '/var/lib/mysql', '/var/lib/postgresql', '/var/lib/redis', '/var/cache/apt', '/var/lib/apt/lists', '/var/lib/docker', '/snap', '/usr', '/swapfile', '/tmp', '/var/tmp'];

    /**
     * Ready-made clean-ups: what each removes, and how its size is measured.
     *
     * @var array<string, array{label: string, description: string, measure: string, run: string}>
     */
    public const CLEANUPS = [
        'apt' => [
            'label' => 'Downloaded update packages',
            'description' => 'Package files apt keeps after installing updates. Removing them is safe: apt downloads again what it needs.',
            'measure' => 'du -sxb /var/cache/apt 2>/dev/null | cut -f1',
            'run' => 'apt-get clean && echo "Removed the downloaded packages."',
        ],
        'journal' => [
            'label' => 'Old system journal',
            'description' => 'systemd\'s log of the whole system. The newest 100 MB are kept.',
            // Only what lies beyond the 100 MB that is kept can be freed.
            'measure' => "du -sxb /var/log/journal 2>/dev/null | awk '{ s = \$1 - 104857600; print (s > 0 ? s : 0) }'",
            'run' => 'journalctl --vacuum-size=100M 2>&1 | tail -n 3',
        ],
        'rotated-logs' => [
            'label' => 'Rotated log files',
            'description' => 'Older copies of logs in /var/log (.gz, .1, .old). The current logs are kept.',
            'measure' => "find /var/log -xdev -type f \\( -name '*.gz' -o -name '*.[0-9]' -o -name '*.old' \\) -printf '%s\\n' 2>/dev/null | awk '{ s += \$1 } END { print s + 0 }'",
            'run' => "find /var/log -xdev -type f \\( -name '*.gz' -o -name '*.[0-9]' -o -name '*.old' \\) -print -delete | wc -l | xargs printf 'Removed %s files.\\n'",
        ],
        'package-caches' => [
            'label' => 'Composer and npm download caches',
            'description' => 'Copies of downloaded packages in the sites\' and root\'s home folders. Deploys download again what they need, so the next one may take longer.',
            'measure' => 'du -scb /home/*/.cache/composer /home/*/.npm/_cacache /root/.cache/composer /root/.npm/_cacache 2>/dev/null | tail -n 1 | cut -f1',
            'run' => 'rm -rf /home/*/.cache/composer /home/*/.npm/_cacache /root/.cache/composer /root/.npm/_cacache && echo "Removed the caches."',
        ],
    ];

    /** Files that are never removed here, even inside a removable folder. */
    private const PROTECTED = [
        '#/\.ssh/#' => 'SSH keys',
        '#/shared/\.env$#' => 'the site\'s environment file',
        '#\.(sqlite|sqlite3|db)$#i' => 'a database file',
        '#^/home/[^/]+/\.panel-bin/#' => 'the site\'s tools',
    ];

    public function __construct(private SshConnector $ssh) {}

    /**
     * @return array{
     *     disks: list<array{mount: string, type: string, total_bytes: int, used_bytes: int}>,
     *     folders: list<array{path: string, bytes: int}>,
     *     files: list<array{path: string, bytes: int, modified: int, protected: string|null, log: bool}>,
     *     cleanups: list<array{key: string, label: string, description: string, bytes: int}>,
     * }
     *
     * @throws SshException
     */
    public function scan(Server $server): array
    {
        $roots = implode(' ', self::REMOVABLE_ROOTS);
        $folders = implode(' ', self::FOLDERS);
        $measures = implode("\n", array_map(
            fn (string $key, array $cleanup) => sprintf('printf "clean=%s\\t%%s\\n" "$(%s)"', $key, $cleanup['measure']),
            array_keys(self::CLEANUPS),
            self::CLEANUPS,
        ));

        $bash = <<<BASH
            df -PkT -x tmpfs -x devtmpfs -x squashfs -x overlay -x efivarfs 2>/dev/null | awk 'NR > 1 { printf "disk=%s\\t%s\\t%d\\t%d\\n", \$7, \$2, \$3 * 1024, \$4 * 1024 }'
            for path in {$folders}; do
                [ -e "\$path" ] && [ ! -L "\$path" ] && printf 'folder=%s\\t%s\\n' "\$(timeout 20 du -sxb "\$path" 2>/dev/null | cut -f1)" "\$path"
            done
            roots=""
            for root in {$roots}; do [ -d "\$root" ] && [ ! -L "\$root" ] && roots="\$roots \$root"; done
            # The size comes first so a plain numeric sort works: Ubuntu 26.04's sort (uutils) reads -t= differently.
            [ -n "\$roots" ] && timeout 50 find \$roots -xdev -type f -size +{$this->minKilobytes()}k -printf '%s\\t%T@\\t%p\\n' 2>/dev/null | sort -rn | head -n {$this->maxFiles()} | sed 's/^/file=/'
            {$measures}
            BASH;

        $output = $this->capture($server, $bash, 90);

        $result = ['disks' => [], 'folders' => [], 'files' => [], 'cleanups' => []];
        $cleanupBytes = [];

        foreach (explode("\n", $output) as $line) {
            if (! preg_match('/^(disk|folder|file|clean)=(.*)$/', $line, $match)) {
                continue;
            }

            $fields = explode("\t", $match[2]);

            match (true) {
                $match[1] === 'disk' && count($fields) === 4 => $result['disks'][] = [
                    'mount' => $fields[0], 'type' => $fields[1], 'total_bytes' => (int) $fields[2], 'used_bytes' => (int) $fields[3],
                ],
                $match[1] === 'folder' && count($fields) === 2 && is_numeric($fields[0]) => $result['folders'][] = [
                    'path' => $fields[1], 'bytes' => (int) $fields[0],
                ],
                // A tab in a file name would split it: such a line is skipped rather than misread.
                $match[1] === 'file' && count($fields) === 3 && is_numeric($fields[0]) => $result['files'][] = [
                    'path' => mb_scrub($fields[2], 'UTF-8'),
                    'bytes' => (int) $fields[0],
                    'modified' => (int) $fields[1],
                    'protected' => self::protectedReason($fields[2]),
                    'log' => self::canEmpty($fields[2]),
                ],
                $match[1] === 'clean' && count($fields) === 2 => $cleanupBytes[$fields[0]] = (int) $fields[1],
                default => null,
            };
        }

        usort($result['folders'], fn (array $a, array $b) => $b['bytes'] <=> $a['bytes']);

        foreach (self::CLEANUPS as $key => $cleanup) {
            $result['cleanups'][] = [
                'key' => $key,
                'label' => $cleanup['label'],
                'description' => $cleanup['description'],
                'bytes' => $cleanupBytes[$key] ?? 0,
            ];
        }

        return $result;
    }

    /**
     * Delete a file, or empty it (for a log a program is still writing to: deleting it
     * would not free the space until that program closes the file).
     *
     * @return array{freed_bytes: int, task_id: int}
     *
     * @throws InvalidArgumentException when the path may not be removed
     * @throws SshException|RemovalFailed
     */
    public function removeFile(Server $server, string $path, bool $empty, ?User $user = null): array
    {
        self::assertRemovable($path, $empty);

        $quoted = escapeshellarg($path);
        $action = $empty ? ": > {$quoted}" : "rm -f -- {$quoted}";

        // The checks run again on the server, against what the path is now: a symlink
        // anywhere in it, or a folder, is refused, so the path cannot be steered elsewhere.
        $bash = <<<BASH
            path={$quoted}
            [ -e "\$path" ] || { echo "The file is no longer there."; exit 3; }
            [ "\$(realpath -e -- "\$path")" = "\$path" ] || { echo "The path goes through a symbolic link, so it was left alone."; exit 4; }
            [ -f "\$path" ] || { echo "This is not a regular file, so it was left alone."; exit 5; }
            size=\$(stat -c %s -- "\$path")
            {$action}
            echo "freed=\$size"
            BASH;

        $name = ($empty ? 'Empty ' : 'Delete ').$path;
        [$ok, $output, $task] = $this->runRecorded($server, $name, $bash, 'storage-file', $user);

        if (! $ok) {
            throw new RemovalFailed(trim($output) !== '' ? trim($output) : 'The file could not be removed.');
        }

        preg_match('/^freed=(\d+)$/m', $output, $match);

        return ['freed_bytes' => (int) ($match[1] ?? 0), 'task_id' => $task->id];
    }

    /**
     * @return array{output: string, task_id: int}
     *
     * @throws SshException|RemovalFailed
     */
    public function clean(Server $server, string $key, ?User $user = null): array
    {
        $cleanup = self::CLEANUPS[$key] ?? throw new InvalidArgumentException("Unknown clean-up {$key}.");

        [$ok, $output, $task] = $this->runRecorded($server, 'Clean up: '.$cleanup['label'], $cleanup['run'], 'storage-clean', $user, 300);

        if (! $ok) {
            throw new RemovalFailed(trim($output) !== '' ? trim($output) : 'The clean-up failed.');
        }

        return ['output' => trim($output), 'task_id' => $task->id];
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertRemovable(string $path, bool $empty): void
    {
        $normal = $path !== ''
            && $path[0] === '/'
            && ! preg_match('#[\x00-\x1f]|//|/\./|/\.\./|/\.{1,2}$|/$#', $path);

        if (! $normal) {
            throw new InvalidArgumentException('Give the full path of one file.');
        }

        $underRoot = array_filter(self::REMOVABLE_ROOTS, fn (string $root) => str_starts_with($path, $root.'/'));
        if ($underRoot === []) {
            throw new InvalidArgumentException('Files can only be removed from home folders, logs, caches and temporary folders.');
        }

        if (($reason = self::protectedReason($path)) !== null) {
            throw new InvalidArgumentException("This is {$reason}, which is not removed here.");
        }

        if ($empty && ! self::canEmpty($path)) {
            throw new InvalidArgumentException('Only log files can be emptied. Delete other files instead.');
        }
    }

    public static function protectedReason(string $path): ?string
    {
        foreach (self::PROTECTED as $pattern => $reason) {
            if (preg_match($pattern, $path) === 1) {
                return $reason;
            }
        }

        return null;
    }

    /** Logs are emptied rather than deleted, so a program writing to one keeps a valid file. */
    public static function canEmpty(string $path): bool
    {
        return str_starts_with($path, '/var/log/') || (bool) preg_match('#\.log$|/logs/[^/]+$#', $path);
    }

    /**
     * Run a short script while the user waits, and record it as a finished task.
     *
     * @return array{0: bool, 1: string, 2: Task}
     *
     * @throws SshException
     */
    private function runRecorded(Server $server, string $name, string $bash, string $kind, ?User $user, int $timeout = 60): array
    {
        $started = now();
        $code = null;
        $output = '';
        $error = null;

        try {
            [$code, $output] = $this->captureWithCode($server, $bash, $timeout);
        } catch (SshException $e) {
            $error = $e->getMessage();
        }

        $task = Task::create([
            'server_id' => $server->id,
            'user_id' => $user?->id,
            'name' => mb_strimwidth($name, 0, 250, '…'),
            'status' => $code === 0 ? TaskStatus::Succeeded : TaskStatus::Failed,
            'lock_key' => $server->lockKey(),
            'script' => $bash,
            'steps' => [],
            'output' => Task::trimOutput($output),
            'exit_code' => $code,
            'error' => $error ?? ($code === 0 ? null : "The script exited with status {$code}."),
            'timeout' => $timeout,
            'meta' => ['kind' => $kind],
            'started_at' => $started,
            'finished_at' => now(),
        ]);

        if ($error !== null) {
            throw new SshException($error);
        }

        return [$code === 0, $output, $task];
    }

    private function capture(Server $server, string $bash, int $timeout): string
    {
        return $this->captureWithCode($server, $bash, $timeout)[1];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function captureWithCode(Server $server, string $bash, int $timeout): array
    {
        // Gathered on the server and sent in one piece: line by line costs a round trip each.
        $bash = 'out=$( { '.$bash."\n} 2>&1 ); code=\$?; printf '%s\\n' \"\$out\"; exit \$code";

        if ($server->ssh_user !== 'root') {
            $bash = 'sudo -n bash -c '.escapeshellarg($bash);
        }

        $session = $this->ssh->connect($server);

        try {
            return Remote::capture($session, $bash, $timeout);
        } finally {
            $session->disconnect();
        }
    }

    private function minKilobytes(): int
    {
        return intdiv(self::MIN_FILE_BYTES, 1024);
    }

    private function maxFiles(): int
    {
        return self::MAX_FILES;
    }
}
