<?php

use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\GitHub\AppSetup;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Sites\RepositoryInspector;
use App\Ssh\SshConnector;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    Queue::fake();
    $this->app->instance(SshConnector::class, new FakeSshConnector);
});

function githubApp(): GithubApp
{
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);

    return GithubApp::create([
        'app_id' => 123, 'slug' => 'cloud-panel', 'name' => 'Cloud Panel', 'client_id' => 'Iv23abc',
        'client_secret' => 'secret', 'private_key' => $pem, 'webhook_secret' => 'whsec',
        'owner_login' => 'acme', 'html_url' => 'https://github.com/apps/cloud-panel',
    ]);
}

function signedPush(array $payload, string $secret = 'whsec'): array
{
    $body = json_encode($payload);

    return [$body, [
        'X-GitHub-Event' => 'push',
        'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        'Content-Type' => 'application/json',
    ]];
}

it('deploys matching sites when GitHub reports a push', function () {
    githubApp();
    $site = Site::factory()->create(['repository' => 'Acme/Shop', 'branch' => 'main']);
    Site::factory()->create(['repository' => 'acme/shop', 'branch' => 'develop']);
    Site::factory()->create(['repository' => 'acme/shop', 'branch' => 'main', 'auto_deploy' => false]);

    [$body, $headers] = signedPush([
        'ref' => 'refs/heads/main',
        'after' => 'abc123',
        'repository' => ['full_name' => 'acme/shop'],
        'head_commit' => ['message' => "Fix checkout\n\nLonger text", 'author' => ['name' => 'Dev']],
    ]);

    $this->call('POST', '/webhooks/github', [], [], [], array_combine(
        array_map(fn ($h) => 'HTTP_'.strtoupper(str_replace('-', '_', $h)), array_keys($headers)),
        $headers,
    ), $body)->assertStatus(202)->assertJson(['deployments' => 1]);

    $deployment = Deployment::sole();
    expect($deployment->site_id)->toBe($site->id)
        ->and($deployment->trigger)->toBe(Deployment::TRIGGER_PUSH)
        ->and($deployment->commit_message)->toBe('Fix checkout');
});

it('rejects webhooks with a bad signature', function () {
    githubApp();
    Site::factory()->create(['repository' => 'acme/shop']);
    [$body] = signedPush(['ref' => 'refs/heads/main', 'repository' => ['full_name' => 'acme/shop']], 'wrong-secret');

    $this->call('POST', '/webhooks/github', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'wrong-secret'),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(401);

    expect(Deployment::count())->toBe(0);
});

