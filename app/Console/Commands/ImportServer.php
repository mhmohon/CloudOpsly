<?php

namespace App\Console\Commands;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Ssh\KeyPair;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use phpseclib3\Crypt\PublicKeyLoader;
use Throwable;

/**
 * A development aid until the one-click connect form exists (phase 2).
 * Registers a server that already trusts a key you hold.
 */
#[Signature('panel:server:import {name} {ip} {--port=22} {--user=root} {--key= : Path to a private key the server already trusts}')]
#[Description('Register an existing server using a private key it already trusts (development aid)')]
class ImportServer extends Command
{
    public function handle(): int
    {
        $path = (string) $this->option('key');

        if ($path === '' || ! is_readable($path)) {
            $this->components->error('Pass --key with the path to a readable private key.');

            return self::FAILURE;
        }

        try {
            $key = PublicKeyLoader::loadPrivateKey((string) file_get_contents($path));
        } catch (Throwable $e) {
            $this->components->error('That file is not a private key the panel can read: '.$e->getMessage());

            return self::FAILURE;
        }

        $publicKey = $key->getPublicKey()->toString('OpenSSH');

        $server = Server::create([
            'name' => $this->argument('name'),
            'ip_address' => $this->argument('ip'),
            'ssh_port' => (int) $this->option('port'),
            'ssh_user' => $this->option('user'),
            'status' => ServerStatus::Active,
            'private_key' => $key->toString('OpenSSH'),
            'public_key' => $publicKey,
        ]);

        $this->components->info("Server #{$server->id} added (key ".KeyPair::fingerprint($publicKey).').');
        $this->components->bulletList(["Run `php artisan panel:diagnose {$server->id}` to test the connection."]);

        return self::SUCCESS;
    }
}
