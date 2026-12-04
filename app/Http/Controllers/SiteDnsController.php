<?php

namespace App\Http\Controllers;

use App\Dns\Cloudflare;
use App\Dns\CloudflareException;
use App\Dns\CloudflareSettings;
use App\Models\Site;
use App\Models\User;
use App\Sites\SiteNaming;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/**
 * Where a site's domain points, who hosts its DNS, and pointing it at the server
 * through Cloudflare's API.
 *
 * @phpstan-import-type Plan from Cloudflare
 */
class SiteDnsController extends Controller
{
    /**
     * What would change on Cloudflare for the site's domain and aliases to reach the server.
     */
    public function show(Site $site): JsonResponse
    {
        $cloudflare = CloudflareSettings::client();

        if ($cloudflare === null) {
            return response()->json(['connected' => false, 'plans' => []]);
        }

        try {
            return response()->json(['connected' => true, 'plans' => $this->plans($site, $cloudflare)]);
        } catch (CloudflareException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, Site $site): JsonResponse
    {
        $input = $request->validate(['proxied' => ['nullable', 'boolean']]);
        $cloudflare = CloudflareSettings::client();

        if ($cloudflare === null) {
            return response()->json(['message' => 'Connect Cloudflare in Settings → DNS first.'], 422);
        }

        // Worked out again here, so only what Cloudflare holds now is changed.
        try {
            $plans = $this->plans($site, $cloudflare, isset($input['proxied']) ? (bool) $input['proxied'] : null);
            $blocked = array_filter($plans, fn (array $plan) => $plan['error'] !== null);

            if ($blocked !== []) {
                return response()->json(['message' => array_values($blocked)[0]['error']], 422);
            }

            foreach ($plans as $plan) {
                $cloudflare->apply($plan);
            }
        } catch (CloudflareException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // The page shows the new records straight away rather than the cached lookup.
        Cache::forget(SiteController::dnsCacheKey($site));

        /** @var User $user */
        $user = $request->user();
        logger()->info('DNS pointed at server through Cloudflare', [
            'site_id' => $site->id, 'user_id' => $user->id, 'ip' => $site->server->ip_address,
            'names' => array_column($plans, 'name'),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'DNS updated on Cloudflare. Most visitors reach the server within a few minutes.']);

        return response()->json(['plans' => $this->plans($site, $cloudflare)]);
    }

    /**
     * @return list<Plan>
     */
    private function plans(Site $site, Cloudflare $cloudflare, ?bool $proxied = null): array
    {
        $ip = $site->server->ip_address;

        return array_values(array_map(
            fn (string $name) => $cloudflare->plan($name, $ip, $proxied),
            array_filter($site->serverNames(), fn (string $name) => ! SiteNaming::isTestDomain($name)),
        ));
    }
}
