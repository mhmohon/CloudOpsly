<?php

use App\Enums\DatabaseEngine;
use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Jobs\RunTask;
use App\Models\Database;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SshKey;
use App\Models\Task;
use App\Models\User;
use App\Sites\Dns;
use App\Sites\SiteScripts;
use App\Sites\SiteSetupFinished;
use App\Ssh\KeyPair;
use App\Ssh\PublicKey;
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
    $this->server = Server::factory()->create([
        'status' => ServerStatus::Active,
        'software' => ['nginx' => '1.24.0', 'php' => ['8.4' => '8.4.28', '8.5' => '8.5.13'], 'node' => '26.13.1', 'mysql' => '8.0.46'],
    ]);
    $this->actingAs(User::factory()->create());
});

function siteForm(array $overrides = []): array
{
    return [
        'server_id' => test()->server->id,
        'type' => 'laravel',
        'domain' => 'Shop.Example.com',
        'aliases' => 'www.shop.example.com',
        'repository' => 'acme/shop',
        'branch' => 'main',
        'php_version' => '8.5',
        'web_directory' => 'public',
        'deploy_script' => SiteType::Laravel->defaultDeployScript(),
        'database' => 'mysql',
        'auto_deploy' => true,
        ...$overrides,
    ];
}

it('creates a site, its database and first deployment with one request', function () {
    $this->post(route('sites.store'), siteForm())->assertRedirect();

    $site = Site::sole();
    expect($site->domain)->toBe('shop.example.com')
        ->and($site->aliases)->toBe(['www.shop.example.com'])
        ->and($site->system_user)->toBe('shopexamplecom')
        ->and($site->status)->toBe(SiteStatus::Creating)
        ->and($site->auto_deploy)->toBeFalse(); // no GitHub App installation, so no pushes arrive

    $database = Database::sole();
    expect($database->site_id)->toBe($site->id)
        ->and($database->engine)->toBe(DatabaseEngine::MySql)
        ->and($database->name)->toBe('shop_example_com')
        ->and(strlen($database->password))->toBe(32);

    $deployment = Deployment::sole();
    $task = Task::find($site->setup_task_id);
    expect($deployment->trigger)->toBe(Deployment::TRIGGER_CREATE)
        ->and($deployment->task_id)->toBe($task->id)
        ->and($task->lock_key)->toBe("server:{$this->server->id}")
        ->and($task->steps)->not->toBeEmpty()
        ->and($task->script)
        ->toContain('useradd --create-home --shell /bin/bash "$SITE_USER"')
        ->toContain('CREATE DATABASE IF NOT EXISTS `shop_example_com`')
        ->toContain('REPOSITORY_URL=https://github.com/acme/shop.git')
        ->toContain("clone_branch \"\$REPOSITORY_URL\" 'main' \"\$RELEASE_DIR\"")
        ->toContain("set_env \"\$SITE_ROOT/shared/.env\" DB_DATABASE 'shop_example_com'")
        ->toContain('server_name shop.example.com www.shop.example.com;')
        ->toContain('root /home/shopexamplecom/shop.example.com/current/public;')
        ->not->toContain('Issuing an SSL certificate');
    Queue::assertPushed(RunTask::class);
});

it('issues SSL during setup when DNS already points at the server', function () {
    $ip = $this->server->ip_address;
    $this->app->instance(Dns::class, new class($ip) extends Dns
    {
        public function __construct(private string $ip) {}

        public function addresses(string $domain): array
        {
            return [$this->ip];
        }
    });

    $this->post(route('sites.store'), siteForm());

    expect(Task::sole()->script)->toContain('step "Issuing an SSL certificate"');
});

