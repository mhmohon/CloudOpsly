<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Monitoring\MonitorSettings;
use App\Notifications\NotificationSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the monitor checks and when it raises alerts. Where alerts are sent is
 * shared with deploy results, under Settings → Notifications.
 */
class MonitoringController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/monitoring', [
            'settings' => MonitorSettings::all(),
            'hasChannels' => NotificationSettings::load()->hasChannels(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'notify' => ['required', 'boolean'],
            'disk' => ['required', 'integer', 'min:50', 'max:99'],
            'memory' => ['required', 'integer', 'min:50', 'max:100'],
            'cpu' => ['required', 'integer', 'min:50', 'max:100'],
            'ssl_days' => ['required', 'integer', 'min:1', 'max:60'],
        ]);

        MonitorSettings::save([
            ...$input,
            'enabled' => (bool) $input['enabled'],
            'notify' => (bool) $input['notify'],
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Monitoring settings saved.']);

        return back();
    }
}
