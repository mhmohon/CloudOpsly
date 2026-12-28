<?php

use App\Databases\DatabaseTaskFinished;
use App\Enums\DatabaseEngine;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Enums\TaskStatus;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Sites\SiteDeleted;
use App\Sites\SiteManager;
use App\Sites\SiteScripts;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->actingAs(User::factory()->create());
});

it('requires login for site and database pages', function () {
    auth()->logout();
    $site = Site::factory()->create();

    foreach ([route('sites.index'), route('sites.create'), route('sites.show', $site), route('databases.index'), route('github.show')] as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }
});

it('shows a site without leaking secrets', function () {
    $site = Site::factory()->create(['wordpress_admin_password' => 'wp-secret']);
    Database::factory()->create(['server_id' => $site->server_id, 'site_id' => $site->id, 'password' => 'db-secret']);

    $response = $this->get(route('sites.show', $site));

    $response->assertInertia(fn (Assert $page) => $page->component('sites/show')->where('site.domain', $site->domain));
    expect($response->getContent())->not->toContain('wp-secret')->not->toContain('db-secret');
});

it('reads and saves the environment file', function () {
    $site = Site::factory()->create();
    $this->ssh->respond('/shared/.env', "APP_NAME=Shop\nAPP_DEBUG=false\n");

    $this->getJson(route('sites.environment', $site))->assertJson(['contents' => "APP_NAME=Shop\nAPP_DEBUG=false\n"]);

    $this->put(route('sites.environment.update', $site), ['contents' => "APP_NAME=New\n"])->assertRedirect();
    $script = Task::sole()->script;
    expect($script)->toContain("APP_NAME=New\n")
        ->and($script)->toContain('as_site php artisan optimize:clear')
        ->and($script)->toContain('as_site php artisan config:cache')
        ->and(strpos($script, 'optimize:clear'))->toBeLessThan(strpos($script, 'config:cache'));
});

it('runs only the cache steps chosen when saving the environment', function () {
    $site = Site::factory()->create();

    $this->put(route('sites.environment.update', $site), ['contents' => "A=1\n", 'clear_caches' => false, 'cache_config' => true])->assertRedirect();
    $script = Task::latest('id')->first()->script;
    expect($script)->toContain('php artisan config:cache')->and($script)->not->toContain('optimize:clear');

    $this->put(route('sites.environment.update', $site), ['contents' => "A=1\n", 'clear_caches' => true, 'cache_config' => false])->assertRedirect();
    $script = Task::latest('id')->first()->script;
    expect($script)->toContain('php artisan optimize:clear')->and($script)->not->toContain('config:cache');

    $this->put(route('sites.environment.update', $site), ['contents' => "A=1\n", 'clear_caches' => false, 'cache_config' => false])->assertRedirect();
    $script = Task::latest('id')->first()->script;
    expect($script)->not->toContain('optimize:clear')->and($script)->not->toContain('config:cache')
        ->and($script)->toContain('The site is using the new settings.');
});

it('removes the Nginx logs of the site and of every domain it had before', function () {
    $site = Site::factory()->create(['domain' => 'shop.example.com']);
    Task::factory()->create(['server_id' => $site->server_id, 'meta' => ['kind' => 'domain', 'site_id' => $site->id, 'old_domain' => 'shop.test']]);
    Task::factory()->create(['server_id' => $site->server_id, 'meta' => ['kind' => 'domain', 'site_id' => $site->id, 'old_domain' => '*; rm -rf /']]);
    Task::factory()->create(['server_id' => $site->server_id, 'meta' => ['kind' => 'domain', 'site_id' => $site->id + 1, 'old_domain' => 'other.test']]);

    $script = SiteScripts::delete($site, null)->contents;

    expect($script)->toContain('rm -f /var/log/nginx/shop.example.com.access.log* /var/log/nginx/shop.example.com.error.log*')
        ->and($script)->toContain('rm -f /var/log/nginx/shop.test.access.log* /var/log/nginx/shop.test.error.log*')
        ->and($script)->not->toContain('rm -rf /')
        ->and($script)->not->toContain('other.test')
        ->and($script)->toContain('rm -rf "${SITE_HOME:?}"');
});