it('ignores tag pushes, deleted branches and sites still being set up', function (array $payload) {
    githubApp();
    Site::factory()->create(['repository' => 'acme/shop', 'branch' => 'main', 'status' => SiteStatus::Creating]);
    $body = json_encode(['repository' => ['full_name' => 'acme/shop'], ...$payload]);

    $this->call('POST', '/webhooks/github', [], [], [], [
        'HTTP_X_GITHUB_EVENT' => 'push',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'whsec'),
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertSuccessful();

    expect(Deployment::count())->toBe(0);
})->with([
    'tag' => [['ref' => 'refs/tags/v1']],
    'deleted branch' => [['ref' => 'refs/heads/main', 'deleted' => true]],
    'site still creating' => [['ref' => 'refs/heads/main']],
]);

it('signs app requests with a JWT that GitHub accepts the shape of', function () {
    $app = githubApp();

    [$header, $payload, $signature] = explode('.', GitHubClient::appJwt($app));
    $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
    $data = $header.'.'.$payload;
    $raw = base64_decode(strtr($signature, '-_', '+/').str_repeat('=', (4 - strlen($signature) % 4) % 4));
    $public = openssl_pkey_get_details(openssl_pkey_get_private($app->private_key))['key'];

    expect(json_decode(base64_decode(strtr($header, '-_', '+/')), true))->toBe(['alg' => 'RS256', 'typ' => 'JWT'])
        ->and($claims['iss'])->toBe('Iv23abc')
        ->and($claims['exp'] - $claims['iat'])->toBeLessThanOrEqual(600)
        ->and($claims['iat'])->toBeLessThan(time())
        ->and(openssl_verify($data, $raw, $public, OPENSSL_ALGO_SHA256))->toBe(1);
});

it('builds a manifest that points GitHub back at the panel', function () {
    Setting::put(Setting::PUBLIC_URL, 'https://panel.example.com/');

    $manifest = app(AppSetup::class)->manifest();

    expect($manifest['url'])->toBe('https://panel.example.com')
        ->and($manifest['hook_attributes'])->toBe(['url' => 'https://panel.example.com/webhooks/github', 'active' => true])
        ->and($manifest['redirect_url'])->toBe('https://panel.example.com/settings/github/callback')
        ->and($manifest['default_permissions'])->toBe([
            'contents' => 'read', 'metadata' => 'read', 'checks' => 'read', 'statuses' => 'write', 'deployments' => 'write',
        ])
        ->and($manifest['default_events'])->toBe(['push', 'check_suite', 'status'])
        ->and($manifest['public'])->toBeFalse()
        ->and(strlen($manifest['name']))->toBeLessThanOrEqual(34);
});

it('finishes the manifest flow only with the state it issued', function () {
    $this->actingAs(User::factory()->create());
    Setting::put(Setting::PUBLIC_URL, 'https://panel.example.com');
    Http::fake(['api.github.com/app-manifests/*' => Http::response([
        'id' => 7, 'slug' => 'cloud-panel-x', 'name' => 'Cloud Panel x', 'client_id' => 'Iv1', 'client_secret' => 'cs',
        'webhook_secret' => 'ws', 'pem' => 'PEM', 'owner' => ['login' => 'acme'], 'html_url' => 'https://github.com/apps/cloud-panel-x',
    ], 201)]);

    $this->withSession(['github_manifest_state' => 'expected'])
        ->get(route('github.callback', ['code' => 'c', 'state' => 'forged']))
        ->assertRedirect(route('github.show'));
    expect(GithubApp::count())->toBe(0);

    $this->withSession(['github_manifest_state' => 'expected'])
        ->get(route('github.callback', ['code' => 'c', 'state' => 'expected']))
        ->assertRedirect('https://github.com/apps/cloud-panel-x/installations/new');
    expect(GithubApp::sole()->webhook_secret)->toBe('ws');
});

it('syncs installations from GitHub', function () {
    $this->actingAs(User::factory()->create());
    githubApp();
    GithubInstallation::create(['installation_id' => 1, 'account_login' => 'gone', 'account_type' => 'User']);
    Http::fake(['api.github.com/app/installations*' => Http::response([
        ['id' => 2, 'account' => ['login' => 'acme', 'type' => 'Organization', 'avatar_url' => 'https://a'], 'repository_selection' => 'selected'],
    ])]);

    $this->post(route('github.sync'))->assertRedirect(route('github.show'));

    expect(GithubInstallation::pluck('account_login')->all())->toBe(['acme']);
});

it('detects how to host a repository', function (array $input, ?SiteType $type, string $webDirectory) {
    $result = RepositoryInspector::classify(...[
        'files' => [], 'composer' => null, 'package' => null, 'envExample' => null,
        'styleCss' => null, 'pluginFile' => null, 'repositoryName' => 'repo', ...$input,
    ]);

    expect($result['type'])->toBe($type)
        ->and($result['web_directory'])->toBe($webDirectory);
})->with([
    'Laravel' => [['composer' => ['require' => ['php' => '^8.3', 'laravel/framework' => '^13.0']]], SiteType::Laravel, 'public'],
    'plain PHP' => [['files' => ['index.php']], SiteType::Php, ''],
    'Next.js app' => [['package' => ['dependencies' => ['next' => '15'], 'scripts' => ['build' => 'next build', 'start' => 'next start']]], SiteType::Node, ''],
    'Vite SPA' => [['package' => ['devDependencies' => ['vite' => '7'], 'scripts' => ['build' => 'vite build']]], SiteType::Static, 'dist'],
    'Create React App' => [['package' => ['dependencies' => ['react-scripts' => '5'], 'scripts' => ['build' => 'x']]], SiteType::Static, 'build'],
    'plain HTML' => [['files' => ['index.html']], SiteType::Static, ''],
    'WordPress theme' => [['styleCss' => "/*\nTheme Name: Acme\n*/"], SiteType::WordPress, ''],
    'unknown' => [['files' => ['README.md']], null, ''],
]);

it('reads the database engine and PHP minimum for Laravel', function () {
    $result = RepositoryInspector::classify(
        files: [], composer: ['require' => ['php' => '>=8.2.0', 'laravel/framework' => '^12']], package: null,
        envExample: "APP_NAME=x\nDB_CONNECTION=pgsql\n", styleCss: null, pluginFile: null, repositoryName: 'x',
    );

    expect($result['database']?->value)->toBe('postgresql')
        ->and($result['php_minimum'])->toBe('8.2');
});

it('explains the anonymous rate limit instead of passing GitHub\'s text through', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'API rate limit exceeded for 203.0.113.9.'], 403, [
        'X-RateLimit-Remaining' => '0',
        'X-RateLimit-Reset' => (string) now()->addMinutes(20)->timestamp,
    ])]);

    expect(fn () => app(GitHubClient::class)->repository('acme/shop', null))
        ->toThrow(GitHubException::class, 'hourly limit for requests without the GitHub App is used up until');
});

