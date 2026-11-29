<?php

namespace App\Servers;

use App\Ssh\SshSession;

/**
 * Short commands run directly, while the user waits. Long work belongs in a Task.
 */
final class Remote
{
    /**
     * Run a bash snippet and return its exit code and combined output.
     *
     * @return array{0: int, 1: string}
     */
    public static function capture(SshSession $session, string $bash, int $timeout = 30): array
    {
        $output = '';

        $code = $session->run(
            'bash -c '.escapeshellarg($bash).' 2>&1',
            function (string $chunk) use (&$output) {
                $output .= $chunk;
            },
            $timeout,
        );

        return [$code, $output];
    }

    /**
     * Parse `key=value` lines. Later keys win; other lines are ignored.
     *
     * @return array<string, string>
     */
    public static function keyValues(string $output): array
    {
        $values = [];

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^([a-z0-9_.]+)=(.*)$/', trim($line), $match)) {
                $values[$match[1]] = $match[2];
            }
        }

        return $values;
    }
}
