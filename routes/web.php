<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DatabaseController;
use App\Http\Controllers\GitHubController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\ServerActionController;
use App\Http\Controllers\ServerController;
use App\Http\Controllers\SiteActionController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::post('webhooks/github', GitHubWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('webhooks.github');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::resource('servers', ServerController::class)->except(['edit', 'update']);
    Route::controller(ServerActionController::class)->prefix('servers/{server}')->name('servers.')->group(function () {
        Route::post('check', 'check')->name('check');
        Route::post('provision', 'provision')->name('provision');
        Route::post('stats', 'refreshStats')->name('stats');
        Route::post('restart', 'restart')->name('restart');
        Route::post('wipe', 'wipe')->name('wipe');
        Route::post('services/restart', 'restartService')->name('services.restart');
        Route::get('storage', 'storage')->name('storage');
        Route::post('storage/files', 'removeFile')->name('storage.remove');
        Route::post('storage/clean', 'clean')->name('storage.clean');
    });

    Route::resource('sites', SiteController::class)->except(['edit', 'update']);
    Route::controller(SiteActionController::class)->prefix('sites/{site}')->name('sites.')->group(function () {
        Route::post('deploy', 'deploy')->name('deploy');
        Route::post('deployments/{deployment}/rollback', 'rollback')->name('rollback');
        Route::post('setup', 'retrySetup')->name('setup');
        Route::post('ssl', 'issueSsl')->name('ssl');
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
    });

    Route::get('databases', [DatabaseController::class, 'index'])->name('databases.index');
    Route::post('databases', [DatabaseController::class, 'store'])->name('databases.store');
    Route::get('databases/{database}', [DatabaseController::class, 'show'])->name('databases.show');
    Route::get('databases/{database}/tables', [DatabaseController::class, 'tables'])->name('databases.tables');
    Route::get('databases/{database}/tables/{table}', [DatabaseController::class, 'rows'])->name('databases.rows')->where('table', '[^/]+');
    Route::post('databases/{database}/query', [DatabaseController::class, 'query'])->name('databases.query');
    Route::get('databases/{database}/credentials', [DatabaseController::class, 'credentials'])->name('databases.credentials');
    Route::post('databases/{database}/password', [DatabaseController::class, 'resetPassword'])->name('databases.password');
    Route::delete('databases/{database}', [DatabaseController::class, 'destroy'])->name('databases.destroy');

    Route::controller(GitHubController::class)->prefix('settings/github')->name('github.')->group(function () {
        Route::post('import', 'import')->name('import');
        Route::get('/', 'show')->name('show');
        Route::put('public-url', 'updatePublicUrl')->name('public-url');
        Route::get('register', 'register')->name('register');
        Route::get('callback', 'callback')->name('callback');
        Route::get('installed', 'installed')->name('installed');
        Route::post('sync', 'sync')->name('sync');
        Route::delete('/', 'disconnect')->name('disconnect');
        Route::get('repositories', 'repositories')->name('repositories');
        Route::get('inspect', 'inspect')->name('inspect');
    });

    Route::get('activity', [TaskController::class, 'index'])->name('tasks.index');
    Route::get('activity/{task}', [TaskController::class, 'show'])->name('tasks.show');
    Route::post('activity/{task}/retry', [TaskController::class, 'retry'])->name('tasks.retry');
});

require __DIR__.'/settings.php';