it('runs a typed command as the site user in the live release, after any deploy', function () {
    $site = Site::factory()->create(['domain' => 'shop.test', 'system_user' => 'shoptest']);
    $command = "php artisan migrate:status && echo 'done' ; echo $(whoami)";

    $this->post(route('sites.commands.run', $site), ['command' => "  {$command}\n"])->assertRedirect();

    $task = Task::sole();
    expect($task->lock_key)->toBe($site->lockKey())
        ->and($task->meta)->toMatchArray(['kind' => 'command', 'command' => $command])
        ->and($task->steps)->toBe([['name' => 'Running the command', 'status' => 'pending']])
        ->and($task->script)->toContain('WORK_DIR="/home/shoptest/shop.test/current"')
        ->and($task->script)->toContain('as_site env CI=true TERM=dumb bash -o pipefail -c '.escapeshellarg($command).' < /dev/null || code=$?')
        ->and($task->script)->toContain("printf '\$ %s\\n' ".escapeshellarg($command));

    $page = $this->get(route('sites.show', $site));
    $page->assertInertia(fn ($inertia) => $inertia
        ->where('commands.0.command', $command)
        ->where('latestCommand.id', $task->id)
        ->where('latestCommand.command', $command));
});

it('runs WordPress commands in its public folder', function () {
    $site = Site::factory()->create(['type' => SiteType::WordPress, 'repository' => null, 'domain' => 'blog.test', 'system_user' => 'blogtest']);

    $this->post(route('sites.commands.run', $site), ['command' => 'wp plugin list']);

    expect(Task::sole()->script)->toContain('WORK_DIR="/home/blogtest/blog.test/public"');
});

it('refuses empty commands, and commands on a site that is not live', function () {
    $site = Site::factory()->create();
    $this->post(route('sites.commands.run', $site), ['command' => '   '])->assertSessionHasErrors('command');

    $site->update(['status' => SiteStatus::Creating]);
    $this->post(route('sites.commands.run', $site), ['command' => 'ls'])->assertStatus(409);

    expect(Task::count())->toBe(0);
});