it('lists repositories newest push first, with their language for the picker', function () {
    $this->actingAs(User::factory()->create());
    githubApp();
    GithubInstallation::create(['installation_id' => 5, 'account_login' => 'acme', 'account_type' => 'Organization']);
    Http::fake([
        'api.github.com/app/installations/5/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
        'api.github.com/installation/repositories*' => Http::response(['repositories' => [
            ['full_name' => 'acme/old', 'private' => false, 'default_branch' => 'main', 'pushed_at' => '2026-01-01T00:00:00Z', 'language' => 'Vue', 'description' => null],
            ['full_name' => 'acme/shop', 'private' => true, 'default_branch' => 'main', 'pushed_at' => '2026-11-27T00:00:00Z', 'language' => 'PHP', 'description' => 'Store'],
        ]]),
    ]);

    $repos = $this->getJson(route('github.repositories'))->assertOk()->json('repositories');

    expect(array_column($repos, 'full_name'))->toBe(['acme/shop', 'acme/old'])
        ->and($repos[0])->toMatchArray(['language' => 'PHP', 'description' => 'Store', 'private' => true, 'account' => 'acme']);
});

it('leaves the webhook out of the manifest when GitHub cannot reach the panel', function (?string $publicUrl) {
    config(['app.url' => 'http://localhost:8000']);
    Setting::put(Setting::PUBLIC_URL, $publicUrl);

    $manifest = app(AppSetup::class)->manifest();

    expect($manifest)->not->toHaveKey('hook_attributes')
        ->and($manifest)->not->toHaveKey('default_events')
        ->and($manifest['redirect_url'])->toEndWith('/settings/github/callback');
})->with([
    'no public URL' => [null],
    'a .test name' => ['https://panel.test'],
    'a private IP' => ['https://192.168.1.5'],
]);

it('adds a webhook secret when a public URL is saved for an app made on localhost', function () {
    $this->actingAs(User::factory()->create());
    $app = githubApp();
    $app->update(['webhook_secret' => '']);
    Http::fake(['api.github.com/app/hook/config' => Http::response(['url' => 'x'])]);

    $this->put(route('github.public-url'), ['public_url' => 'https://panel.example.com']);

    $secret = $app->fresh()->webhook_secret;
    expect(strlen($secret))->toBe(40);
    Http::assertSent(fn ($request) => $request->method() === 'PATCH'
        && $request['url'] === 'https://panel.example.com/webhooks/github'
        && $request['secret'] === $secret);
});

