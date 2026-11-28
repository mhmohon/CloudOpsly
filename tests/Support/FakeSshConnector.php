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

    public function connect(Server $server, #[\SensitiveParameter] ?string $password = null): SshSession
    {
        if ($this->connectError !== null) {
            throw $this->connectError;
        }

        return $this;
    }

    public function run(string $command, callable $onOutput, int $timeout): int
    {
        $this->commands[] = $command;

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
}
