<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Horizon normally lets anyone in when APP_ENV is local. This panel runs as local
     * behind a public tunnel, so the dashboard is admin-only everywhere.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn (Request $request) => Gate::forUser($request->user())->check('viewHorizon'));
    }

    protected function gate(): void
    {
        // Queued jobs carry every workspace's work, so only the primary workspace's admins see them.
        Gate::define('viewHorizon', fn (?User $user = null) => $user?->isPanelAdmin() ?? false);
    }
}
