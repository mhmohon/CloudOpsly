<?php

use App\Backups\BackupRunner;
use App\Enums\DatabaseEngine;
use App\Enums\ServerStatus;
use App\Enums\SiteType;
use App\Models\Alert;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupStorage;
use App\Models\Database;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Ssh\SshConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create());

    $this->server = Server::factory()->create(['name' => 'Web 1', 'status' => ServerStatus::Active]);
    $this->storage = BackupStorage::create([
        'name' => 'R2', 'endpoint' => 'https://acct.r2.cloudflarestorage.com', 'region' => 'auto',
        'bucket' => 'backups', 'path_prefix' => 'panel', 'access_key' => 'AKID', 'secret_key' => 'SECRET-KEY-123', 'path_style' => true,
    ]);
    $this->mysql = Database::factory()->create(['server_id' => $this->server->id, 'name' => 'shop']);
    $this->postgres = Database::factory()->create(['server_id' => $this->server->id, 'name' => 'blog', 'engine' => DatabaseEngine::PostgreSql]);
    $this->site = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'shop.test', 'system_user' => 'shop', 'type' => SiteType::Laravel]);
});

function makePlan(array $attributes = []): BackupPlan
{
    $test = test();

    $plan = new BackupPlan([
        'name' => 'Nightly',
        'server_id' => $test->server->id,
        'backup_storage_id' => $test->storage->id,
        'databases' => [$test->mysql->id, $test->postgres->id],
        'sites' => [$test->site->id],
        'frequency' => 'daily',
        'time' => '02:00',
        'keep' => 7,
        'enabled' => true,
        ...$attributes,
    ]);
    $plan->scheduleNext()->save();

    return $plan;
}

it('signs links exactly as AWS documents', function () {
    // The example from AWS's "Authenticating Requests: Using Query Parameters" page.
    $storage = new BackupStorage([
        'endpoint' => 'https://s3.amazonaws.com', 'region' => 'us-east-1', 'bucket' => 'examplebucket',
        'access_key' => 'AKIAIOSFODNN7EXAMPLE', 'secret_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'path_style' => false,
    ]);

    $url = $storage->client()->presign('GET', 'test.txt', 86400, CarbonImmutable::parse('2013-05-24 00:00:00', 'UTC'));

    expect($url)->toStartWith('https://examplebucket.s3.amazonaws.com/test.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256')
        ->toEndWith('&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404');
});

it('puts the bucket in the path for path-style storage', function () {
    expect($this->storage->client()->presign('PUT', 'panel/a b.sql.gz', 60))
        ->toStartWith('https://acct.r2.cloudflarestorage.com/backups/panel/a%20b.sql.gz?');
});

it('tries storage out before saving it', function () {
    $stored = null;
    Http::fake(function (Request $request) use (&$stored) {
        return match ($request->method()) {
            'PUT' => tap(Http::response('', 200), function () use ($request, &$stored) {
                $stored = $request->body();
            }),
            'GET' => Http::response($stored),
            'DELETE' => Http::response('', 204),
        };
    });

    $this->post(route('backup-storage.store'), [
        'name' => 'B2', 'endpoint' => 'https://s3.us-west-004.backblazeb2.com', 'region' => 'us-west-004',
        'bucket' => 'my-backups', 'access_key' => 'key', 'secret_key' => 'secret', 'path_style' => true,
    ])->assertSessionHasNoErrors();

    expect(BackupStorage::where('name', 'B2')->sole()->secret_key)->toBe('secret');
    Http::assertSentCount(3);
});

it('explains why storage refused the test', function () {
    Http::fake(['*' => Http::response('<Error><Code>SignatureDoesNotMatch</Code><Message>The signature is wrong.</Message></Error>', 403)]);

    $this->post(route('backup-storage.store'), [
        'name' => 'Bad', 'endpoint' => 'https://s3.example.com', 'region' => 'us-east-1',
        'bucket' => 'b-1', 'access_key' => 'key', 'secret_key' => 'wrong',
    ])->assertSessionHasErrors(['endpoint' => 'The storage refused to upload (HTTP 403, SignatureDoesNotMatch). The signature is wrong. Check the secret key and region.']);

    expect(BackupStorage::where('name', 'Bad')->exists())->toBeFalse();
});

