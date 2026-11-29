<?php

namespace App\Servers;

use App\Ssh\SshSession;

/**
 * Read-only checks run before provisioning, to stop early on servers the panel can't manage.
 */
final class Preflight
{
    public const SUPPORTED_UBUNTU = ['22.04', '24.04', '26.04'];

    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /** Packages that mean the server is already hosting something. */
    private const EXISTING_SOFTWARE = ['nginx', 'apache2', 'caddy', 'mysql-server', 'mariadb-server', 'postgresql', 'docker-ce', 'docker.io'];

    private const SCRIPT = <<<'BASH'
        . /etc/os-release 2>/dev/null || true
        echo "os_id=${ID:-unknown}"
        echo "os_version=${VERSION_ID:-unknown}"
        echo "os_name=${PRETTY_NAME:-unknown}"
        echo "arch=$(dpkg --print-architecture 2>/dev/null || uname -m)"
        echo "uid=$(id -u)"
        if sudo -n true 2>/dev/null; then echo "sudo=yes"; else echo "sudo=no"; fi
        echo "memory_mb=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)"
        echo "disk_free_gb=$(df -Pk / | awk 'NR == 2 { print int($4 / 1048576) }')"
        for p in %s; do
            if dpkg-query -W -f='${Status}' "$p" 2>/dev/null | grep -q "install ok installed"; then echo "installed.$p=yes"; fi
        done
        BASH;

    /**
     * @return array{facts: array<string, string>, passed: bool, needs_confirmation: bool, checks: list<array{name: string, status: string, message: string}>}
     */
    public static function run(SshSession $session): array
    {
        [, $output] = Remote::capture($session, sprintf(self::SCRIPT, implode(' ', self::EXISTING_SOFTWARE)));

        return self::evaluate(Remote::keyValues($output));
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{facts: array<string, string>, passed: bool, needs_confirmation: bool, checks: list<array{name: string, status: string, message: string}>}
     */
    public static function evaluate(array $facts): array
    {
        $checks = [
            self::operatingSystem($facts),
            self::architecture($facts),
            self::access($facts),
            self::memory($facts),
            self::disk($facts),
            self::existingSoftware($facts),
        ];

        $statuses = array_column($checks, 'status');

        return [
            'facts' => $facts,
            'passed' => ! in_array(self::FAIL, $statuses, true),
            'needs_confirmation' => $checks[5]['status'] === self::WARN,
            'checks' => $checks,
        ];
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{name: string, status: string, message: string}
     */
    private static function operatingSystem(array $facts): array
    {
        $name = $facts['os_name'] ?? 'an unknown system';
        $version = $facts['os_version'] ?? '';

        if (($facts['os_id'] ?? '') === 'ubuntu' && in_array($version, self::SUPPORTED_UBUNTU, true)) {
            return self::check('Operating system', self::OK, $name);
        }

        if (($facts['os_id'] ?? '') === 'ubuntu' && version_compare($version, '26.04', '>')) {
            return self::check('Operating system', self::FAIL,
                "{$name} isn't supported yet: the panel has not been tested on it. Rebuild the server with Ubuntu 26.04.");
        }

        return self::check('Operating system', self::FAIL,
            "{$name} isn't supported. The panel needs Ubuntu 22.04, 24.04 or 26.04.");
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{name: string, status: string, message: string}
     */
    private static function architecture(array $facts): array
    {
        $arch = $facts['arch'] ?? 'unknown';

        return in_array($arch, ['amd64', 'arm64'], true)
            ? self::check('Processor', self::OK, $arch)
            : self::check('Processor', self::FAIL, "{$arch} isn't supported. The panel needs amd64 or arm64.");
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{name: string, status: string, message: string}
     */
    private static function access(array $facts): array
    {
        if (($facts['uid'] ?? '') === '0') {
            return self::check('Access', self::OK, 'Logged in as root');
        }

        return ($facts['sudo'] ?? '') === 'yes'
            ? self::check('Access', self::OK, 'Passwordless sudo')
            : self::check('Access', self::FAIL, 'This user is not root and cannot use sudo without a password. Connect as root, or allow passwordless sudo for this user.');
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{name: string, status: string, message: string}
     */
    private static function memory(array $facts): array
    {
        $mb = (int) ($facts['memory_mb'] ?? 0);
        $label = $mb >= 1024 ? round($mb / 1024, 1).' GB' : "{$mb} MB";

        return match (true) {
            $mb < 900 => self::check('Memory', self::WARN, "{$label}. That is tight for MySQL and PostgreSQL together; a 2 GB swap file will be added."),
            $mb < 3500 => self::check('Memory', self::OK, "{$label}. A 2 GB swap file will be added."),
            default => self::check('Memory', self::OK, $label),
        };
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{name: string, status: string, message: string}
     */
    private static function disk(array $facts): array
    {
        $gb = (int) ($facts['disk_free_gb'] ?? 0);

        return $gb < 10
            ? self::check('Disk', self::WARN, "{$gb} GB free. At least 10 GB is recommended.")
            : self::check('Disk', self::OK, "{$gb} GB free");
    }

    /**
     * @param  array<string, string>  $facts
     * @return array{name: string, status: string, message: string}
     */
    private static function existingSoftware(array $facts): array
    {
        $found = [];

        foreach ($facts as $key => $value) {
            if (str_starts_with($key, 'installed.') && $value === 'yes') {
                $found[] = substr($key, 10);
            }
        }

        return $found === []
            ? self::check('Fresh server', self::OK, 'No web server or database installed')
            : self::check('Fresh server', self::WARN,
                'Already installed: '.implode(', ', $found).'. The panel expects a fresh server and will change these packages\' configuration.');
    }

    /** @return array{name: string, status: string, message: string} */
    private static function check(string $name, string $status, string $message): array
    {
        return ['name' => $name, 'status' => $status, 'message' => $message];
    }
}
