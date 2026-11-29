<?php

use App\Enums\TaskStatus;
use App\Jobs\RunTask;
use App\Models\Server;
use App\Models\Task;
use App\Scripts\Script;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use App\Tasks\OutputCollector;
use App\Tasks\TaskCallback;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
});

class RecordingCallback implements TaskCallback
{
    /** @var list<array{int, string}> */
    public static array $calls = [];

    public function handle(Task $task): void
    {
        self::$calls[] = [$task->id, $task->status->value];
    }
}

function queueDiagnostics(Server $server, array $options = []): Task
{
    return Task::queue($server, 'Run diagnostics', Script::render('scripts.diagnostics'), ...$options);
}

it('plans steps and queues the job when a task is created', function () {
    Queue::fake();
    $server = Server::factory()->create();

    $task = queueDiagnostics($server);

    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($task->lock_key)->toBe("server:{$server->id}")
        ->and(array_column($task->steps, 'status'))->each->toBe('pending')
        ->and($task->steps)->toHaveCount(3);
    Queue::assertPushed(RunTask::class, fn (RunTask $job) => $job->task->is($task));
});

it('stores the script encrypted', function () {
    Queue::fake();
    $task = queueDiagnostics(Server::factory()->create());

    $stored = DB::table('tasks')->where('id', $task->id)->value('script');

    expect($stored)->not->toContain('Checking operating system')
        ->and($task->fresh()->script)->toContain('Checking operating system');
});

it('runs a task, streams steps, and cleans up the script', function () {
    $server = Server::factory()->create();
    $this->ssh->replies([
        "::step:: Checking operating system\nSystem: Ubuntu 24.04\n::st",
        "ep:: Checking access\nRunning as: root\n",
        "::step:: Checking resources\nCPU cores: 2",
    ]);

    $task = queueDiagnostics($server)->fresh();

    expect($task->status)->toBe(TaskStatus::Succeeded)
        ->and($task->exit_code)->toBe(0)
        ->and($task->error)->toBeNull()
        ->and($task->output)->toContain('CPU cores: 2')
        ->and(array_column($task->steps, 'status'))->toBe(['done', 'done', 'done'])
        ->and($task->started_at)->not->toBeNull()
        ->and($task->finished_at)->not->toBeNull();

    $path = ".panel/tasks/{$task->id}.sh";
    expect($this->ssh->uploads)->toHaveKey($path)
        ->and($this->ssh->uploads[$path])->toContain('step "Checking access"')
        ->and($this->ssh->commands)->toBe(['bash "$HOME"/'.$path.' 2>&1'])
        ->and($this->ssh->deleted)->toBe([$path])
        ->and($this->ssh->disconnected)->toBeTrue();
});

it('uses sudo when the SSH user is not root', function () {
    $server = Server::factory()->create(['ssh_user' => 'deploy']);

    $task = queueDiagnostics($server);

    expect($this->ssh->commands[0])->toBe('sudo -n bash "$HOME"/.panel/tasks/'.$task->id.'.sh 2>&1');
});

it('marks the step that was running as failed when the script fails', function () {
    $this->ssh->replies(["::step:: Checking operating system\n::step:: Checking access\nThe panel needs root\n"], exitCode: 1);

    $task = queueDiagnostics(Server::factory()->create())->fresh();

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->exit_code)->toBe(1)
        ->and($task->error)->toBe('The script exited with status 1.')
        ->and(array_column($task->steps, 'status'))->toBe(['done', 'failed', 'pending']);
});

it('records connection errors as a failed task', function () {
    $this->ssh->connectError = SshException::authenticationFailed('root', '10.0.0.1', false);

    $task = queueDiagnostics(Server::factory()->create())->fresh();

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error)->toContain('rejected the panel\'s SSH key')
        ->and($task->exit_code)->toBeNull();
});

