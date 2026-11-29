<?php

namespace App\Servers;

use App\Models\Server;
use App\Ssh\SshConnector;
use App\Ssh\SshException;

/**
 * Reads what the server page shows about a server, in one SSH call: the system,
 * load, memory, disks, uptime, updates, firewall, services, open ports and the
 * processes using the most memory.
 */
final class ServerStats
{
    /**
     * Prints `key=value` lines. Lists repeat a key, with `|` between the fields of one entry.
     * Every command may be missing or fail on some systems, so each one is optional.
     */
    private const SCRIPT = <<<'BASH'
        export LC_ALL=C
        echo "cpus=$(nproc)"
        read -r l1 l5 l15 _ < /proc/loadavg
        echo "load=$l1 $l5 $l15"
        free -m | awk '/^Mem:/ { print "memory_total_mb=" $2; print "memory_used_mb=" $2 - $7 } /^Swap:/ { print "swap_total_mb=" $2; print "swap_used_mb=" $3 }'
        df -Pk / | awk 'NR == 2 { printf "disk_total_gb=%.1f\ndisk_used_gb=%.1f\n", $2 / 1048576, $3 / 1048576 }'
        df -PkT -x tmpfs -x devtmpfs -x squashfs -x overlay -x efivarfs 2>/dev/null | awk 'NR > 1 { printf "disk=%s|%s|%d|%d\n", $7, $2, $3 * 1024, $4 * 1024 }'
        # How long since the system started: from its first process, because in a container
        # /proc/uptime is the host's and does not reset when the container restarts.
        started=$(ps -o etimes= -p 1 2>/dev/null | tr -d ' ')
        echo "uptime_seconds=${started:-$(cut -d. -f1 /proc/uptime)}"
        . /etc/os-release 2>/dev/null && echo "os=${PRETTY_NAME:-}"
        echo "hostname=$(hostname -f 2>/dev/null || hostname)"
        echo "kernel=$(uname -r)"
        echo "arch=$(uname -m)"
        echo "virtualization=$(systemd-detect-virt 2>/dev/null || true)"
        echo "cpu_model=$(lscpu 2>/dev/null | sed -n 's/^Model name:[[:space:]]*//p' | head -n 1)"
        echo "timezone=$(timedatectl show -p Timezone --value 2>/dev/null || cat /etc/timezone 2>/dev/null)"
        # Ubuntu keeps the update count it shows at login in this file, refreshed daily.
        # Counting afresh (apt-check) takes seconds, too long for a page.
        if [ -f /var/lib/update-notifier/updates-available ]; then
            notice=/var/lib/update-notifier/updates-available
            echo "updates=$(sed -n 's/^\([0-9][0-9]*\) updates\{0,1\} can be applied immediately.*/\1/p' "$notice" | head -n 1 | grep . || echo 0)"
            echo "security_updates=$(sed -n 's/^\([0-9][0-9]*\) of these updates\{0,1\} \(is a\|are\) standard security updates\{0,1\}.*/\1/p' "$notice" | head -n 1 | grep . || echo 0)"
        fi
        if [ -f /var/run/reboot-required ]; then echo "reboot_required=1"; else echo "reboot_required=0"; fi
        # ufw status takes about a second; its config file says the same.
        if [ -f /etc/ufw/ufw.conf ]; then
            if grep -qs '^ENABLED=yes' /etc/ufw/ufw.conf; then echo "firewall=active"; else echo "firewall=inactive"; fi
        fi
        systemctl list-units --type=service --all --no-legend --plain 'nginx.service' 'php*-fpm.service' 'mysql.service' 'postgresql.service' 'redis-server.service' 'supervisor.service' 'cron.service' 'fail2ban.service' 'ssh.service' 2>/dev/null \
            | awk '{ name = $1; sub(/\.service$/, "", name); print "service=" name "|" $3 "|" $4 }'
        ss -Htlnp 2>/dev/null | awk '{ program = "-"; if (match($0, /\(\("[^"]+"/)) program = substr($0, RSTART + 3, RLENGTH - 4); print "port=" $4 "|" program }' | sort -u
        # CPU use right now: top's second reading covers the half second after its first.
        # Its own process is left out, since it is busy only because it is measuring.
        top -b -n 2 -d 0.5 -w 512 -o %CPU 2>/dev/null | awk '
            /^%Cpu/ { line = $0 }
            /^ *PID +USER/ { block++; rows = 0; next }
            block == 2 && rows < 8 && NF >= 12 && $12 != "top" && $9 + 0 > 0 {
                rows++; command = $12; for (i = 13; i <= NF; i++) command = command " " $i
                print "cpu_process=" $1 "|" $2 "|" $9 "|" $10 "|" $6 "|" command
            }
            END { print "cpu_now=" line }' | while IFS= read -r row; do
                # top cuts user names to 8 characters; ps gives the whole name.
                case "$row" in
                    cpu_process=*)
                        rest=${row#cpu_process=}; pid=${rest%%|*}; rest=${rest#*|}
                        name=$(ps -o user:64= -p "$pid" 2>/dev/null | tr -d ' ')
                        echo "cpu_process=$pid|${name:-${rest%%|*}}|${rest#*|}" ;;
                    *) echo "$row" ;;
                esac
            done
        # By memory: ps can only give CPU averaged over a process's whole life, which misleads.
        ps -eo pid=,user=,pcpu=,pmem=,rss=,comm= --sort=-rss 2>/dev/null | head -n 8 | awk '{ print "process=" $1 "|" $2 "|" $3 "|" $4 "|" $5 "|" $6 }'
        BASH;

    public function __construct(private SshConnector $ssh) {}

    /**
     * @return array<string, mixed>
     *
     * @throws SshException
     */
    public function refresh(Server $server): array
    {
        $session = $this->ssh->connect($server);

        try {
            // The output is gathered first and sent in one piece: line by line, each small
            // packet costs a round trip, which adds seconds for a server far away.
            $script = 'out=$( { '.self::SCRIPT."\n} 2>&1 ); printf '%s\\n' \"\$out\"";
            $script = $server->ssh_user === 'root' ? $script : 'sudo -n bash -c '.escapeshellarg($script);
            [, $output] = Remote::capture($session, $script, 20);
        } finally {
            $session->disconnect();
        }

        $stats = self::parse($output);

        $server->forceFill(['stats' => $stats, 'stats_updated_at' => now()])->save();

        return $stats;
    }

    /**
     * Shares of CPU time over the last half second, from top's "%Cpu(s): 1.2 us, 0.4 sy, ..." line.
     *
     * @return array{busy: float, user: float, system: float, iowait: float, steal: float}|null
     */
    private static function cpu(string $line): ?array
    {
        if (! preg_match_all('/([\d.]+)\s*(us|sy|ni|id|wa|hi|si|st)\b/', $line, $matches, PREG_SET_ORDER)) {
            return null;
        }

        $share = [];
        foreach ($matches as [, $value, $key]) {
            $share[$key] = (float) $value;
        }

        if (! isset($share['id'])) {
            return null;
        }

        return [
            'busy' => round(max(0, 100 - $share['id']), 1),
            'user' => round(($share['us'] ?? 0) + ($share['ni'] ?? 0), 1),
            'system' => round(($share['sy'] ?? 0) + ($share['hi'] ?? 0) + ($share['si'] ?? 0), 1),
            'iowait' => $share['wa'] ?? 0.0,
            // Time the host gave to other machines while this one wanted it: high on an oversold VPS.
            'steal' => $share['st'] ?? 0.0,
        ];
    }

    /** top prints memory in KiB, or with a unit (m, g, t) once a value is large. */
    private static function topMemoryMb(string $value): int
    {
        if (! preg_match('/^([\d.]+)([kmgt]?)$/i', $value, $match)) {
            return 0;
        }

        $factor = match (strtolower($match[2])) {
            'm' => 1,
            'g' => 1024,
            't' => 1024 * 1024,
            default => 1 / 1024,
        };

        return (int) round((float) $match[1] * $factor);
    }

    /**
     * @return array<string, mixed>
     */
    public static function parse(string $output): array
    {
        $values = [];
        $lists = ['disk' => [], 'service' => [], 'port' => [], 'process' => [], 'cpu_process' => []];

        foreach (explode("\n", $output) as $line) {
            if (! preg_match('/^([a-z0-9_]+)=(.*)$/', trim($line), $match)) {
                continue;
            }

            [, $key, $value] = $match;
            if (array_key_exists($key, $lists)) {
                $lists[$key][] = explode('|', $value);
            } else {
                $values[$key] = trim($value);
            }
        }

        $load = array_map('floatval', explode(' ', $values['load'] ?? ''));
        $text = fn (string $key) => ($values[$key] ?? '') !== '' ? mb_scrub($values[$key], 'UTF-8') : null;
        $count = fn (string $key) => isset($values[$key]) && is_numeric($values[$key]) ? (int) $values[$key] : null;

        return [
            'cpus' => (int) ($values['cpus'] ?? 0),
            'load' => array_slice(array_pad($load, 3, 0.0), 0, 3),
            'memory_total_mb' => (int) ($values['memory_total_mb'] ?? 0),
            'memory_used_mb' => (int) ($values['memory_used_mb'] ?? 0),
            'swap_total_mb' => (int) ($values['swap_total_mb'] ?? 0),
            'swap_used_mb' => (int) ($values['swap_used_mb'] ?? 0),
            'disk_total_gb' => (float) ($values['disk_total_gb'] ?? 0),
            'disk_used_gb' => (float) ($values['disk_used_gb'] ?? 0),
            'uptime_seconds' => (int) ($values['uptime_seconds'] ?? 0),
            'os' => $text('os'),
            'hostname' => $text('hostname'),
            'kernel' => $text('kernel'),
            'arch' => $text('arch'),
            'virtualization' => in_array($values['virtualization'] ?? '', ['', 'none'], true) ? null : $values['virtualization'],
            'cpu_model' => $text('cpu_model'),
            'timezone' => $text('timezone'),
            'updates' => $count('updates'),
            'security_updates' => $count('security_updates'),
            'reboot_required' => ($values['reboot_required'] ?? '0') === '1',
            'firewall' => $text('firewall'),
            'disks' => array_values(array_map(fn (array $d) => [
                'mount' => (string) $d[0],
                'type' => (string) $d[1],
                'total_bytes' => (int) $d[2],
                'used_bytes' => (int) $d[3],
            ], array_filter($lists['disk'], fn (array $d) => count($d) === 4))),
            'services' => array_values(array_map(fn (array $s) => [
                'name' => (string) $s[0],
                'active' => (string) $s[1],
                'state' => (string) $s[2],
            ], array_filter($lists['service'], fn (array $s) => count($s) === 3))),
            'ports' => array_values(array_map(fn (array $p) => [
                'address' => (string) $p[0],
                'program' => (string) $p[1],
                // Only loopback addresses are unreachable from outside the server.
                'public' => ! preg_match('/^(127\.|\[::1\]|localhost|::1)/', (string) $p[0]) && ! str_contains((string) $p[0], '%lo'),
            ], array_filter($lists['port'], fn (array $p) => count($p) === 2))),
            'cpu' => self::cpu($values['cpu_now'] ?? ''),
            'cpu_processes' => array_values(array_map(fn (array $p) => [
                'pid' => (int) $p[0],
                'user' => (string) $p[1],
                'cpu' => (float) $p[2],
                'memory' => (float) $p[3],
                'rss_mb' => self::topMemoryMb((string) $p[4]),
                'command' => (string) $p[5],
            ], array_filter($lists['cpu_process'], fn (array $p) => count($p) === 6))),
            'processes' => array_values(array_map(fn (array $p) => [
                'pid' => (int) $p[0],
                'user' => (string) $p[1],
                'cpu' => (float) $p[2],
                'memory' => (float) $p[3],
                'rss_mb' => (int) round(((int) $p[4]) / 1024),
                'command' => (string) $p[5],
            ], array_filter($lists['process'], fn (array $p) => count($p) === 6))),
        ];
    }
}