it('reads public files from the raw file server and caches repository reads', function () {
    $this->actingAs(User::factory()->create());
    Http::fake([
        'api.github.com/repos/acme/shop' => Http::response(['full_name' => 'acme/shop', 'private' => false, 'default_branch' => 'main']),
        'api.github.com/repos/acme/shop/contents*' => Http::response([['name' => 'composer.json'], ['name' => 'artisan']]),
        'api.github.com/repos/acme/shop/branches*' => Http::response([['name' => 'main']]),
        'raw.githubusercontent.com/acme/shop/main/composer.json' => Http::response('{"require":{"laravel/framework":"^13.0"}}'),
        'raw.githubusercontent.com/*' => Http::response('', 404),
    ]);

    $this->getJson(route('github.inspect', ['repository' => 'acme/shop']))->assertOk()->assertJson(['type' => 'laravel']);
    $this->getJson(route('github.inspect', ['repository' => 'acme/shop']))->assertOk()->assertJson(['type' => 'laravel']);

    $apiCalls = collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.github.com'));
    expect($apiCalls)->toHaveCount(3);
    Http::assertSent(fn ($request) => $request->url() === 'https://raw.githubusercontent.com/acme/shop/main/composer.json');
});

it('explains that a repository it cannot find may be private', function () {
    $this->actingAs(User::factory()->create());
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Not Found'], 404)]);

    $this->getJson(route('github.inspect', ['repository' => 'acme/secret']))
        ->assertStatus(422)
        ->assertJson(['message' => 'GitHub has no public repository called acme/secret. If it is private, connect the GitHub App in Settings → GitHub and give it access, then pick it from your repositories.']);
});

it('connects an app created by hand on GitHub', function () {
    $this->actingAs(User::factory()->create());
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    Http::fake([
        'api.github.com/app' => Http::response(['id' => 42, 'slug' => 'cloud-deploys', 'name' => 'Cloud Deploys', 'owner' => ['login' => 'mhmohon'], 'html_url' => 'https://github.com/apps/cloud-deploys']),
        'api.github.com/app/installations*' => Http::response([]),
    ]);

    $this->post(route('github.import'), [
        'client_id' => 'Iv23liExample',
        'private_key' => UploadedFile::fake()->createWithContent('key.pem', $pem),
        'webhook_secret' => str_repeat('s', 32),
    ])->assertRedirect(route('github.show'));

    $app = GithubApp::sole();
    expect($app->app_id)->toBe(42)
        ->and($app->slug)->toBe('cloud-deploys')
        ->and($app->owner_login)->toBe('mhmohon')
        ->and($app->webhook_secret)->toBe(str_repeat('s', 32));
    Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/app' && str_starts_with($request->header('Authorization')[0], 'Bearer '));
});

it('refuses a private key GitHub does not accept for that Client ID', function () {
    $this->actingAs(User::factory()->create());
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $pem);
    Http::fake(['api.github.com/app' => Http::response(['message' => 'A JSON web token could not be decoded'], 401)]);

    $this->post(route('github.import'), [
        'client_id' => 'Iv23liExample',
        'private_key' => UploadedFile::fake()->createWithContent('key.pem', $pem),
        'webhook_secret' => str_repeat('s', 32),
    ])->assertSessionHasErrors('client_id');

    $this->post(route('github.import'), [
        'client_id' => 'Iv23liExample',
        'private_key' => UploadedFile::fake()->createWithContent('key.pem', 'not a key'),
        'webhook_secret' => str_repeat('s', 32),
    ])->assertSessionHasErrors('private_key');

    expect(GithubApp::count())->toBe(0);
});

it('sends GitHub an empty JSON object, not a list, on body-less posts', function () {
    $app = githubApp();
    Http::fake([
        'api.github.com/app-manifests/*' => Http::response(['id' => 1, 'slug' => 's', 'name' => 'n', 'client_id' => 'c', 'client_secret' => 'x', 'pem' => 'p', 'html_url' => 'h'], 201),
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
    ]);

    app(GitHubClient::class)->convertManifest('code');
    app(GitHubClient::class)->installationToken(GithubInstallation::create(['installation_id' => 9, 'account_login' => 'acme', 'account_type' => 'User']));

    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->body() === '{}');
    expect(collect(Http::recorded())->every(fn ($pair) => $pair[0]->body() === '{}'))->toBeTrue();
});
