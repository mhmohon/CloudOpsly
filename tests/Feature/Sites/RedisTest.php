<?php

use App\Enums\ServerStatus;
use App\Enums\SiteType;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\RedisUser;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Servers\ServerWiper;
use App\Sites\Dns;
use App\Sites\SiteScripts;
use App\Sites\SiteSetupFinished;
use App\Ssh\SshConnector;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->app->instance(SshConnector::class, new FakeSshConnector);
    $this->app->instance(Dns::class, new class extends Dns
    {
        public function addresses(string $domain): array
        {
            return [];
        }
    });
    $this->actingAs(User::factory()->create());
});

function redisServer(array $software = []): Server
{
    return Server::factory()->create([
        'status' => ServerStatus::Active,
        'software' => ['nginx' => '1.24.0', 'php' => ['8.5' => '8.5.13'], 'node' => '26.13.1', 'mysql' => '8.0.46', 'redis' => '7.0.15', ...$software],
    ]);
}

function redisSite(array $attributes = []): Site
{
    return Site::factory()->create(['server_id' => redisServer()->id, ...$attributes]);
}

function finish(Task $task, string $status = 'succeeded'): void
{
    $task->forceFill(['status' => $status])->save();
    app($task->on_finish)->handle($task);
}

it('gives a Laravel site its own Redis user, databases and drivers', function () {
    $site = redisSite();

    $this->post(route('sites.redis.store', $site))->assertRedirect();

    $redis = RedisUser::sole();
    expect($redis->site_id)->toBe($site->id)
        ->and($redis->username)->toBe($site->system_user)
        ->and($redis->prefix)->toBe($site->system_user.':')
        ->and([$redis->database, $redis->cache_database])->toBe([2, 3])
        ->and(strlen($redis->password))->toBe(40)
        ->and($redis->status)->toBe(RedisUser::STATUS_CREATING);

    $task = Task::sole();
    expect($task->lock_key)->toBe("server:{$site->server_id}")
        ->and($task->script)
        ->toContain("ACL SETUSER {$site->system_user} reset on >{$redis->password} ~{$site->system_user}:* &{$site->system_user}:* +@all -@dangerous +flushdb +info")
        ->toContain("set_env \"\$ENV_FILE\" REDIS_USERNAME '{$site->system_user}'")
        ->toContain("set_env \"\$ENV_FILE\" REDIS_CACHE_DB '3'")
        ->toContain("set_env \"\$ENV_FILE\" HORIZON_PREFIX '{$site->system_user}:horizon:'")
        ->toContain("set_env \"\$ENV_FILE\" CACHE_STORE 'redis'")
        ->toContain("set_env \"\$ENV_FILE\" QUEUE_CONNECTION 'redis'")
        ->toContain("set_env \"\$ENV_FILE\" SESSION_DRIVER 'redis'")
        ->toContain('as_site php artisan optimize')
        ->not->toContain('REDIS_URL')
        ->and($task->meta)->not->toHaveKey('password');

    finish($task);
    expect($redis->fresh()->status)->toBe(RedisUser::STATUS_ACTIVE);
});

it('gives each site its own pair of databases, reusing freed ones', function () {
    $server = redisServer();
    $sites = Site::factory()->count(3)->create(['server_id' => $server->id]);

    foreach ($sites as $site) {
        $this->post(route('sites.redis.store', $site))->assertRedirect();
    }
    expect(RedisUser::orderBy('id')->pluck('database')->all())->toBe([2, 4, 6]);

    RedisUser::where('database', 4)->delete();
    expect(RedisUser::freeDatabases($server))->toBe([4, 5]);
});

it('refuses another site when Redis has no databases left', function () {
    $server = redisServer();
    for ($database = RedisUser::FIRST_DATABASE; $database + 1 < RedisUser::DATABASES; $database += 2) {
        RedisUser::factory()->create([
            'site_id' => Site::factory()->create(['server_id' => $server->id])->id,
            'database' => $database,
            'cache_database' => $database + 1,
        ]);
    }

    $site = Site::factory()->create(['server_id' => $server->id]);
    $this->post(route('sites.redis.store', $site))->assertStatus(409);
});

it('writes connection settings, with a URL, into the .env of PHP and Node.js sites', function (SiteType $type) {
    $site = redisSite(['type' => $type, 'node_port' => 3005, 'php_version' => $type->usesPhp() ? '8.5' : null]);

    $this->post(route('sites.redis.store', $site))->assertRedirect();

    $redis = RedisUser::sole();
    expect(Task::sole()->script)
        ->toContain("REDIS_URL 'redis://{$redis->username}:{$redis->password}@127.0.0.1:6379/2'")
        ->toContain("REDIS_PREFIX '{$redis->prefix}'")
        ->not->toContain('CACHE_STORE')
        ->not->toContain('php artisan optimize');
})->with([SiteType::Php, SiteType::Node]);