it('marks the site live and records the release when setup succeeds', function () {
    $this->post(route('sites.store'), siteForm());
    $site = Site::sole();
    $task = Task::find($site->setup_task_id);

    $task->forceFill([
        'status' => 'succeeded',
        'output' => "::fact:: commit=abc123\n::fact:: commit_message=Initial\n::fact:: release=20261128-1\n",
        'steps' => [['name' => 'Creating the database', 'status' => 'done']],
    ])->save();
    (new SiteSetupFinished)->handle($task);

    $site->refresh();
    expect($site->status)->toBe(SiteStatus::Active)
        ->and($site->current_release)->toBe('20261128-1')
        ->and($site->database->status)->toBe(Database::STATUS_ACTIVE)
        ->and(Deployment::sole()->commit_sha)->toBe('abc123');
});

it('lets a failed setup be retried', function () {
    $this->post(route('sites.store'), siteForm());
    $site = Site::sole();
    $task = Task::find($site->setup_task_id);
    $task->forceFill(['status' => 'failed', 'steps' => []])->save();
    (new SiteSetupFinished)->handle($task);
    expect($site->fresh()->status)->toBe(SiteStatus::Failed);

    $this->post(route('sites.setup', $site))->assertRedirect();

    expect($site->fresh()->setup_task_id)->not->toBe($task->id)
        ->and($site->fresh()->status)->toBe(SiteStatus::Creating);
});

/**
 * Fail the site's setup at one step, as the task runner would record it.
 */
function failSetupAt(Site $site, string $failedStep): Task
{
    $task = Task::find($site->setup_task_id);
    $reached = false;

    $task->forceFill([
        'status' => 'failed',
        'output' => "::fact:: commit=abc123\n::fact:: commit_message=Initial\n",
        'steps' => array_map(function (array $step) use ($failedStep, &$reached) {
            $failed = $step['name'] === $failedStep;
            $status = match (true) {
                $failed => 'failed',
                $reached => 'pending',
                default => 'done',
            };
            $reached = $reached || $failed;

            return ['name' => $step['name'], 'status' => $status];
        }, $task->steps),
    ])->save();
    (new SiteSetupFinished)->handle($task);

    return $task;
}

it('continues a retried setup from the step that failed, in the release already fetched', function () {
    $this->post(route('sites.store'), siteForm());
    $site = Site::sole();
    $failed = failSetupAt($site, 'Running the deploy script');
    $release = Deployment::sole()->release;

    $this->post(route('sites.setup', $site))->assertRedirect();

    $retry = Task::find($site->fresh()->setup_task_id);
    $deployment = Deployment::latest('id')->first();
    expect($retry->id)->not->toBe($failed->id)
        ->and($retry->script)->toContain("PANEL_RESUME_FROM='Running the deploy script'")
        ->and($retry->script)->toContain("RELEASE='{$release}'")
        ->and($retry->script)->not->toContain('rm -rf "${SITE_ROOT:?}/releases/"')
        ->and(array_column($retry->steps, 'status', 'name'))->toMatchArray([
            'Creating the site user' => 'skipped',
            'Configuring Nginx' => 'skipped',
            'Fetching the code' => 'skipped',
            'Linking shared files' => 'skipped',
            'Running the deploy script' => 'pending',
            'Going live' => 'pending',
        ])
        ->and($deployment->id)->not->toBe(Deployment::oldest('id')->first()->id)
        ->and($deployment->release)->toBe($release)
        ->and($deployment->commit_sha)->toBe('abc123')
        ->and($deployment->task_id)->toBe($retry->id);
});

it('builds the release again when a retried setup failed its health check', function () {
    $this->post(route('sites.store'), siteForm());
    $site = Site::sole();
    failSetupAt($site, 'Checking the site');

    $this->post(route('sites.setup', $site));

    expect(Task::find($site->fresh()->setup_task_id)->script)->toContain("PANEL_RESUME_FROM='Running the deploy script'");
});