it('keeps the output gathered before the connection dropped', function () {
    $this->ssh->replies(["::step:: Checking operating system\nSystem: Ubuntu\n"]);
    $this->ssh->runError = SshException::connectionLost();

    $task = queueDiagnostics(Server::factory()->create())->fresh();

    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->output)->toContain('System: Ubuntu')
        ->and($task->error)->toContain('connection was lost')
        ->and($task->steps[0]['status'])->toBe('failed');
});

it('saves output while the task is still running', function () {
    $server = Server::factory()->create();
    $seen = [];
    $this->ssh->replies(["::step:: Checking operating system\nfirst\n", "second\n"]);
    $this->ssh->betweenChunks = function () use (&$seen) {
        $task = Task::latest('id')->first();
        $seen[] = [$task->status, $task->output];
        usleep(1_050_000);
    };

    queueDiagnostics($server);

    expect($seen[0][0])->toBe(TaskStatus::Running)
        ->and($seen[1][1])->toContain('first');
});

it('calls the finish callback with the result', function () {
    RecordingCallback::$calls = [];
    $this->ssh->replies(['ok'], exitCode: 0);

    $task = queueDiagnostics(Server::factory()->create(), ['onFinish' => RecordingCallback::class]);

    expect(RecordingCallback::$calls)->toBe([[$task->id, 'succeeded']]);
});

it('rejects a callback that is not a TaskCallback', function () {
    Queue::fake();
    queueDiagnostics(Server::factory()->create(), ['onFinish' => stdClass::class]);
})->throws(InvalidArgumentException::class);

it('does not run a task twice', function () {
    $task = Task::factory()->create(['status' => TaskStatus::Succeeded]);

    (new RunTask($task))->handle($this->ssh);

    expect($this->ssh->commands)->toBe([]);
});

it('serialises tasks that share a lock key', function () {
    $task = Task::factory()->create(['lock_key' => 'server:42']);

    $middleware = (new RunTask($task))->middleware()[0];

    expect($middleware)->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware->key)->toBe('server:42')
        ->and($middleware->releaseAfter)->toBe(5);
});

it('fails a task when the worker gives up on it', function () {
    $task = Task::factory()->create(['status' => TaskStatus::Running, 'steps' => [['name' => 'A', 'status' => 'running']]]);

    (new RunTask($task))->failed(new RuntimeException('Job timed out'));

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)
        ->and($task->error)->toContain('Job timed out')
        ->and($task->steps[0]['status'])->toBe('failed');
});

it('retries a failed task as a new task with fresh steps', function () {
    Queue::fake();
    $failed = Task::factory()->failed()->create();

    $retry = $failed->retry();

    expect($retry->id)->not->toBe($failed->id)
        ->and($retry->retry_of_id)->toBe($failed->id)
        ->and($retry->script)->toBe($failed->script)
        ->and($retry->status)->toBe(TaskStatus::Pending)
        ->and($retry->steps)->toBe([['name' => 'Checking', 'status' => 'pending']]);
    Queue::assertPushed(RunTask::class);
});

it('trims very long output from the front', function () {
    $long = str_repeat("line\n", 300_000);

    $trimmed = Task::trimOutput($long."last\n");

    expect(strlen($trimmed))->toBeLessThanOrEqual(Task::MAX_OUTPUT_BYTES + 30)
        ->and($trimmed)->toStartWith("[earlier output trimmed]\nline")
        ->and($trimmed)->toEndWith("last\n");
});

it('finds step markers split across chunks', function () {
    $collector = new OutputCollector;

    expect($collector->push('::st'))->toBe([])
        ->and($collector->push("ep:: One\nnoise ::step:: not a marker\n::warn:: careful\n::step:: Tw"))->toBe([['step', 'One'], ['warn', 'careful']])
        ->and($collector->finish())->toBe([['step', 'Tw']])
        ->and((new OutputCollector)->push("::step:: Two\n"))->toBe([['step', 'Two']]);
});

