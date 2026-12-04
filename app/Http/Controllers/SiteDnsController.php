<?php

namespace App\Http\Controllers;

use App\Dns\DnsProvider;
use App\Dns\DnsProviderException;
use App\Dns\DnsProviders;
use App\Models\Site;
use App\Models\User;
use App\Sites\Dns;
use App\Sites\SiteNaming;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;

/**
 * Pointing a site's domain at its server through the DNS provider that hosts it:
 * Cloudflare, Hostinger, or Namecheap, which can also move a domain back to its own DNS.
 *
 * @phpstan-import-type Plan from DnsProvider
 */
class SiteDnsController extends Controller
{
    /**
     * What would change at the provider for the site's domain and aliases to reach the server.
     */
    public function show(Site $site, Dns $dns): JsonResponse
    {
        $provider = $this->provider($site, $dns);

        if ($provider === null) {
            return response()->json(['connected' => false, 'plans' => []]);
        }

        try {
            return response()->json(['connected' => true, 'provider' => $provider->label(), 'plans' => $this->plans($site, $provider)]);
        } catch (DnsProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, Site $site, Dns $dns): JsonResponse
    {
        $input = $request->validate(['proxied' => ['nullable', 'boolean']]);
        $provider = $this->provider($site, $dns);

        if ($provider === null) {
            return response()->json(['message' => 'Connect the domain’s DNS provider in Settings → DNS first.'], 422);
        }

        // Worked out again here, so only what the provider holds now is changed.
        try {
            $plans = $this->plans($site, $provider, isset($input['proxied']) ? (bool) $input['proxied'] : null);
            $blocked = array_filter($plans, fn (array $plan) => $plan['error'] !== null);

            if ($blocked !== []) {
                return response()->json(['message' => array_values($blocked)[0]['error']], 422);
            }

            $provider->apply($plans, $site->server->ip_address);
        } catch (DnsProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // The page shows the new records straight away rather than the cached lookups.
        Cache::forget(SiteController::dnsCacheKey($site));
        Cache::forget('dns-host:'.$site->domain);
        Cache::forget('dns-registration:'.$site->domain);

        /** @var User $user */
        $user = $request->user();
        $label = $provider->label();
        $moved = collect($plans)->contains(fn (array $plan) => $plan['nameservers_from'] !== null);
        logger()->info("DNS pointed at server through {$label}", [
            'site_id' => $site->id, 'user_id' => $user->id, 'ip' => $site->server->ip_address,
            'names' => array_column($plans, 'name'), 'nameservers_moved' => $moved,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $moved
            ? "Moved the domain to {$label}’s DNS and set its records. New nameservers can take a few hours to reach everyone."
            : "DNS updated on {$label}. Most visitors reach the server within a few minutes."]);

        return response()->json(['plans' => $this->plans($site, $provider)]);
    }

    private function provider(Site $site, Dns $dns): ?DnsProvider
    {
        [$host, $registration] = SiteController::dnsHost($site, $dns);
        $use = DnsProviders::choose($host, $registration, DnsProviders::connected())['use'];

        return $use === null ? null : DnsProviders::client($use);
    }

    /**
     * @return list<Plan>
     */
    private function plans(Site $site, DnsProvider $provider, ?bool $proxied = null): array
    {
        $names = array_values(array_filter($site->serverNames(), fn (string $name) => ! SiteNaming::isTestDomain($name)));

        return $provider->plans($names, $site->server->ip_address, $proxied);
    }
}
