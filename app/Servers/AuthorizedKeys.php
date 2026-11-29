<?php

namespace App\Servers;

use App\Models\Server;
use App\Ssh\SshException;
use App\Ssh\SshSession;

/**
 * Adds and removes the panel's public key in the SSH user's authorized_keys.
 */
final class AuthorizedKeys
{
    public static function add(SshSession $session, Server $server): void
    {
        $key = escapeshellarg(trim($server->public_key));

        [$code, $output] = Remote::capture($session, <<<BASH
            set -e
            umask 077
            mkdir -p ~/.ssh
            touch ~/.ssh/authorized_keys
            if [ -s ~/.ssh/authorized_keys ] && [ -n "\$(tail -c1 ~/.ssh/authorized_keys)" ]; then echo >> ~/.ssh/authorized_keys; fi
            grep -qxF {$key} ~/.ssh/authorized_keys || echo {$key} >> ~/.ssh/authorized_keys
            BASH);

        if ($code !== 0) {
            throw new SshException('Logged in, but could not add the panel\'s key to authorized_keys: '.trim($output));
        }
    }

    /**
     * Remove the key, matched by its key material so a changed comment still matches.
     */
    public static function remove(SshSession $session, Server $server): void
    {
        $parts = preg_split('/\s+/', trim($server->public_key)) ?: [];
        $material = escapeshellarg($parts[1] ?? trim($server->public_key));

        Remote::capture($session, <<<BASH
            f=~/.ssh/authorized_keys
            [ -f "\$f" ] || exit 0
            grep -vF -- {$material} "\$f" > "\$f.panel-tmp" || true
            cat "\$f.panel-tmp" > "\$f"
            rm -f "\$f.panel-tmp"
            BASH);
    }

    /**
     * The command a user pastes on a server that has no password login.
     */
    public static function pasteCommand(Server $server): string
    {
        $key = escapeshellarg(trim($server->public_key));

        return "mkdir -p ~/.ssh && chmod 700 ~/.ssh && echo {$key} >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys";
    }
}