it('creates a plan and schedules its first run', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'UTC'));

    $this->post(route('backups.store'), [
        'name' => 'Weekly', 'server_id' => $this->server->id, 'backup_storage_id' => $this->storage->id,
        'databases' => [$this->mysql->id, 999], 'sites' => [], 'frequency' => 'weekly', 'weekday' => 0, 'time' => '03:15', 'keep' => 4,
    ])->assertRedirect();

    $plan = BackupPlan::sole();
    expect($plan->databases)->toBe([$this->mysql->id])
        ->and($plan->next_run_at->toDateTimeString())->toBe('2026-12-06 03:15:00')
        ->and($plan->describeSchedule())->toBe('Every Sunday at 03:15');
});

it('needs something to back up', function () {
    $this->post(route('backups.store'), [
        'name' => 'Empty', 'server_id' => $this->server->id, 'backup_storage_id' => $this->storage->id,
        'databases' => [], 'sites' => [], 'frequency' => 'daily', 'time' => '02:00', 'keep' => 4,
    ])->assertSessionHasErrors('databases');
});

it('lets members see backups but not change them', function () {
    $plan = makePlan();
    $this->actingAs(User::factory()->member()->create());

    $this->get(route('backups.index'))->assertInertia(fn (Assert $page) => $page->component('backups/index')->has('plans', 1));
    $this->post(route('backups.run', $plan))->assertForbidden();
    $this->post(route('backups.store'), [])->assertForbidden();
});

it('dumps, archives and uploads through signed links, never the keys', function () {
    Queue::fake();
    $plan = makePlan();

    $this->post(route('backups.run', $plan))->assertRedirect();

    $backup = Backup::sole();
    $task = Task::sole();
    expect($backup->status)->toBe(Backup::RUNNING)
        ->and($backup->task_id)->toBe($task->id)
        ->and(array_column($backup->files, 'key'))->each->toMatch('#^panel/web-1-\d+/plan-\d+/\d{4}-\d{2}-\d{2}-\d{6}/#')
        ->and($task->lock_key)->toBe("backup-plan:{$plan->id}")
        ->and($task->script)->toContain('mysqldump --single-transaction')
        ->and($task->script)->toContain("pg_dump --clean --if-exists 'blog'")
        ->and($task->script)->toContain("-C '/home/shop/shop.test' shared")
        ->and($task->script)->toContain('X-Amz-Signature=')
        ->and($task->script)->not->toContain('SECRET-KEY-123')
        ->and(array_column($task->steps, 'name'))->toBe([
            'Backing up database blog', 'Backing up database shop', 'Backing up files of shop.test',
        ]);
});

it('records sizes, keeps the newest backups and removes older ones from storage', function () {
    Http::fake(['*' => Http::response('', 204)]);
    $plan = makePlan(['keep' => 1]);
    $old = Backup::create([
        'backup_plan_id' => $plan->id, 'server_id' => $this->server->id, 'status' => Backup::SUCCEEDED,
        'files' => [['type' => 'database', 'id' => 1, 'name' => 'shop', 'key' => 'panel/old/database-shop.sql.gz', 'size' => 10]],
    ]);
    $this->ssh->replies(["::fact:: size.0=100\n::fact:: size.1=200\n::fact:: size.2=300\n"]);

    app(BackupRunner::class)->run($plan);

    $backup = Backup::query()->latest('id')->first();
    expect($backup->status)->toBe(Backup::SUCCEEDED)
        ->and($backup->size_bytes)->toBe(600)
        ->and(array_column($backup->files, 'size'))->toBe([100, 200, 300])
        ->and(Backup::find($old->id))->toBeNull();
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_contains($request->url(), '/backups/panel/old/database-shop.sql.gz?'));
});

it('raises an alert when a backup fails, resolved by the next one', function () {
    $plan = makePlan();
    $this->ssh->replies(['mysqldump: Got error: 1045'], 2);

    app(BackupRunner::class)->run($plan);

    expect(Backup::sole()->status)->toBe(Backup::FAILED)
        ->and(Alert::sole())->toMatchArray(['key' => "backup:{$plan->id}:failed", 'title' => 'The backup "Nightly" failed']);

    $this->ssh->replies(['::fact:: size.0=1']);
    app(BackupRunner::class)->run($plan);

    expect(Alert::sole()->resolved_at)->not->toBeNull();
});

it('does not start a second run of a plan while one is going', function () {
    Queue::fake();
    $plan = makePlan();
    app(BackupRunner::class)->run($plan);

    $this->post(route('backups.run', $plan))->assertRedirect();

    expect(Backup::count())->toBe(1);
});