it('runs a command script that reports the exit status without tripping the error trap', function () {
    $site = Site::factory()->create();
    $script = SiteScripts::command($site, 'echo "it\'s $((1 + 1))"; exit 3')->contents;
    // Run the part after the checks, with the site user swapped for the current one.
    $body = substr($script, strpos($script, 'step "Running the command"'));
    $body = (string) preg_replace('/^WORK_DIR=.*$/m', 'WORK_DIR=/tmp', $body);
    $path = tempnam(sys_get_temp_dir(), 'cmd');
    file_put_contents($path, "set -euo pipefail\nstep() { echo \"::step:: \$1\"; }\nas_site() { \"\$@\"; }\ntrap 'echo \"::error:: trap\"' ERR\nSITE_USER=me\n".$body);

    exec('bash '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(3)
        ->and($output)->toContain("it's 2")
        ->and($output)->toContain('Exited with status 3.')
        ->and(implode("\n", $output))->not->toContain('::error::');
});

it('shows the end of the Laravel log with its latest error', function () {
    $site = Site::factory()->create();
    $log = implode("\n", [
        '::file:: /home/x/shop.test/shared/storage/logs/laravel.log',
        '[2026-11-28 13:00:00] production.ERROR: Older problem {"exception":"[object] (Exception(code: 0): Older"}',
        '#0 /home/x/vendor/a.php(10): b()',
        '[2026-11-28 14:07:31] production.ERROR: Invalid key supplied {"exception":"[object] (LogicException(code: 0): Invalid key supplied at CryptKey.php:77)"}',
        "#0 \e[32m/home/x/vendor/c.php\e[39m(20): d()",
        '[2026-11-28 14:07:31] production.ERROR: Invalid key supplied {"exception":"again"}',
        '[2026-11-28 14:07:31] production.ERROR: Uncaught ErrorException: Cannot modify header information - headers already sent',
        '[2026-11-28 14:08:00] production.INFO: Not an error',
        '',
    ]);
    $this->ssh->respond('storage/logs', $log);

    $this->getJson(route('sites.logs', $site))
        ->assertOk()
        ->assertJson([
            'source' => 'app',
            'path' => '/home/x/shop.test/shared/storage/logs/laravel.log',
            'exists' => true,
            'latest_error' => ['at' => '2026-11-28 14:07:31', 'messages' => [
                'Invalid key supplied',
                'Uncaught ErrorException: Cannot modify header information - headers already sent',
            ]],
        ])
        ->assertJsonPath('contents', fn (string $contents) => str_contains($contents, '#0 /home/x/vendor/c.php(20)') && ! str_contains($contents, '::file::'));
});

it('reads the Nginx error log, and says when a log does not exist yet', function () {
    $site = Site::factory()->create(['domain' => 'shop.test']);
    $this->ssh->respond('/var/log/nginx/', "::missing:: /var/log/nginx/shop.test.error.log\n");

    $this->getJson(route('sites.logs', [$site, 'source' => 'nginx']))
        ->assertOk()
        ->assertJson(['exists' => false, 'path' => '/var/log/nginx/shop.test.error.log', 'contents' => '', 'latest_error' => null]);
    expect(end($this->ssh->commands))->toContain("'/var/log/nginx/shop.test.error.log'");
});

it('offers the logs that fit the kind of site, and nothing else', function () {
    $node = Site::factory()->create(['type' => SiteType::Node, 'php_version' => null, 'node_port' => 3001]);
    $static = Site::factory()->create(['type' => SiteType::Static, 'php_version' => null]);

    expect(array_column(SiteManager::logSources($node), 'key'))->toBe(['app', 'nginx'])
        ->and(array_column(SiteManager::logSources($static), 'key'))->toBe(['nginx']);
    $this->getJson(route('sites.logs', [$static, 'source' => 'app']))->assertNotFound();
    $this->getJson(route('sites.logs', [$node, 'source' => '../../etc/shadow']))->assertNotFound();

    $this->ssh->respond('journalctl', "::file:: journalctl -u site-x\nlistening on 3001\n");
    $this->getJson(route('sites.logs', $node))->assertJson(['exists' => true, 'contents' => 'listening on 3001']);
});

it('reads logs through sudo when the SSH user is not root', function () {
    $site = Site::factory()->create();
    $site->server->update(['ssh_user' => 'deploy']);
    $this->ssh->respond('storage/logs', "::missing:: \n");

    $this->getJson(route('sites.logs', $site))->assertOk()->assertJson(['exists' => false]);
    expect(end($this->ssh->commands))->toContain('sudo -n bash -c');
});

it('reports an unreachable server instead of failing the page', function () {
    $site = Site::factory()->create();
    $this->ssh->connectError = SshException::unreachable('10.0.0.1', 22, 'timed out');

    $this->getJson(route('sites.logs', $site))->assertStatus(502)->assertJsonPath('message', fn (string $m) => str_contains($m, 'Could not reach'));
});

it('lets the environment and settings be fixed after a failed setup, without touching the server yet', function () {
    $site = Site::factory()->create(['status' => SiteStatus::Failed, 'type' => SiteType::Laravel, 'repository' => 'acme/shop']);

    $this->put(route('sites.environment.update', $site), ['contents' => "AI_ALLOW_FAKE=true\n"])->assertRedirect();
    $task = Task::sole();
    // It waits its turn behind (or ahead of) the setup task, and reloads nothing when no release is live.
    expect($task->script)->toContain("AI_ALLOW_FAKE=true\n")
        ->and($task->script)->toContain('if [ ! -e "$SITE_ROOT/current" ]; then')
        ->and($task->lock_key)->toBe($site->server->lockKey());

    $this->put(route('sites.settings', $site), [
        'branch' => 'main', 'auto_deploy' => false, 'deploy_script' => 'composer install --no-dev',
        'aliases' => ['www.'.$site->domain], 'php_version' => '8.5', 'web_directory' => 'public', 'spa_fallback' => false,
    ])->assertSessionHasNoErrors();

    expect($site->fresh()->deploy_script)->toBe('composer install --no-dev')
        ->and($site->fresh()->status)->toBe(SiteStatus::Failed)
        ->and(Task::count())->toBe(1);
});

it('refuses environment and settings changes while a site is still being set up', function () {
    $site = Site::factory()->create(['status' => SiteStatus::Creating]);

    $this->put(route('sites.environment.update', $site), ['contents' => "A=1\n"])->assertStatus(409);
    $this->put(route('sites.settings', $site), ['aliases' => []])->assertStatus(409);
    expect(Task::count())->toBe(0);
});

it('writes environment files that cannot break out of their heredoc', function () {
    $site = Site::factory()->create();
    $script = SiteScripts::environment($site, "A=1\nPANEL_ENV_X\n\$(id)\nEOF")->contents;

    preg_match("/<<'(PANEL_ENV_[A-Z0-9]+)'/", $script, $match);
    expect($match[1])->not->toBe('PANEL_ENV_X')
        ->and(substr_count($script, "\n{$match[1]}\n"))->toBe(1);
});

it('adds and removes background processes', function () {
    $site = Site::factory()->create();

    $this->post(route('sites.daemons.store', $site), ['command' => 'php artisan queue:work --sleep=3', 'processes' => 2])->assertRedirect();

    $daemon = $site->daemons()->sole();
    $script = Task::sole()->script;
    expect($script)->toContain("[program:{$site->system_user}-daemon-{$daemon->id}]")
        ->and($script)->toContain("command=/bin/bash -c 'exec php artisan queue:work --sleep=3'")
        ->and($script)->toContain('numprocs=2')
        ->and($script)->toContain("user={$site->system_user}");

    $this->delete(route('sites.daemons.destroy', [$site, $daemon]))->assertRedirect();
    expect($site->daemons()->count())->toBe(0)
        ->and(Task::latest('id')->first()->script)->not->toContain('[program:');
});

it('rejects multi-line daemon commands', function () {
    $site = Site::factory()->create();

    $this->post(route('sites.daemons.store', $site), ['command' => "php artisan queue:work\n[program:evil]", 'processes' => 1])
        ->assertSessionHasErrors('command');
});

it('toggles the Laravel scheduler', function () {
    $site = Site::factory()->create();

    $this->put(route('sites.scheduler', $site), ['enabled' => true]);

    expect($site->fresh()->scheduler)->toBeTrue()
        ->and(Task::sole()->script)->toContain('php artisan schedule:run');
});

it('saves settings and updates Nginx when aliases change', function () {
    $site = Site::factory()->create();

    $this->put(route('sites.settings', $site), [
        'branch' => 'release', 'auto_deploy' => false, 'deploy_script' => 'composer install',
        'aliases' => ['www.'.$site->domain], 'php_version' => '8.5', 'web_directory' => 'public', 'spa_fallback' => false,
    ])->assertSessionHasNoErrors();

    $site->refresh();
    expect($site->branch)->toBe('release')
        ->and($site->auto_deploy)->toBeFalse()
        ->and(Task::sole()->name)->toBe('Update Nginx for '.$site->domain)
        ->and(Task::sole()->script)->toContain("server_name {$site->domain} www.{$site->domain};");
});

it('reissues the certificate when the aliases of a site with HTTPS change', function () {
    $site = Site::factory()->create(['ssl_status' => 'issued']);

    $this->put(route('sites.settings', $site), [
        'branch' => $site->branch, 'aliases' => ['www.'.$site->domain], 'php_version' => $site->php_version,
        'web_directory' => 'public', 'spa_fallback' => false,
    ])->assertSessionHasNoErrors();

    $task = Task::sole();
    expect($task->name)->toBe('Update domains and SSL for '.$site->domain)
        ->and($task->script)->toContain("server_name {$site->domain} www.{$site->domain};")
        ->and($task->script)->toContain("-d {$site->domain} \\\n    -d www.{$site->domain} \\")
        ->and($task->script)->toContain("--cert-name {$site->domain}")
        // Nginx is rewritten before certbot runs, and a failed certificate does not fail the task.
        ->and(strpos($task->script, 'step "Updating Nginx"'))->toBeLessThan(strpos($task->script, 'certbot certonly'))
        ->and(substr($task->script, strpos($task->script, 'SSL could not be issued')))->not->toContain('exit 1')
        ->and($site->fresh()->ssl_status)->toBe('issued');
});

it('only rewrites Nginx when aliases change on a site without HTTPS', function () {
    $site = Site::factory()->create(['ssl_status' => 'none']);

    $this->put(route('sites.settings', $site), [
        'branch' => $site->branch, 'aliases' => ['www.'.$site->domain], 'php_version' => $site->php_version,
        'web_directory' => 'public', 'spa_fallback' => false,
    ])->assertSessionHasNoErrors();

    expect(Task::sole()->name)->toBe('Update Nginx for '.$site->domain)
        ->and(Task::sole()->script)->not->toContain('certbot certonly');
});

it('redirects aliases to the main domain when asked', function () {
    $site = Site::factory()->create(['ssl_status' => 'issued', 'aliases' => ['www.shop.example.com']]);
    $site->update(['domain' => 'shop.example.com']);

    $this->put(route('sites.settings', $site), [
        'branch' => $site->branch, 'aliases' => ['www.shop.example.com'], 'php_version' => $site->php_version,
        'web_directory' => 'public', 'spa_fallback' => false, 'redirect_aliases' => true,
    ])->assertSessionHasNoErrors();

    $script = Task::sole()->script;
    expect($site->fresh()->redirect_aliases)->toBeTrue()
        ->and(Task::sole()->name)->toBe('Update Nginx for shop.example.com')
        // HTTP answers for every name, so certificates still renew, and sends all of them to the main domain.
        ->and($script)->toContain("server_name shop.example.com www.shop.example.com;\n\n    location ^~ /.well-known/acme-challenge/")
        ->and($script)->toContain('return 301 https://shop.example.com$request_uri;')
        ->and($script)->not->toContain('return 301 https://$host$request_uri;')
        // Over HTTPS the alias has its own block that only redirects; the site answers on its domain alone.
        ->and($script)->toContain('server_name www.shop.example.com;')
        ->and($script)->toContain('server_name shop.example.com;')
        ->and(substr_count($script, 'ssl_certificate /etc/letsencrypt/live/shop.example.com/fullchain.pem;'))->toBe(2);
});

it('redirects aliases over plain HTTP until the site has a certificate', function () {
    $site = Site::factory()->create(['domain' => 'shop.example.com', 'aliases' => ['www.shop.example.com'], 'redirect_aliases' => true]);

    expect(SiteScripts::nginx($site)->contents)
        ->toContain('server_name www.shop.example.com;')
        ->toContain('return 301 http://shop.example.com$request_uri;');
});

it('serves aliases like the main domain by default', function () {
    $site = Site::factory()->create(['domain' => 'shop.example.com', 'aliases' => ['www.shop.example.com']]);

    expect(SiteScripts::nginx($site)->contents)
        ->toContain('server_name shop.example.com www.shop.example.com;')
        ->toContain('return 301 https://$host$request_uri;')
        ->not->toContain('server_name www.shop.example.com;');
});

it('deletes a site only when its domain is typed, keeping its database unless asked', function () {
    $site = Site::factory()->create();
    $database = Database::factory()->create(['server_id' => $site->server_id, 'site_id' => $site->id]);

    $this->delete(route('sites.destroy', $site), ['confirm_domain' => 'nope'])->assertSessionHasErrors('confirm_domain');
    $this->delete(route('sites.destroy', $site), ['confirm_domain' => $site->domain])->assertRedirect(route('sites.index'));

    $task = Task::sole();
    expect($site->fresh()->status)->toBe(SiteStatus::Deleting)
        ->and($task->script)->toContain('userdel --remove "$SITE_USER"')
        ->and($task->script)->not->toContain('DROP DATABASE');

    $task->forceFill(['status' => 'succeeded'])->save();
    (new SiteDeleted)->handle($task);

    expect(Site::count())->toBe(0)
        ->and($database->fresh()->site_id)->toBeNull();
});

it('creates, re-keys and deletes standalone databases', function () {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'software' => ['mysql' => '8.0', 'postgresql' => '16']]);

    $this->post(route('databases.store'), ['server_id' => $server->id, 'engine' => 'postgresql', 'name' => 'analytics'])->assertRedirect();
    $database = Database::sole();
    expect($database->engine)->toBe(DatabaseEngine::PostgreSql)
        ->and(Task::sole()->script)->toContain('CREATE ROLE "analytics" LOGIN PASSWORD');

    $database->update(['status' => Database::STATUS_ACTIVE]);
    $old = $database->password;
    $this->post(route('databases.password', $database))->assertRedirect();
    $reset = Task::latest('id')->first();
    expect($database->fresh()->password)->toBe($old);

    $reset->forceFill(['status' => 'succeeded'])->save();
    (new DatabaseTaskFinished)->handle($reset);
    expect($database->fresh()->password)->not->toBe($old);

    $this->delete(route('databases.destroy', $database), ['confirm_name' => 'analytics'])->assertRedirect();
    expect(Task::latest('id')->first()->script)->toContain('dropdb --if-exists --force analytics');
});

