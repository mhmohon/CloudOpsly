<?php

namespace Tests\Support;

use App\Models\Server;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use App\Ssh\SshSession;

/**
 * Stands in for SSH in tests. Replays scripted output and records what was sent.
 */
class FakeSshConnector implements SshConnector, SshSession
{
    /** @var list<string> */
    public array $chunks = [];

    public int $exitCode = 0;

    public ?SshException $connectError = null;

    public ?SshException $runError = null;

    public bool $rejectPassword = false;

    public bool $rejectKey = false;

    /** @var list<?string> the password of each connection, null for key logins */
    public array $logins = [];

    /** @var array<string, array{0: string, 1: int}> output and exit code for commands containing the key */
    public array $responses = [];

    /** @var array<string, string> */
    public array $uploads = [];

    /** @var list<string> */
    public array $commands = [];

    /** @var list<string> */
    public array $deleted = [];

    public bool $disconnected = false;

    /** @var (callable(): void)|null runs between chunks, to observe state mid-task */
    public $betweenChunks = null;

    /**
     * @param  list<string>  $chunks
     */
    public function replies(array $chunks, int $exitCode = 0): static
    {
        $this->chunks = $chunks;
        $this->exitCode = $exitCode;

        return $this;
    }

    /**
     * Answer any command containing $needle with this output.
     */
    public function respond(string $needle, string $output, int $exitCode = 0): static
    {
        $this->responses[$needle] = [$output, $exitCode];

        return $this;
    }

    /** @var list<array{0: string, 1: int}> */
    public array $queued = [];

    /**
     * Answer the next commands with these outputs, one each, before anything else.
     */
    public function queue(string ...$outputs): static
    {
        foreach ($outputs as $output) {
            $this->queued[] = [$output, 0];
        }

        return $this;
    }

    public function connect(Server $server, #[\SensitiveParameter] ?string $password = null): SshSession
    {
        if ($this->connectError !== null) {
            throw $this->connectError;
        }

        if ($password !== null && $this->rejectPassword) {
            throw SshException::authenticationFailed($server->ssh_user, $server->ip_address, true);
        }

        if ($password === null && $this->rejectKey) {
            throw SshException::authenticationFailed($server->ssh_user, $server->ip_address, false);
        }

        $this->logins[] = $password;

        return $this;
    }

    public function run(string $command, callable $onOutput, int $timeout): int
    {
        $this->commands[] = $command;

        if ($this->queued !== []) {
            [$output, $code] = array_shift($this->queued);
            $onOutput($output);

            return $code;
        }

        foreach ($this->responses as $needle => [$output, $code]) {
            if (str_contains($command, $needle)) {
                $onOutput($output);

                return $code;
            }
        }

        foreach ($this->chunks as $chunk) {
            $onOutput($chunk);

            if ($this->betweenChunks !== null) {
                ($this->betweenChunks)();
            }
        }

        if ($this->runError !== null) {
            throw $this->runError;
        }

        return $this->exitCode;
    }

    public function upload(string $path, string $contents, int $mode = 0600): void
    {
        $this->uploads[$path] = $contents;
    }

    public function delete(string $path): void
    {
        $this->deleted[] = $path;
    }

    public function disconnect(): void
    {
        $this->disconnected = true;
    }

    public function ranCommandContaining(string $needle): bool
    {
        foreach ($this->commands as $command) {
            if (str_contains($command, $needle)) {
                return true;
            }
        }

        return false;
    }
}
