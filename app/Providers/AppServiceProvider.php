<?php

namespace App\Providers;

use App\Models\User;
use App\Ssh\PhpseclibConnector;
use App\Ssh\SshConnector;
use App\Support\AppVersion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SshConnector::class, PhpseclibConnector::class);
        $this->app->singleton(AppVersion::class, fn () => AppVersion::make());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureTunnelAssets();

        // Adding, removing, wiping and restarting servers, deleting sites and databases,
        // and the panel's settings and team. Users with the "user" role do the rest.
        Gate::define('admin', fn (User $user) => $user->isAdmin());
        // Creating workspaces is the panel owner's; panel-wide settings are the primary workspace's admins'.
        Gate::define('panel-owner', fn (User $user) => $user->isPanelOwner());
        Gate::define('panel-admin', fn (User $user) => $user->isPanelAdmin());
    }

    /**
     * In local development the page loads its scripts from the Vite dev server on this
     * machine (http://[::1]:5173). A browser on the public tunnel address (cloudflared,
     * for GitHub webhooks) cannot reach that, so the page renders but no button works.
     * Those visitors get the built assets instead, kept current by `vp build --watch`,
     * which `composer dev` runs alongside the dev server.
     */
    protected function configureTunnelAssets(): void
    {
        if (! $this->app->isLocal()) {
            return;
        }

        if ($this->app->runningInConsole()) {
            DevCommands::nodeExec('vp build --watch', 'build');

            // Horizon replaces queue:listen. Its listen mode restarts the workers when code
            // changes, so edits take effect without restarting `composer run dev`.
            DevCommands::artisan('horizon:listen', 'horizon');

            return;
        }

        $host = $this->app->make(Request::class)->getHost();

        if (! in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true) && is_file(public_path('build/manifest.json'))) {
            // A hot file that never exists, so Vite serves public/build.
            Vite::useHotFile(storage_path('framework/vite.hot.unused'));
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
