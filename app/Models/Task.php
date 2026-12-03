<?php

namespace App\Models;

use App\Enums\TaskStatus;
use App\Jobs\RunTask;
use App\Scripts\Script;
use App\Tasks\TaskCallback;
use Carbon\CarbonImmutable;
use Database\Factories\TaskFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * One script run on a managed server, with its output and result.
 *
 * Steps are planned from the script's `step "..."` calls when the task is
 * created, then marked running/done as the script prints `::step::` markers.
 * A retry that continues from the step that failed marks the steps before it as skipped.
 *
 * @property TaskStatus $status
 * @property list<array{name: string, status: string}> $steps
 * @property array<string, mixed>|null $meta
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 */
class Task extends Model
{
    use Concerns\BelongsToWorkspaceThrough;

    /** The parent that decides which workspace a row belongs to. */
    public const WORKSPACE_THROUGH = 'server';

    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    /** The most output kept per task. Older output is trimmed from the front. */
    public const MAX_OUTPUT_BYTES = 1_000_000;

    public const STEP_PENDING = 'pending';

    public const STEP_RUNNING = 'running';

    public const STEP_DONE = 'done';

    public const STEP_FAILED = 'failed';

    /** Finished, but something optional in it did not work (such as SSL during setup). */
    public const STEP_WARNING = 'warning';

    /** Not run this time: it finished in the run this task continues. */
    public const STEP_SKIPPED = 'skipped';

    protected $fillable = [
        'server_id',
        'user_id',
        'retry_of_id',
        'name',
        'status',
        'lock_key',
        'script',
        'steps',
        'output',
        'exit_code',
        'error',
        'timeout',
        'on_finish',
        'meta',
        'started_at',
        'finished_at',
    ];

    protected $hidden = [
        'script',
    ];