it('writes the Redis Object Cache settings into wp-config.php for WordPress', function () {
    $site = redisSite(['type' => SiteType::WordPress, 'repository' => null, 'web_directory' => '']);

    $this->post(route('sites.redis.store', $site))->assertRedirect();

    $redis = RedisUser::sole();
    expect(Task::sole()->script)
        ->toContain("config set WP_REDIS_PASSWORD '['\\''{$redis->username}'\\'', '\\''{$redis->password}'\\'']' --raw --quiet")
        ->toContain("config set WP_REDIS_DATABASE '2' --raw --quiet")
        ->toContain("config set WP_REDIS_PREFIX '{$redis->prefix}' --quiet")
        ->not->toContain('set_env "$ENV_FILE"');
});

it('refuses Redis for static sites, servers without it, and sites that have it', function () {
    $static = redisSite(['type' => SiteType::Static]);
    $this->post(route('sites.redis.store', $static))->assertStatus(409);

    $noRedis = Site::factory()->create();
    $this->post(route('sites.redis.store', $noRedis))->assertStatus(409);

    $site = redisSite();
    $this->post(route('sites.redis.store', $site))->assertRedirect();
    $this->post(route('sites.redis.store', $site))->assertStatus(409);

    expect(RedisUser::count())->toBe(1);
});

it('tries a failed Redis user again with the same databases', function () {
    $site = redisSite();
    $redis = RedisUser::factory()->create(['site_id' => $site->id, 'status' => RedisUser::STATUS_FAILED, 'database' => 8, 'cache_database' => 9]);

    $this->post(route('sites.redis.store', $site))->assertRedirect();

    expect(RedisUser::sole()->id)->toBe($redis->id)
        ->and($redis->fresh()->status)->toBe(RedisUser::STATUS_CREATING)
        ->and(Task::sole()->script)->toContain("REDIS_DB '8'");
});

it('shows the password only on request, to signed-in people', function () {
    $site = redisSite();
    $redis = RedisUser::factory()->create(['site_id' => $site->id]);

    $this->get(route('sites.show', $site))
        ->assertInertia(fn ($page) => $page
            ->where('redis.username', $redis->username)
            ->where('redis.database', 2)
            ->missing('redis.password')
            ->where('redisAvailable', true)
            ->where('redisFirstOnServer', false));

    $this->getJson(route('sites.redis.credentials', $site))
        ->assertOk()
        ->assertJson(['username' => $redis->username, 'password' => $redis->password, 'database' => 2, 'cache_database' => 3]);

    auth()->logout();
    $this->getJson(route('sites.redis.credentials', $site))->assertUnauthorized();
});

it('keeps a new password only once Redis has accepted it', function () {
    $site = redisSite();
    $redis = RedisUser::factory()->create(['site_id' => $site->id]);
    $old = $redis->password;

    $this->post(route('sites.redis.password', $site))->assertRedirect();
    $task = Task::sole();
    $new = decrypt($task->meta['password']);

    expect($new)->not->toBe($old)
        ->and($task->script)->toContain(">{$new}")->toContain("REDIS_PASSWORD '{$new}'")
        ->and($redis->fresh()->password)->toBe($old);

    finish($task, 'failed');
    expect($redis->fresh()->password)->toBe($old);

    finish($task);
    expect($redis->fresh()->password)->toBe($new);
});

it('lets only admins remove Redis, which puts Laravel back on the database driver', function () {
    $site = redisSite();
    $redis = RedisUser::factory()->create(['site_id' => $site->id]);

    $this->actingAs(User::factory()->member()->create())
        ->delete(route('sites.redis.destroy', $site))->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->delete(route('sites.redis.destroy', $site))->assertRedirect();

    $task = Task::sole();
    expect($redis->fresh()->status)->toBe(RedisUser::STATUS_REMOVING)
        ->and($task->script)
        ->toContain("ACL DELUSER {$redis->username}")
        ->toContain('unset_env "$ENV_FILE" REDIS_PASSWORD')
        ->toContain('set_env "$ENV_FILE" "$key" database')
        ->not->toContain('unset_env "$ENV_FILE" CACHE_STORE');

    // Nothing else may change while it runs.
    $this->post(route('sites.redis.password', $site))->assertStatus(409);

    finish($task);
    expect(RedisUser::count())->toBe(0);
});

it('lets people with the user role add Redis', function () {
    $site = redisSite();

    $this->actingAs(User::factory()->member()->create())
        ->post(route('sites.redis.store', $site))->assertRedirect();

    expect(RedisUser::count())->toBe(1);
});