it('starts plans when they are due, and plans the next run', function () {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 02:00:30', 'UTC'));
    $due = makePlan(['next_run_at' => null]);
    $due->forceFill(['next_run_at' => now()->subSeconds(30)])->save();
    makePlan(['name' => 'Later', 'time' => '05:00']);

    $this->artisan('panel:backups')->assertSuccessful();

    expect(Backup::count())->toBe(1)
        ->and($due->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-02 02:00:00');
});

it('restores a database after typing its name', function () {
    Queue::fake();
    $plan = makePlan();
    $backup = Backup::create([
        'backup_plan_id' => $plan->id, 'server_id' => $this->server->id, 'status' => Backup::SUCCEEDED,
        'files' => [['type' => 'database', 'id' => $this->mysql->id, 'name' => 'shop', 'engine' => 'mysql', 'key' => 'panel/x/database-shop.sql.gz', 'size' => 5]],
    ]);

    $this->post(route('backups.files.restore', [$backup, 0]), ['confirm_name' => 'nope'])->assertSessionHasErrors('confirm_name');
    $this->post(route('backups.files.restore', [$backup, 0]), ['confirm_name' => 'shop'])->assertSessionHasNoErrors();

    $task = Task::sole();
    expect($task->name)->toBe('Restore database shop')
        ->and($task->script)->toContain("mysql --default-character-set=utf8mb4 'shop'")
        ->and($task->script)->toContain('/backups/panel/x/database-shop.sql.gz?');
});

it('restores site files under the site lock', function () {
    Queue::fake();
    $plan = makePlan();
    $backup = Backup::create([
        'backup_plan_id' => $plan->id, 'server_id' => $this->server->id, 'status' => Backup::SUCCEEDED,
        'files' => [['type' => 'site', 'id' => $this->site->id, 'name' => 'shop.test', 'key' => 'panel/x/site-shop.test.tar.gz', 'size' => 5]],
    ]);

    $this->post(route('backups.files.restore', [$backup, 0]), ['confirm_name' => 'shop.test'])->assertSessionHasNoErrors();

    expect(Task::sole())
        ->lock_key->toBe("site:{$this->site->id}")
        ->script->toContain("tar -xzf \"\$WORK/backup.gz\" -C '/home/shop/shop.test' --no-same-owner");
});

it('refuses to restore a database that was deleted', function () {
    $plan = makePlan();
    $backup = Backup::create([
        'backup_plan_id' => $plan->id, 'server_id' => $this->server->id, 'status' => Backup::SUCCEEDED,
        'files' => [['type' => 'database', 'id' => 9999, 'name' => 'gone', 'key' => 'k', 'size' => 1]],
    ]);

    $this->post(route('backups.files.restore', [$backup, 0]), ['confirm_name' => 'gone'])
        ->assertSessionHasErrors(['confirm_name' => 'The database gone no longer exists on this server. Create it again with the same name, then restore.']);
});

it('downloads through a short-lived signed link', function () {
    $plan = makePlan();
    $backup = Backup::create([
        'backup_plan_id' => $plan->id, 'server_id' => $this->server->id, 'status' => Backup::SUCCEEDED,
        'files' => [['type' => 'database', 'id' => 1, 'name' => 'shop', 'key' => 'panel/x/database-shop.sql.gz', 'size' => 5]],
    ]);

    $response = $this->get(route('backups.files.download', [$backup, 0]))->assertRedirect();

    expect($response->headers->get('Location'))
        ->toStartWith('https://acct.r2.cloudflarestorage.com/backups/panel/x/database-shop.sql.gz?')
        ->toContain('X-Amz-Expires=600');
});

it('deletes a plan together with its backups in storage', function () {
    Http::fake(['*' => Http::response('', 204)]);
    $plan = makePlan();
    Backup::create(['backup_plan_id' => $plan->id, 'server_id' => $this->server->id, 'status' => Backup::SUCCEEDED,
        'files' => [['type' => 'database', 'id' => 1, 'name' => 'shop', 'key' => 'panel/x/a.sql.gz', 'size' => 5]]]);

    $this->delete(route('backups.destroy', $plan), ['confirm_name' => 'Nightly'])->assertRedirect(route('backups.index'));

    expect(BackupPlan::count())->toBe(0)->and(Backup::count())->toBe(0);
    Http::assertSentCount(1);
});

it('keeps storage that plans still use', function () {
    makePlan();

    $this->delete(route('backup-storage.destroy', $this->storage))->assertRedirect();

    expect($this->storage->fresh())->not->toBeNull();
});