    protected $attributes = [
        'status' => 'pending',
        'steps' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'status' => TaskStatus::class,
            'script' => 'encrypted',
            'steps' => 'array',
            'meta' => 'array',
            'exit_code' => 'integer',
            'timeout' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * Record a task and queue it to run on the server.
     *
     * @param  class-string<TaskCallback>|null  $onFinish  called once the task has succeeded or failed
     * @param  string|null  $lockKey  tasks sharing a lock key run one at a time; defaults to the server's lock
     * @param  array<string, mixed>  $meta  context for the callback
     * @param  string|null  $resumeFrom  the step the script continues from; the steps before it show as skipped
     */
    public static function queue(
        Server $server,
        string $name,
        Script $script,
        ?string $lockKey = null,
        ?string $onFinish = null,
        array $meta = [],
        int $timeout = 1800,
        ?User $user = null,
        ?string $resumeFrom = null,
    ): self {
        if ($onFinish !== null && ! is_subclass_of($onFinish, TaskCallback::class)) {
            throw new InvalidArgumentException("[{$onFinish}] must implement ".TaskCallback::class);
        }

        $task = self::create([
            'server_id' => $server->id,
            'user_id' => $user?->id,
            'name' => $name,
            'lock_key' => $lockKey ?? $server->lockKey(),
            'script' => $script->contents,
            'steps' => self::planSteps($script->plannedSteps(), $resumeFrom),
            'timeout' => $timeout,
            'on_finish' => $onFinish,
            'meta' => $meta,
        ]);

        RunTask::dispatch($task)->afterCommit();

        return $task;
    }

    /**
     * Queue a fresh copy of this task. Scripts are idempotent, so this is safe after a failure.
     */
    public function retry(?User $user = null): self
    {
        $task = self::create([
            ...$this->only(['server_id', 'name', 'lock_key', 'script', 'timeout', 'on_finish', 'meta']),
            'user_id' => $user?->id,
            'retry_of_id' => $this->id,
            'steps' => array_map(
                fn (array $step) => ['name' => $step['name'], 'status' => self::STEP_PENDING],
                $this->steps,
            ),
        ]);

        RunTask::dispatch($task)->afterCommit();

        return $task;
    }

    /**
     * @param  list<string>  $names
     * @return list<array{name: string, status: string}>
     */
    private static function planSteps(array $names, ?string $resumeFrom): array
    {
        $skipping = $resumeFrom !== null && in_array($resumeFrom, $names, true);
        $steps = [];

        foreach ($names as $name) {
            $skipping = $skipping && $name !== $resumeFrom;
            $steps[] = ['name' => $name, 'status' => $skipping ? self::STEP_SKIPPED : self::STEP_PENDING];
        }

        return $steps;
    }

    /**
     * The step a failed task stopped at, when it got as far as a step.
     */
    public function failedStep(): ?string
    {
        foreach ($this->steps as $step) {
            if ($step['status'] === self::STEP_FAILED) {
                return $step['name'];
            }
        }

        return null;
    }

    /**
     * Mark a step as reached: earlier steps are done, this one is running.
     *
     * A script that continues a failed run may start earlier than planned, when what
     * the failed run left behind is gone. Skipped steps from there on run after all.
     */
    public function reachStep(string $name): void
    {
        $steps = $this->steps;

        // A step the script announces without having planned it is appended.
        if (! in_array($name, array_column($steps, 'name'), true)) {
            $steps[] = ['name' => $name, 'status' => self::STEP_PENDING];
        }

        $reached = false;
        $updated = [];

        foreach ($steps as $step) {
            if ($step['name'] === $name) {
                $reached = true;
                $updated[] = ['name' => $step['name'], 'status' => self::STEP_RUNNING];
            } elseif (! $reached) {
                $kept = in_array($step['status'], [self::STEP_WARNING, self::STEP_SKIPPED], true);
                $updated[] = ['name' => $step['name'], 'status' => $kept ? $step['status'] : self::STEP_DONE];
            } else {
                $updated[] = ['name' => $step['name'], 'status' => $step['status'] === self::STEP_SKIPPED ? self::STEP_PENDING : $step['status']];
            }
        }

        $this->steps = $updated;
    }

    /**
     * Flag the step that is running now: it carries on, but ends with a warning.
     */
    public function warnStep(): void
    {
        $this->steps = array_map(
            /**
             * @param  array{name: string, status: string}  $step
             * @return array{name: string, status: string}
             */
            fn (array $step) => $step['status'] === self::STEP_RUNNING
                ? ['name' => $step['name'], 'status' => self::STEP_WARNING]
                : $step,
            $this->steps,
        );
    }

    /**
     * Settle every step once the task has finished.
     */
    public function settleSteps(bool $succeeded): void
    {
        $this->steps = array_map(
            /**
             * @param  array{name: string, status: string}  $step
             * @return array{name: string, status: string}
             */
            function (array $step) use ($succeeded) {
                $step['status'] = match (true) {
                    in_array($step['status'], [self::STEP_WARNING, self::STEP_SKIPPED], true) => $step['status'],
                    $succeeded => self::STEP_DONE,
                    $step['status'] === self::STEP_RUNNING => self::STEP_FAILED,
                    default => $step['status'],
                };

                return $step;
            }, $this->steps);
    }

    /**
     * Values the script printed as `::fact:: key=value` lines. Later lines win.
     *
     * @return array<string, string>
     */
    public function facts(): array
    {
        $facts = [];

        foreach (explode("\n", (string) $this->output) as $line) {
            if (preg_match('/^::fact:: ([a-z0-9_.]+)=(.*)$/', trim($line), $match)) {
                $facts[$match[1]] = trim($match[2]);
            }
        }

        return $facts;
    }

    public function stepStatus(string $name): ?string
    {
        foreach ($this->steps as $step) {
            if ($step['name'] === $name) {
                return $step['status'];
            }
        }

        return null;
    }

    public static function trimOutput(string $output): string
    {
        if (strlen($output) <= self::MAX_OUTPUT_BYTES) {
            return $output;
        }

        $tail = substr($output, -self::MAX_OUTPUT_BYTES);
        $tail = substr($tail, (int) strpos($tail, "\n") + 1);

        return "[earlier output trimmed]\n".$tail;
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
