<?php

namespace App\Ssh;

use phpseclib3\Net\SFTP;

class PhpseclibSession implements SshSession
{
    public function __construct(private SFTP $sftp) {}

    public function run(string $command, callable $onOutput, int $timeout): int
    {
        $this->sftp->setTimeout($timeout);

        $this->sftp->exec($command, function (string $chunk) use ($onOutput) {
            $onOutput($chunk);
        });

        if ($this->sftp->isTimeout()) {
            throw SshException::timedOut($timeout);
        }

        $status = $this->sftp->getExitStatus();

        if ($status === false) {
            throw SshException::connectionLost();
        }

        return $status;
    }

    public function upload(string $path, string $contents, int $mode = 0600): void
    {
        $directory = dirname($path);

        if ($directory !== '.' && ! $this->sftp->is_dir($directory)) {
            $this->sftp->mkdir($directory, 0700, true);
        }

        if (! $this->sftp->put($path, $contents)) {
            throw new SshException("Could not write {$path} on the server.");
        }

        $this->sftp->chmod($mode, $path);
    }

    public function delete(string $path): void
    {
        $this->sftp->delete($path, false);
    }

    public function disconnect(): void
    {
        $this->sftp->disconnect();
    }
}
