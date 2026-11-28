<?php

namespace App\Ssh;

interface SshSession
{
    /**
     * Run a command, passing output to $onOutput as it arrives.
     *
     * @param  callable(string): void  $onOutput
     * @return int the command's exit code
     *
     * @throws SshException when the connection drops or the timeout passes
     */
    public function run(string $command, callable $onOutput, int $timeout): int;

    /**
     * Write a file, creating parent folders. Paths are relative to the SSH user's home.
     *
     * @throws SshException
     */
    public function upload(string $path, string $contents, int $mode = 0600): void;

    public function delete(string $path): void;

    public function disconnect(): void;
}
