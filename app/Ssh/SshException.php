<?php

namespace App\Ssh;

use RuntimeException;

class SshException extends RuntimeException
{
    public static function unreachable(string $host, int $port, string $reason): self
    {
        return new self("Could not reach {$host} on port {$port}: {$reason}");
    }

    public static function authenticationFailed(string $user, string $host, bool $withPassword): self
    {
        return new self($withPassword
            ? "The server rejected the password for {$user}@{$host}."
            : "The server rejected the panel's SSH key for {$user}@{$host}. The key may have been removed from authorized_keys.");
    }

    public static function hostKeyMismatch(string $host, string $expected, string $actual): self
    {
        return new self(
            "The host key of {$host} has changed (expected {$expected}, got {$actual}). "
            .'This happens when the server was rebuilt, or when something is intercepting the connection. '
            .'Nothing was sent to the server.'
        );
    }

    public static function timedOut(int $seconds): self
    {
        return new self("The command did not finish within {$seconds} seconds.");
    }

    public static function connectionLost(): self
    {
        return new self('The SSH connection was lost before the command finished.');
    }
}