it('runs a retried setup from the top when the settings its first steps use have changed', function () {
    $this->post(route('sites.store'), siteForm());
    $site = Site::sole();
    failSetupAt($site, 'Running the deploy script');
    $release = Deployment::sole()->release;

    $site->update(['php_version' => '8.4']);
    $this->travel(2)->seconds();
    $this->post(route('sites.setup', $site));

    $retry = Task::find($site->fresh()->setup_task_id);
    expect($retry->script)->toContain("PANEL_RESUME_FROM=\n")
        ->and($retry->script)->toContain('rm -rf "${SITE_ROOT:?}/releases/"\''.$release."'\n")
        ->and($retry->script)->not->toContain("RELEASE='{$release}'")
        ->and(array_column($retry->steps, 'status'))->each->toBe('pending');
});

it('keeps continuing a retried setup when only the deploy script was edited', function () {
    $this->post(route('sites.store'), siteForm());
    $site = Site::sole();
    failSetupAt($site, 'Running the deploy script');

    $site->update(['deploy_script' => 'composer install --no-dev']);
    $this->post(route('sites.setup', $site));

    expect(Task::find($site->fresh()->setup_task_id)->script)
        ->toContain("PANEL_RESUME_FROM='Running the deploy script'")
        ->toContain("composer install --no-dev\nPANEL_DEPLOY_SCRIPT");
});

it('continues a retried setup for every kind of site', function (array $form, string $failedStep, array $expected) {
    $this->post(route('sites.store'), siteForm($form))->assertSessionHasNoErrors();
    $site = Site::sole();
    failSetupAt($site, $failedStep);

    $this->post(route('sites.setup', $site));

    $retry = Task::find($site->fresh()->setup_task_id);
    expect($retry->script)->toContain("PANEL_RESUME_FROM='{$failedStep}'")
        ->and(array_column($retry->steps, 'status', 'name'))->toMatchArray($expected);
})->with([
    'WordPress' => [
        ['type' => 'wordpress', 'domain' => 'blog.example.com', 'repository' => null, 'branch' => null, 'php_version' => '8.4', 'database' => null, 'aliases' => '', 'wordpress' => ['title' => 'My blog', 'user' => 'editor1', 'email' => 'me@example.com']],
        'Installing WordPress',
        ['Creating the database' => 'skipped', 'Configuring Nginx' => 'skipped', 'Installing WordPress' => 'pending', 'Checking the site' => 'pending'],
    ],
    'Node.js' => [
        ['type' => 'node', 'domain' => 'api.example.com', 'php_version' => null, 'database' => null, 'aliases' => ''],
        'Going live',
        ['Creating the app service' => 'skipped', 'Running the deploy script' => 'skipped', 'Going live' => 'pending'],
    ],
]);

it('creates WordPress with a MySQL database and a generated admin password', function () {
    $this->post(route('sites.store'), siteForm([
        'type' => 'wordpress', 'domain' => 'blog.example.com', 'repository' => null, 'branch' => null,
        'php_version' => '8.4', 'database' => null, 'aliases' => '',
        'wordpress' => ['title' => 'My blog', 'user' => 'editor1', 'email' => 'me@example.com'],
    ]))->assertSessionHasNoErrors();

    $site = Site::sole();
    $script = Task::sole()->script;

    expect($site->type)->toBe(SiteType::WordPress)
        ->and(strlen($site->wordpress_admin_password))->toBe(24)
        ->and(Database::sole()->engine)->toBe(DatabaseEngine::MySql)
        ->and($script)->toContain('step "Installing WordPress"')
        ->and($script)->toContain('--prompt=admin_password')
        ->and($script)->not->toMatch('/^\s*clone_branch /m');
});

it('gives a Node.js site its own port and service', function () {
    $this->post(route('sites.store'), siteForm(['type' => 'node', 'domain' => 'api.example.com', 'php_version' => null, 'database' => null, 'aliases' => '']));
    $this->post(route('sites.store'), siteForm(['type' => 'node', 'domain' => 'app.example.com', 'php_version' => null, 'database' => null, 'aliases' => '']));

    [$first, $second] = Site::orderBy('id')->get();
    expect($first->node_port)->toBe(3001)
        ->and($second->node_port)->toBe(3002)
        ->and(Task::find($first->setup_task_id)->script)
        ->toContain('proxy_pass http://127.0.0.1:3001;')
        ->toContain('ExecStart=$SITE_BIN/npm start')
        ->toContain("bin=\"$(node_dir '26')\"")
        ->and($first->node_version)->toBe('26');
});