it('keeps a warning on the step that printed it, even when the task succeeds', function () {
    $server = Server::factory()->create();
    $this->ssh->replies([
        "::step:: Checking operating system\n::warn:: optional part failed\n::step:: Checking access\n::step:: Checking resources\n",
    ]);

    $task = queueDiagnostics($server)->fresh();

    expect($task->status)->toBe(TaskStatus::Succeeded)
        ->and(array_column($task->steps, 'status'))->toBe(['warning', 'done', 'done']);
});

it('fails tasks that stopped responding', function () {
    $stale = Task::factory()->create(['status' => TaskStatus::Running, 'timeout' => 60, 'started_at' => now()->subMinutes(20)]);
    $fresh = Task::factory()->create(['status' => TaskStatus::Running, 'timeout' => 60, 'started_at' => now()->subMinutes(2)]);

    $this->artisan('panel:reap-tasks')->assertSuccessful();

    expect($stale->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($fresh->fresh()->status)->toBe(TaskStatus::Running);
});

it('saves a new step at once, without waiting for more output', function () {
    $server = Server::factory()->create();
    $seen = [];
    $this->ssh->replies(["::step:: Checking operating system\n", "::step:: Checking access\n"]);
    // No pause between chunks: only the step change can trigger the save.
    $this->ssh->betweenChunks = function () use (&$seen) {
        $seen[] = array_column(Task::latest('id')->first()->steps, 'status');
    };

    queueDiagnostics($server);

    expect($seen[1])->toBe(['done', 'running', 'pending']);
});

it('shows the steps before the one a retry continues from as skipped', function () {
    $server = Server::factory()->create();
    $this->ssh->replies(["::step:: Checking access\n::step:: Checking resources\n"]);

    $task = queueDiagnostics($server, ['resumeFrom' => 'Checking access'])->fresh();

    expect($task->status)->toBe(TaskStatus::Succeeded)
        ->and(array_column($task->steps, 'status'))->toBe(['skipped', 'done', 'done']);
});

it('runs skipped steps after all when the script starts earlier than planned', function () {
    Queue::fake();
    $task = queueDiagnostics(Server::factory()->create(), ['resumeFrom' => 'Checking resources']);
    expect(array_column($task->steps, 'status'))->toBe(['skipped', 'skipped', 'pending']);

    $task->reachStep('Checking operating system');

    expect(array_column($task->steps, 'status'))->toBe(['running', 'pending', 'pending']);
});

it('plans every step when the step to continue from is not in the script', function () {
    Queue::fake();
    $task = queueDiagnostics(Server::factory()->create(), ['resumeFrom' => 'No such step']);

    expect(array_column($task->steps, 'status'))->each->toBe('pending');
});

it('names the step a failed task stopped at', function () {
    $task = Task::factory()->make(['steps' => [
        ['name' => 'One', 'status' => 'done'], ['name' => 'Two', 'status' => 'failed'], ['name' => 'Three', 'status' => 'pending'],
    ]]);

    expect($task->failedStep())->toBe('Two')
        ->and(Task::factory()->make(['steps' => []])->failedStep())->toBeNull();
});

it('keeps progress that is redrawn in place as one line', function () {
    $collector = new OutputCollector;

    $collector->push("Cloning into 'x'...\nReceiving objects:  10% (1/10)\rReceiving objects:  50%");
    $collector->push(" (5/10), 1.20 MiB | 14.00 KiB/s\r");
    expect($collector->output)->toBe("Cloning into 'x'...\nReceiving objects:  50% (5/10), 1.20 MiB | 14.00 KiB/s");

    $markers = $collector->push("Receiving objects: 100% (10/10), done.\n::step:: Next\nwindows line\r\nlast\r");

    expect($markers)->toBe([['step', 'Next']])
        ->and($collector->output)->toBe("Cloning into 'x'...\nReceiving objects: 100% (10/10), done.\n::step:: Next\nwindows line\nlast");
});
