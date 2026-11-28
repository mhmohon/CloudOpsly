<?php

namespace App\Ssh;

use App\Models\Server;

interface SshConnector
{
    /**
     * Open a session to the server.
     *
     * Authenticates with the server's stored key, or with $password when given.
     * The server's host key is checked against the stored fingerprint before any
     * credentials are sent. When none is stored yet, the presented one is saved.
     *
     * @throws SshException
     */
    public function connect(Server $server, #[\SensitiveParameter] ?string $password = null): SshSession;
}