it('validates the form', function (array $overrides, string $field) {
    $this->post(route('sites.store'), siteForm($overrides))->assertSessionHasErrors($field);

    expect(Site::count())->toBe(0);
})->with([
    'domain with a scheme' => [['domain' => 'https://shop.example.com'], 'domain'],
    'domain with a path' => [['domain' => 'shop.example.com/x'], 'domain'],
    'shell in the domain' => [['domain' => 'a.com;rm -rf'], 'domain'],
    'bad repository' => [['repository' => 'not a repo'], 'repository'],
    'branch starting with a dash' => [['branch' => '--upload-pack=evil'], 'branch'],
    'PHP not on the server' => [['php_version' => '8.2'], 'php_version'],
    'engine not on the server' => [['database' => 'postgresql'], 'database'],
    'web folder escaping the repo' => [['web_directory' => '../etc'], 'web_directory'],
    'unknown type' => [['type' => 'rails'], 'type'],
]);

it('refuses a domain another site already uses', function () {
    Site::factory()->create(['domain' => 'shop.example.com', 'server_id' => $this->server->id]);

    $this->post(route('sites.store'), siteForm())->assertSessionHasErrors('domain');
});

it('refuses servers that are not ready', function () {
    $this->server->update(['status' => ServerStatus::Provisioning]);

    $this->post(route('sites.store'), siteForm())->assertSessionHasErrors('server_id');
});

it('never gives WordPress or Node.js a web folder from the form', function (string $type) {
    $this->post(route('sites.store'), siteForm([
        'type' => $type, 'domain' => "{$type}.example.com", 'web_directory' => 'public', 'database' => null, 'aliases' => '',
        'php_version' => $type === 'wordpress' ? '8.4' : null, 'repository' => $type === 'wordpress' ? null : 'acme/app',
        'wordpress' => ['title' => 'Blog', 'user' => 'editor1', 'email' => 'me@example.com'],
    ]))->assertSessionHasNoErrors();

    expect(Site::sole()->web_directory)->toBe('');
})->with(['wordpress', 'node']);

it('never turns on push deploys for a repository read without the GitHub App', function () {
    $this->post(route('sites.store'), siteForm(['auto_deploy' => true]))->assertRedirect();

    expect(Site::sole()->auto_deploy)->toBeFalse();
});

it('registers SSL without an email when the account email is on a made-up domain', function (string $email, bool $used) {
    User::query()->delete();
    User::factory()->create(['email' => $email]);

    expect(SiteScripts::sslEmail())->toBe($used ? $email : null);
})->with([
    'reserved .test' => ['dev@example.test', false],
    'example.com' => ['me@example.com', false],
    'localhost' => ['root@localhost', false],
    'real address' => ['ops@acme.io', true],
]);

it('gives the new site user the SSH keys from Settings', function () {
    $line = KeyPair::generate('me@laptop')->publicKey;
    SshKey::create(['name' => 'MacBook', 'public_key' => $line, 'fingerprint' => PublicKey::parse($line)->fingerprint()]);

    $this->post(route('sites.store'), siteForm())->assertSessionHasNoErrors();

    expect(Task::sole()->script)->toContain('write_panel_keys "$SITE_USER"')->toContain($line);
});

it('leaves authorized_keys alone during setup when there are no SSH keys', function () {
    $this->post(route('sites.store'), siteForm())->assertSessionHasNoErrors();

    expect(Task::sole()->script)->not->toContain('write_panel_keys "$SITE_USER"');
});