it('validates database names', function (string $name) {
    $server = Server::factory()->create(['status' => ServerStatus::Active, 'software' => ['mysql' => '8.0']]);

    $this->post(route('databases.store'), ['server_id' => $server->id, 'engine' => 'mysql', 'name' => $name])->assertSessionHasErrors('name');
})->with(['Upper', '1starts_with_digit', 'has-dash', "x'; DROP DATABASE y; --", str_repeat('a', 33)]);

it('refuses to delete a database a site uses', function () {
    $site = Site::factory()->create();
    $database = Database::factory()->create(['server_id' => $site->server_id, 'site_id' => $site->id]);

    $this->delete(route('databases.destroy', $database), ['confirm_name' => $database->name])->assertStatus(409);
});

it('renders every site script as valid bash', function () {
    $dir = sys_get_temp_dir().'/panel-scripts-'.uniqid();
    mkdir($dir);

    foreach (SiteType::cases() as $type) {
        $site = Site::factory()->create([
            'type' => $type, 'node_port' => 3005, 'php_version' => $type->usesPhp() ? '8.5' : null,
            'repository' => 'acme/x', 'wordpress_target' => $type === SiteType::WordPress ? 'theme:x' : null,
        ]);
        $deployment = Deployment::factory()->create(['site_id' => $site->id]);
        $database = Database::factory()->create(['server_id' => $site->server_id]);

        $scripts = [
            SiteScripts::create($site, $type->usesReleases() ? $deployment : null, $database, 'tok', true, ['title' => "It's", 'user' => 'u', 'email' => 'e@x.y', 'password' => 'p']),
            SiteScripts::deploy($site, $deployment, null),
            SiteScripts::rollback($site, 'r1'),
            SiteScripts::ssl($site),
            SiteScripts::delete($site, $database),
            SiteScripts::daemons($site),
            SiteScripts::scheduler($site, true),
            Script::render('scripts.databases.password', [...SiteScripts::database($database), 'password' => 'n', 'site' => ['user' => 'u', 'domain' => 'd.test', 'type' => $type->value]]),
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

it('flags only failures that no later run fixed', function () {
    $server = Server::factory()->create();
    Task::factory()->create(['server_id' => $server->id, 'name' => 'Deploy a.test', 'status' => 'failed']);
    Task::factory()->create(['server_id' => $server->id, 'name' => 'Deploy a.test', 'status' => 'succeeded']);
    Task::factory()->create(['server_id' => $server->id, 'name' => 'Deploy b.test', 'status' => 'failed']);

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->has('failedTasks', 1)
        ->where('failedTasks.0.name', 'Deploy b.test'));
});

it('treats only a working home page as a healthy release', function (string $type, string $status, bool $healthy) {
    $vars = Script::render('scripts.sites.partials.vars', ['user' => 'u', 'domain' => 'd.test', 'type' => $type])->contents;
    // Stand in for curl: the site answers with a fixed status.
    $script = $vars."\nsite_status() { echo {$status}; }\nsleep() { :; }\nwait_for_site 2\n";

    $path = tempnam(sys_get_temp_dir(), 'health');
    file_put_contents($path, $script);
    exec('bash '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code === 0)->toBe($healthy, implode("\n", $output));
})->with([
    'Laravel 200' => ['laravel', '200', true],
    'redirect to HTTPS' => ['laravel', '301', true],
    'behind basic auth' => ['php', '401', true],
    'WordPress 404 (wrong web root)' => ['wordpress', '404', false],
    'PHP 403 (no index file)' => ['php', '403', false],
    'server error' => ['laravel', '500', false],
    'nothing answered' => ['static', '000', false],
    'Node API with nothing at /' => ['node', '404', true],
    'Node 502 (app not running)' => ['node', '502', false],
]);

it('uses the HTTP/2 syntax the server\'s Nginx version expects', function (string $nginx, string $expected) {
    $site = Site::factory()->create();
    $site->server->update(['software' => [...$site->server->software, 'nginx' => $nginx]]);

    expect(SiteScripts::nginx($site->fresh())->contents)->toContain($expected);
})->with([
    'Ubuntu 22.04 (1.18)' => ['1.18.0', 'listen 443 ssl http2;'],
    'Ubuntu 24.04 (1.24)' => ['1.24.0', 'listen 443 ssl http2;'],
    'Ubuntu 26.04 (1.28)' => ['1.28.3', 'http2 on;'],
]);

it('gives PHP and Node sites header buffers large enough for Laravel pages', function (SiteType $type, string $expected) {
    $site = Site::factory()->create(['type' => $type]);

    expect(SiteScripts::nginx($site)->contents)->toContain($expected);
})->with([
    'PHP' => [SiteType::Laravel, 'fastcgi_buffer_size 32k;'],
    'Node' => [SiteType::Node, 'proxy_buffer_size 32k;'],
]);

it('compresses text files on every kind of site, once per server block that serves it', function (SiteType $type) {
    $site = Site::factory()->create(['type' => $type]);

    $script = SiteScripts::nginx($site)->contents;
    preg_match('/gzip_types ([^;]+);/', $script, $types);

    // One HTTPS and one plain HTTP version of the config.
    expect(substr_count($script, 'gzip on;'))->toBe(2)
        ->and(substr_count($script, 'gzip_vary on;'))->toBe(2)
        ->and(explode(' ', $types[1]))
        ->toContain('text/css', 'application/javascript', 'text/javascript', 'application/json', 'image/svg+xml')
        // Always compressed; listing it makes Nginx warn about a duplicate.
        ->not->toContain('text/html');
})->with([
    'Laravel' => [SiteType::Laravel],
    'static' => [SiteType::Static],
    'Node' => [SiteType::Node],
    'WordPress' => [SiteType::WordPress],
]);

it('turns compression on and off from the site list and updates Nginx to match', function () {
    $site = Site::factory()->create(['compression' => false]);
    expect(SiteScripts::nginx($site)->contents)->not->toContain('gzip');

    $this->put(route('sites.compression', $site), ['enabled' => true])->assertRedirect();

    $task = Task::sole();
    expect($site->fresh()->compression)->toBeTrue()
        ->and($task->name)->toBe('Update Nginx for '.$site->domain)
        ->and($task->script)->toContain('gzip_types');
    $this->get(route('sites.index'))->assertInertia(fn (Assert $page) => $page->where('sites.0.compression', true));

    // Not while that update is still waiting or running.
    $this->put(route('sites.compression', $site), ['enabled' => false])->assertConflict();
    expect($site->fresh()->compression)->toBeTrue();

    $task->update(['status' => TaskStatus::Succeeded, 'finished_at' => now()]);
    $this->put(route('sites.compression', $site), ['enabled' => false])->assertRedirect();

    expect($site->fresh()->compression)->toBeFalse()
        ->and(Task::latest('id')->first()->script)->not->toContain('gzip');
});

it('starts new sites with compression', function () {
    expect(Site::factory()->create()->fresh()->compression)->toBeTrue();
});

it('keeps built files in browsers, with a variable of its own per site', function (SiteType $type) {
    $site = Site::factory()->create(['type' => $type]);
    $script = SiteScripts::nginx($site)->contents;

    // One HTTPS and one plain HTTP version of the config.
    expect(substr_count($script, 'map "$upstream_http_cache_control|$status $sent_http_content_type $uri" $panel_cache_'.$site->id.' {'))->toBe(2)
        ->and(substr_count($script, 'expires $panel_cache_'.$site->id.';'))->toBe(2);
})->with([
    'Laravel' => [SiteType::Laravel],
    'static' => [SiteType::Static],
    'Node' => [SiteType::Node],
    'WordPress' => [SiteType::WordPress],
]);

it('keeps only files whose name changes with their content for a year, and never a page or an error', function (string $response, string $expected) {
    preg_match('/map "\$upstream[^{]+\{(.+?)\n\}/s', SiteScripts::nginx(Site::factory()->create())->contents, $map);
    preg_match_all('/^\s*"~(.+)" (\w+);$/m', $map[1], $rules, PREG_SET_ORDER);

    // As Nginx reads the map: the first rule that matches wins.
    $kept = collect($rules)->first(fn (array $rule) => preg_match('#'.$rule[1].'#', $response) === 1)[2] ?? 'off';

    expect($rules)->not->toBeEmpty()->and($kept)->toBe($expected);
})->with([
    'Vite in Laravel' => ['|200 application/javascript; charset=utf-8 /build/assets/app-DzFA3h2x.js', '1y'],
    'not modified' => ['|304  /build/assets/app-DzFA3h2x.js', '1y'],
    'Next.js' => ['|200 application/javascript /_next/static/chunks/main.js', '1y'],
    'Vite on its own' => ['|200 text/css /assets/index-BQglRoO5.css', '1y'],
    'app with its own Cache-Control' => ['public, max-age=31536000, immutable|200 application/javascript /_next/static/chunks/main.js', 'off'],
    'missing build file' => ['|404 text/html /build/assets/app-DzFA3h2x.js', 'off'],
    'page in place of a missing file' => ['|200 text/html; charset=UTF-8 /assets/index-BQglRoO5.js', 'off'],
    'redirect to a sign-in page' => ['|302  /build/assets/app-DzFA3h2x.js', 'off'],
    'build manifest' => ['|200 application/json /build/manifest.json', 'off'],
    'page' => ['|200 text/html /', 'off'],
    'plain name in assets' => ['|200 text/css /assets/site.css', 'off'],
    'word that looks like a hash' => ['|200 text/css /assets/theme-homepage.css', 'off'],
    'photo named by date' => ['|200 image/jpeg /assets/photo-20261224.jpg', 'off'],
    'WordPress image' => ['|200 image/webp /wp-content/uploads/2026/12/team.webp', '7d'],
    'WordPress theme' => ['|200 text/css /wp-content/themes/shop/style.css', '1d'],
    'WordPress admin' => ['|200 text/html /wp-admin/index.php', 'off'],
]);

it('turns the browser cache on and off from the site list and updates Nginx to match', function () {
    $site = Site::factory()->create(['browser_cache' => false]);
    expect(SiteScripts::nginx($site)->contents)->not->toContain('panel_cache')->not->toContain('expires ');

    $this->put(route('sites.browser-cache', $site), ['enabled' => true])->assertRedirect();

    $task = Task::sole();
    expect($site->fresh()->browser_cache)->toBeTrue()
        ->and($site->fresh()->compression)->toBeTrue()
        ->and($task->name)->toBe('Update Nginx for '.$site->domain)
        ->and($task->script)->toContain('expires $panel_cache_'.$site->id.';');
    $this->get(route('sites.index'))->assertInertia(fn (Assert $page) => $page->where('sites.0.browser_cache', true));

    // Not while that update is still waiting or running.
    $this->put(route('sites.browser-cache', $site), ['enabled' => false])->assertConflict();

    $task->update(['status' => TaskStatus::Succeeded, 'finished_at' => now()]);
    $this->put(route('sites.browser-cache', $site), ['enabled' => false])->assertRedirect();

    expect($site->fresh()->browser_cache)->toBeFalse()
        ->and(Task::latest('id')->first()->script)->not->toContain('panel_cache');
});

it('starts new sites with the browser cache', function () {
    expect(Site::factory()->create()->fresh()->browser_cache)->toBeTrue();
});

it('updates Nginx from the site list, once at a time, and shows how it went', function () {
    $site = Site::factory()->create();

    $this->get(route('sites.index'))->assertInertia(fn (Assert $page) => $page->where('sites.0.nginx_task', null));

    $this->post(route('sites.nginx', $site))->assertRedirect();
    $this->post(route('sites.nginx', $site))->assertRedirect();

    $task = Task::sole();
    expect($task->name)->toBe('Update Nginx for '.$site->domain)
        ->and($task->script)->toContain('gzip_types');
    $this->get(route('sites.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sites.0.nginx_task.id', $task->id)
        ->where('sites.0.nginx_task.status', 'pending'));

    $task->update(['status' => TaskStatus::Failed, 'finished_at' => now()]);
    $this->post(route('sites.nginx', $site))->assertRedirect();

    expect(Task::count())->toBe(2);
    $this->get(route('sites.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sites.0.nginx_task.id', Task::max('id')));
});

it('does not update Nginx while the site or its server is not ready', function () {
    $creating = Site::factory()->create(['status' => SiteStatus::Creating]);
    $site = Site::factory()->create();
    $site->server->update(['status' => ServerStatus::Failed]);

    $this->post(route('sites.nginx', $creating))->assertConflict();
    $this->post(route('sites.nginx', $site))->assertConflict();
    $this->put(route('sites.compression', $site), ['enabled' => false])->assertConflict();
    $this->put(route('sites.browser-cache', $site), ['enabled' => true])->assertConflict();

    expect(Task::count())->toBe(0);
});

it('queues an Nginx rewrite for live sites from the console', function () {
    $site = Site::factory()->create();
    $other = Site::factory()->create();

    $this->artisan('panel:update-nginx', ['domains' => [$site->domain]])->assertSuccessful();

    expect(Task::query()->where('name', 'Update Nginx for '.$site->domain)->exists())->toBeTrue()
        ->and(Task::query()->where('name', 'Update Nginx for '.$other->domain)->exists())->toBeFalse();
});
