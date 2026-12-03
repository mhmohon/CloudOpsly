<?php

namespace App\Http\Controllers;

use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Models\Site;
use App\Sites\WordPress\WordPressDoctor;
use App\Sites\WordPress\WordPressFix;
use App\Ssh\SshException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * A WordPress site's health, and the one-click fixes for what is wrong with it.
 */
class SiteWordPressController extends Controller
{
    public function status(Site $site, WordPressDoctor $doctor): JsonResponse
    {
        $this->ensureWordPress($site);

        try {
            return response()->json($doctor->inspect($site));
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function fix(Request $request, Site $site, WordPressDoctor $doctor): RedirectResponse
    {
        $this->ensureWordPress($site);

        $input = $request->validate([
            'fixes' => ['array', 'max:20'],
            'fixes.*' => ['string', Rule::enum(WordPressFix::class)],
            'deactivate' => ['array', 'max:20'],
            'deactivate.*' => ['string', 'regex:'.WordPressDoctor::SLUG_PATTERN],
        ]);

        try {
            $doctor->fix(
                $site,
                array_values(array_map(WordPressFix::from(...), $input['fixes'] ?? [])),
                $input['deactivate'] ?? [],
                $request->user(),
            );
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Fixing. Follow along below; the page checks the site again when it is done.']);

        return back();
    }

    public function plugin(Request $request, Site $site, WordPressDoctor $doctor): RedirectResponse
    {
        $this->ensureWordPress($site);

        $input = $request->validate([
            'plugin' => ['required', 'string', 'regex:'.WordPressDoctor::SLUG_PATTERN],
            'action' => ['required', Rule::in(WordPressDoctor::PLUGIN_ACTIONS)],
        ]);

        $doctor->plugin($site, $input['plugin'], $input['action'], $request->user());

        return back();
    }

    private function ensureWordPress(Site $site): void
    {
        abort_unless($site->type === SiteType::WordPress, 404);
        abort_unless($site->status === SiteStatus::Active, 409, 'Wait until the site has finished setting up.');
    }
}