it('creates a site with Redis in its first setup', function () {
    $server = redisServer();

    $this->post(route('sites.store'), [
        'server_id' => $server->id,
        'type' => 'laravel',
        'domain' => 'shop.example.com',
        'repository' => 'acme/shop',
        'branch' => 'main',
        'php_version' => '8.5',
        'web_directory' => 'public',
        'deploy_script' => SiteType::Laravel->defaultDeployScript(),
        'redis' => true,
    ])->assertRedirect();

    $site = Site::sole();
    $redis = RedisUser::sole();
    $task = Task::find($site->setup_task_id);

    expect($redis->site_id)->toBe($site->id)
        ->and($redis->username)->toBe('shopexamplecom')
        ->and($task->steps)->toContain(['name' => 'Creating the Redis user', 'status' => Task::STEP_PENDING])
        ->and($task->script)
        ->toContain('ACL SETUSER shopexamplecom reset on')
        // The first deploy writes the settings into the new .env.
        ->toContain("set_env \"\$SITE_ROOT/shared/.env\" CACHE_STORE 'redis'")
        ->toContain("set_env \"\$SITE_ROOT/shared/.env\" REDIS_PASSWORD '{$redis->password}'");

    $task->forceFill(['status' => 'succeeded', 'steps' => array_map(fn ($s) => [...$s, 'status' => Task::STEP_DONE], $task->steps)])->save();
    (new SiteSetupFinished)->handle($task);

    expect($redis->fresh()->status)->toBe(RedisUser::STATUS_ACTIVE);
});

it('marks a Redis user failed when the setup did not get to it', function () {
    $site = redisSite(['status' => 'creating']);
    $redis = RedisUser::factory()->create(['site_id' => $site->id, 'status' => RedisUser::STATUS_CREATING]);
    $task = Task::factory()->create([
        'server_id' => $site->server_id,
        'status' => 'failed',
        'steps' => [['name' => 'Creating the Redis user', 'status' => Task::STEP_FAILED]],
        'meta' => ['kind' => 'site-setup', 'site_id' => $site->id],
    ]);
    $site->update(['setup_task_id' => $task->id]);

    (new SiteSetupFinished)->handle($task);

    expect($redis->fresh()->status)->toBe(RedisUser::STATUS_FAILED);
});

it('does not offer Redis when the server lacks it, or for static sites', function (string $type, array $software) {
    $server = redisServer($software);

    $this->post(route('sites.store'), [
        'server_id' => $server->id,
        'type' => $type,
        'domain' => 'shop.example.com',
        'repository' => 'acme/shop',
        'branch' => 'main',
        'php_version' => '8.5',
        'redis' => true,
    ])->assertSessionDoesntHaveErrors('type');

    expect(RedisUser::count())->toBe(0);
})->with([
    'static site' => ['static', []],
]);

it('rejects Redis on a server that does not have it', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'software' => ['nginx' => '1.24.0', 'php' => ['8.5' => '8.5.13']]]);

    $this->post(route('sites.store'), [
        'server_id' => $server->id,
        'type' => 'laravel',
        'domain' => 'shop.example.com',
        'repository' => 'acme/shop',
        'branch' => 'main',
        'php_version' => '8.5',
        'redis' => true,
    ])->assertSessionHasErrors('redis');
});

it('removes the Redis user with its site, and when sites are wiped', function () {
    $site = redisSite();
    $redis = RedisUser::factory()->create(['site_id' => $site->id]);

    $this->delete(route('sites.destroy', $site), ['confirm_domain' => $site->domain])->assertRedirect();
    expect(Task::sole()->script)->toContain("ACL DELUSER {$redis->username}");

    $wipe = ServerWiper::script($site->server, [ServerWiper::SITES]);
    expect($wipe->contents)->toContain("ACL DELUSER {$redis->username}");

    // Wiping the software deletes Redis with its data, so there is nothing to remove one by one.
    expect(ServerWiper::script($site->server)->contents)->not->toContain('ACL DELUSER');
});

it('renders every Redis script as valid bash', function () {
    $dir = sys_get_temp_dir().'/panel-redis-scripts-'.uniqid();
    mkdir($dir);

    foreach (SiteType::cases() as $type) {
        if (! $type->supportsRedis()) {
            continue;
        }

        $site = redisSite([
            'type' => $type, 'node_port' => 3005, 'php_version' => $type->usesPhp() ? '8.5' : null,
            'wordpress_target' => $type === SiteType::WordPress ? 'theme:x' : null,
        ]);
        $redis = RedisUser::factory()->create(['site_id' => $site->id]);
        $site->load('redisUser');
        $deployment = Deployment::factory()->create(['site_id' => $site->id]);
        $values = [...SiteScripts::base($site), ...SiteScripts::redisValues($site, $redis)];

        $scripts = [
            Script::render('scripts.redis.create', $values),
            Script::render('scripts.redis.password', $values),
            Script::render('scripts.redis.remove', $values),
            SiteScripts::create($site, $type->usesReleases() ? $deployment : null, Database::factory()->create(['server_id' => $site->server_id]), 'tok', false, ['title' => 'T', 'user' => 'u', 'email' => 'e@x.y', 'password' => 'p']),
            SiteScripts::delete($site, null),
        ];

        foreach ($scripts as $i => $script) {
            $path = "{$dir}/{$type->value}-{$i}.sh";
            file_put_contents($path, $script->contents);
            exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
            expect($code)->toBe(0, "{$type->value} script {$i}: ".implode("\n", $output));
        }
    }

    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);
});
