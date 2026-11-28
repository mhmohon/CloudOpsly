<?php

namespace App\Ssh;

use App\Models\Server;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use Throwable;

class PhpseclibConnector implements SshConnector
{
    public function __construct(private int $connectTimeout = 10) {}

    public function connect(Server $server, #[\SensitiveParameter] ?string $password = null): SshSession
    {
        $sftp = new SFTP($server->ip_address, $server->ssh_port, $this->connectTimeout);

        try {
            $hostKey = $sftp->getServerPublicHostKey();
        } catch (Throwable $e) {
            throw SshException::unreachable($server->ip_address, $server->ssh_port, $e->getMessage());
        }

        if ($hostKey === false) {
            throw SshException::unreachable($server->ip_address, $server->ssh_port, 'no valid host key was presented');
        }

        $fingerprint = KeyPair::fingerprint($hostKey);

        if ($server->host_key_fingerprint === null) {
            $server->forceFill(['host_key_fingerprint' => $fingerprint])->save();
        } elseif (! hash_equals($server->host_key_fingerprint, $fingerprint)) {
            throw SshException::hostKeyMismatch($server->ip_address, $server->host_key_fingerprint, $fingerprint);
        }

        $credential = $password ?? PublicKeyLoader::loadPrivateKey($server->private_key);

        try {
            $loggedIn = $sftp->login($server->ssh_user, $credential);
        } catch (Throwable $e) {
            throw SshException::unreachable($server->ip_address, $server->ssh_port, $e->getMessage());
        }

        if (! $loggedIn) {
            throw SshException::authenticationFailed($server->ssh_user, $server->ip_address, $password !== null);
        }

        return new PhpseclibSession($sftp);
    }
}
