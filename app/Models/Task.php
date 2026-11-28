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
 *
 * @property TaskStatus $status
 * @property list<array{name: string, status: string}> $steps
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 */
class Task extends Model
{
    /** @use HasFactory<TaskFactory> */
    use HasFactory;

    /** The most output kept per task. Older output is trimmed from the front. */
    public const MAX_OUTPUT_BYTES = 1_000_000;

    public const STEP_PENDING = 'pending';

    public const STEP_RUNNING = 'running';

    public const STEP_DONE = 'done';

    public const STEP_FAILED = 'failed';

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
            'steps' => array_map(
                fn (string $step) => ['name' => $step, 'status' => self::STEP_PENDING],
                $script->plannedSteps(),
            ),
            'timeout' => $timeout,
            'on_finish' => $onFinish,
            'meta' => $meta,
        ]);

        RunTask::dispatch($task);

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

        RunTask::dispatch($task);

        return $task;
    }

    /**
     * Mark a step as reached: earlier steps are done, this one is running.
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
                $updated[] = ['name' => $step['name'], 'status' => self::STEP_DONE];
            } else {
                $updated[] = $step;
            }
        }

        $this->steps = $updated;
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
                    $succeeded => self::STEP_DONE,
                    $step['status'] === self::STEP_RUNNING => self::STEP_FAILED,
                    default => $step['status'],
                };

                return $step;
            }, $this->steps);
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
