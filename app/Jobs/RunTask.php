<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use App\Tasks\OutputCollector;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Uploads a task's script to its server, runs it, and records the result.
 *
 * Tasks sharing a lock key run one at a time. A job that finds the lock taken
 * goes back on the queue and tries again a few seconds later.
 */
class RunTask implements ShouldQueue
{
    use Queueable;

    /** Seconds between saving output while a task runs. */
    public const FLUSH_INTERVAL = 1.0;

    /** A real exception is never retried automatically. The user decides with Retry. */
    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    public int $timeout;

    public function __construct(public Task $task)
    {
        $this->timeout = $task->timeout + 120;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->task->lock_key))
                ->releaseAfter(5)
                ->expireAfter($this->timeout),
        ];
    }

    /**
     * Waiting for a lock is not an error, so the job may be released back onto the
     * queue as often as needed within this window. It replaces a fixed try count.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(6);
    }

    public function handle(SshConnector $connector): void
    {
        $task = $this->task->fresh();

        if ($task === null || $task->status !== TaskStatus::Pending) {
            return;
        }

        $task->forceFill(['status' => TaskStatus::Running, 'started_at' => now()])->save();

        $collector = new OutputCollector;
        $session = null;
        $scriptPath = ".panel/tasks/{$task->id}.sh";

        try {
            $session = $connector->connect($task->server);
            $session->upload($scriptPath, $task->script, 0700);

            $lastFlush = microtime(true);
            $exitCode = $session->run(
                $this->command($task, $scriptPath),
                function (string $chunk) use ($task, $collector, &$lastFlush) {
                    $markers = $collector->push($chunk);

                    foreach ($markers as [$kind, $value]) {
                        $kind === 'step' ? $task->reachStep($value) : $task->warnStep();
                    }

                    // A new step is saved at once: the next output may be minutes away (composer, npm).
                    if ($markers !== [] || microtime(true) - $lastFlush >= self::FLUSH_INTERVAL) {
                        $this->saveOutput($task, $collector);
                        $lastFlush = microtime(true);
                    }
                },
                $task->timeout,
            );

            foreach ($collector->finish() as [$kind, $value]) {
                $kind === 'step' ? $task->reachStep($value) : $task->warnStep();
            }

            $this->finish($task, $collector, $exitCode === 0, $exitCode, null);
        } catch (SshException $e) {
            $this->finish($task, $collector, false, null, $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            $this->finish($task, $collector, false, null, 'The panel hit an unexpected error: '.$e->getMessage());
        } finally {
            if ($session !== null) {
                try {
                    $session->delete($scriptPath);
                    $session->disconnect();
                } catch (Throwable) {
                    // The script holds no secrets once removed; a failed cleanup only leaves the file behind.
                }
            }
        }
    }

    /**
     * Called by the queue when the job dies without handle() finishing, such as a worker timeout.
     */
    public function failed(?Throwable $exception): void
    {
        $task = $this->task->fresh();

        if ($task === null || $task->status->isFinished()) {
            return;
        }

        $this->finish($task, null, false, null, 'The task was stopped: '.($exception?->getMessage() ?? 'unknown reason'));
    }

    private function command(Task $task, string $scriptPath): string
    {
        $run = 'bash "$HOME"/'.$scriptPath.' 2>&1';

        return $task->server->ssh_user === 'root' ? $run : 'sudo -n '.$run;
    }

    private function saveOutput(Task $task, OutputCollector $collector): void
    {
        $task->output = Task::trimOutput($collector->output);
        $task->save();
    }

    private function finish(Task $task, ?OutputCollector $collector, bool $succeeded, ?int $exitCode, ?string $error): void
    {
        $task->settleSteps($succeeded);

        if ($collector !== null) {
            $task->output = Task::trimOutput($collector->output);
        }

        $task->forceFill([
            'status' => $succeeded ? TaskStatus::Succeeded : TaskStatus::Failed,
            'exit_code' => $exitCode,
            'error' => $error ?? ($succeeded ? null : "The script exited with status {$exitCode}."),
            'finished_at' => now(),
        ])->save();

        if ($task->on_finish !== null) {
            try {
                app($task->on_finish)->handle($task);
            } catch (Throwable $e) {
                Log::error("Task {$task->id} finished, but its callback failed.", ['exception' => $e]);
            }
        }
    }
}
