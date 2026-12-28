<?php

use App\Http\Controllers\AlertController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BackupFileController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\DeployHookController;
use App\Http\Controllers\DeployKeyController;
use App\Http\Controllers\GitHubController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\ServerActionController;
use App\Http\Controllers\ServerAgentController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\ServerRuntimeController;
use App\Http\Controllers\ServerUpdateController;
use App\Http\Controllers\SiteActionController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SiteDnsController;
use App\Http\Controllers\SiteRedisController;
use App\Http\Controllers\SiteWordPressController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::get('invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
Route::post('invitations/{token}', [InvitationController::class, 'accept'])
    ->middleware('throttle:10,1')
    ->name('invitations.accept');

Route::post('webhooks/github', GitHubWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.github');

Route::post('hooks/deploy/{site}/{token}', DeployHookController::class)
    ->whereNumber('site')
    ->middleware('throttle:30,1')
    ->name('hooks.deploy');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Adding, removing, wiping and restarting servers, and deleting sites and databases,
    // are for owners and admins. Users with the "user" role use what is there.
    // Registered first, so servers/create is not taken for a server's page.
    Route::resource('servers', ServerController::class)->only(['create', 'store', 'destroy'])->middleware('can:admin');
    Route::resource('servers', ServerController::class)->only(['index', 'show']);
    Route::controller(ServerActionController::class)->prefix('servers/{server}')->name('servers.')->group(function () {
        Route::post('stats', 'refreshStats')->name('stats');
        Route::post('services/restart', 'restartService')->name('services.restart');
        Route::get('storage', 'storage')->name('storage');

        Route::middleware('can:admin')->group(function () {
            Route::post('check', 'check')->name('check');
            Route::post('provision', 'provision')->name('provision');
            Route::post('restart', 'restart')->name('restart');
            Route::post('wipe', 'wipe')->name('wipe');
            Route::post('storage/files', 'removeFile')->name('storage.remove');
            Route::post('storage/clean', 'clean')->name('storage.clean');
        });
    });

    // Operating system updates. Anyone may see what is waiting; installing is for admins.
    Route::controller(ServerUpdateController::class)->prefix('servers/{server}/updates')->name('servers.updates.')->group(function () {
        Route::get('/', 'packages')->name('packages');

        Route::middleware('can:admin')->group(function () {
            Route::post('/', 'install')->name('install');
            Route::put('automatic', 'automatic')->name('automatic');
        });
    });

    // Installing, removing and choosing the default PHP and Node.js versions.
    Route::post('servers/{server}/runtimes', [ServerRuntimeController::class, 'update'])->middleware('can:admin')->name('servers.runtimes.update');

    // AI agents (OpenClaw, Claude Code, Codex). An agent can do whatever its user may on the
    // server, so installing one and talking to it are for owners and admins.
    Route::controller(ServerAgentController::class)->prefix('servers/{server}/agents')->name('servers.agents.')->middleware('can:admin')->group(function () {
        Route::post('/', 'store')->name('store');
        Route::delete('{agent}', 'destroy')->name('destroy');
        Route::post('{agent}/prompts', 'prompt')->middleware('throttle:30,1')->name('prompt');
        Route::post('{agent}/conversations', 'newConversation')->name('conversation');
        Route::get('{agent}/token', 'token')->name('token');
    });

    // Monitoring: a server's readings over time, and the alerts raised from them.
    Route::get('servers/{server}/metrics', [AlertController::class, 'metrics'])->name('servers.metrics');
    Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index');

    // Backups hold every database's data, so only owners and admins change, download or restore them.
    Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
    Route::get('backups/{plan}', [BackupController::class, 'show'])->name('backups.show');
    Route::middleware('can:admin')->group(function () {
        Route::post('backups', [BackupController::class, 'store'])->name('backups.store');
        Route::put('backups/{plan}', [BackupController::class, 'update'])->name('backups.update');
        Route::delete('backups/{plan}', [BackupController::class, 'destroy'])->name('backups.destroy');
        Route::post('backups/{plan}/run', [BackupController::class, 'run'])->name('backups.run');
        Route::get('backup-runs/{backup}/files/{file}', [BackupFileController::class, 'download'])->whereNumber('file')->name('backups.files.download');
        Route::post('backup-runs/{backup}/files/{file}/restore', [BackupFileController::class, 'restore'])->whereNumber('file')->name('backups.files.restore');
        Route::delete('backup-runs/{backup}', [BackupFileController::class, 'destroy'])->name('backups.runs.destroy');
    });

    // Deploy keys for private repositories the GitHub App cannot read, made on the new-site form.
    Route::post('sites/deploy-keys', [DeployKeyController::class, 'store'])->middleware('throttle:20,1')->name('sites.deploy-keys.store');
    Route::post('sites/deploy-keys/{key}/check', [DeployKeyController::class, 'check'])->whereUuid('key')->middleware('throttle:20,1')->name('sites.deploy-keys.check');
    Route::resource('sites', SiteController::class)->except(['edit', 'update', 'destroy']);
    Route::delete('sites/{site}', [SiteController::class, 'destroy'])->middleware('can:admin')->name('sites.destroy');
    Route::controller(SiteActionController::class)->prefix('sites/{site}')->name('sites.')->group(function () {
        Route::post('deploy', 'deploy')->name('deploy');
        Route::post('deployments/{deployment}/rollback', 'rollback')->name('rollback');
        Route::post('setup', 'retrySetup')->name('setup');
        Route::post('ssl', 'issueSsl')->name('ssl');
        Route::post('nginx', 'updateNginx')->name('nginx');
        Route::put('compression', 'compression')->name('compression');
        Route::put('browser-cache', 'browserCache')->name('browser-cache');
        Route::get('dns-check', 'dnsCheck')->name('dns-check');
        Route::put('domain', 'changeDomain')->name('domain');
        Route::put('settings', 'updateSettings')->name('settings');
        Route::get('environment', 'environment')->name('environment');
        Route::put('environment', 'updateEnvironment')->name('environment.update');
        Route::get('logs', 'logs')->name('logs');
        Route::post('commands', 'runCommand')->name('commands.run');
        Route::put('scheduler', 'scheduler')->name('scheduler');
        Route::post('daemons', 'storeDaemon')->name('daemons.store');
        Route::delete('daemons/{daemon}', 'destroyDaemon')->name('daemons.destroy');
        Route::get('wordpress-password', 'wordpressPassword')->name('wordpress.password');
        Route::post('deploy-hook', 'createDeployHook')->name('deploy-hook.store');
        Route::delete('deploy-hook', 'removeDeployHook')->name('deploy-hook.destroy');
        Route::post('auto-deploy-check', 'checkAutoDeploy')->middleware('throttle:10,1')->name('auto-deploy-check');
    });

    // Where a site's domain points and who hosts its DNS; admins can point it at the server through Cloudflare.
    Route::get('sites/{site}/dns', [SiteDnsController::class, 'show'])->middleware('throttle:30,1')->name('sites.dns.show');
    Route::put('sites/{site}/dns', [SiteDnsController::class, 'update'])->middleware(['can:admin', 'throttle:10,1'])->name('sites.dns.update');

    // WordPress health and one-click fixes. They run as the site user, like commands, so everyone may use them.
    Route::controller(SiteWordPressController::class)->prefix('sites/{site}/wordpress')->name('sites.wordpress.')->group(function () {
        Route::get('status', 'status')->name('status');
        Route::post('fix', 'fix')->name('fix');
        Route::post('plugins', 'plugin')->name('plugins');
    });

    // Adding Redis and changing its password are for everyone, like databases; removing it is for admins.
    Route::controller(SiteRedisController::class)->prefix('sites/{site}/redis')->name('sites.redis.')->group(function () {
        Route::post('/', 'store')->name('store');
        Route::get('credentials', 'credentials')->name('credentials');
        Route::post('password', 'resetPassword')->name('password');
        Route::delete('/', 'destroy')->middleware('can:admin')->name('destroy');
    });

    Route::get('databases', [DatabaseController::class, 'index'])->name('databases.index');
    Route::post('databases', [DatabaseController::class, 'store'])->name('databases.store');
    Route::get('databases/{database}', [DatabaseController::class, 'show'])->name('databases.show');
    Route::get('databases/{database}/tables', [DatabaseController::class, 'tables'])->name('databases.tables');
    Route::get('databases/{database}/tables/{table}', [DatabaseController::class, 'rows'])->name('databases.rows')->where('table', '[^/]+');
    Route::post('databases/{database}/query', [DatabaseController::class, 'query'])->name('databases.query');
    Route::get('databases/{database}/credentials', [DatabaseController::class, 'credentials'])->name('databases.credentials');
    Route::post('databases/{database}/password', [DatabaseController::class, 'resetPassword'])->name('databases.password');
    Route::delete('databases/{database}', [DatabaseController::class, 'destroy'])->middleware('can:admin')->name('databases.destroy');

    Route::controller(GitHubController::class)->prefix('settings/github')->name('github.')->group(function () {
        // Used by the new-site form, so every team member may list repositories.
        Route::get('repositories', 'repositories')->name('repositories');
        Route::get('inspect', 'inspect')->name('inspect');

        Route::middleware('can:admin')->group(function () {
            Route::post('import', 'import')->name('import');
            Route::get('/', 'show')->name('show');
            Route::put('public-url', 'updatePublicUrl')->middleware('can:panel-admin')->name('public-url');
            Route::get('register', 'register')->name('register');
            Route::get('callback', 'callback')->name('callback');
            Route::get('installed', 'installed')->name('installed');
            Route::post('sync', 'sync')->name('sync');
            Route::delete('/', 'disconnect')->name('disconnect');
        });
    });

    Route::get('activity', [TaskController::class, 'index'])->name('tasks.index');
    Route::get('activity/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::get('activity/{task}/log', [TaskController::class, 'log'])->name('tasks.log');
    Route::post('activity/{task}/retry', [TaskController::class, 'retry'])->name('tasks.retry');
});

require __DIR__.'/settings.php';
