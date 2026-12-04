<?php

namespace App\Http\Controllers\Settings;

use App\Dns\Cloudflare;
use App\Dns\DnsProviderException;
use App\Dns\DnsProviders;
use App\Dns\Hostinger;
use App\Dns\Namecheap;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The DNS providers the panel can point a site's domain at its server through:
 * Cloudflare, Hostinger and Namecheap.
 */
class DnsProviderController extends Controller
{
    /** Answers with the address a request comes from, which Namecheap needs whitelisted. */
    public const IP_ECHO = 'https://api.ipify.org';

    public function edit(): Response
    {
        $namecheap = DnsProviders::credentials('namecheap');

        return Inertia::render('settings/dns', [
            // Secrets stay here: the page only learns what is connected.
            'cloudflare' => DnsProviders::credentials('cloudflare') !== null,
            'hostinger' => DnsProviders::credentials('hostinger') !== null,
            'namecheap' => $namecheap === null ? null : ['api_user' => $namecheap['api_user'], 'client_ip' => $namecheap['client_ip']],
            'urls' => ['cloudflare' => Cloudflare::TOKEN_URL, 'hostinger' => Hostinger::TOKEN_URL, 'namecheap' => Namecheap::ACCESS_URL],
            'panelIp' => Inertia::defer(fn () => self::panelIp()),
        ]);
    }

    public function update(Request $request, string $provider): RedirectResponse
    {
        $credentials = match ($provider) {
            'cloudflare' => ['token' => $request->validate([
                'cloudflare_token' => ['required', 'string', 'min:20', 'max:200', 'regex:/^[A-Za-z0-9_-]+$/'],
            ], [
                'cloudflare_token.regex' => 'That does not look like a Cloudflare API token. Copy the token itself, not the Global API Key.',
            ])['cloudflare_token']],
            'hostinger' => ['token' => $request->validate([
                'hostinger_token' => ['required', 'string', 'min:20', 'max:500', 'regex:/^[\x21-\x7E]+$/'],
            ], [
                'hostinger_token.regex' => 'Paste the token on its own, without spaces.',
            ])['hostinger_token']],
            'namecheap' => (function () use ($request) {
                $input = $request->validate([
                    'api_user' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
                    'api_key' => ['required', 'string', 'min:20', 'max:100', 'regex:/^[A-Za-z0-9]+$/'],
                    'client_ip' => ['required', 'ipv4'],
                ], [
                    'api_key.regex' => 'That does not look like a Namecheap API key. Copy it from Profile → Tools → Namecheap API Access.',
                    'client_ip.ipv4' => 'Namecheap only whitelists IPv4 addresses.',
                ]);

                return ['api_user' => $input['api_user'], 'api_key' => $input['api_key'], 'client_ip' => $input['client_ip']];
            })(),
            default => abort(404),
        };

        $field = match ($provider) {
            'cloudflare' => 'cloudflare_token',
            'hostinger' => 'hostinger_token',
            default => 'api_key',
        };
        $label = DnsProviders::LABELS[$provider];

        // Tried before it is saved, so wrong details never replace working ones.
        try {
            $domains = DnsProviders::make($provider, $credentials)->verify();
        } catch (DnsProviderException $e) {
            return back()->withErrors([$field => $e->getMessage()]);
        }

        DnsProviders::save($provider, $credentials);
        Inertia::flash('toast', ['type' => 'success', 'message' => $domains === 1
            ? "{$label} connected. It can see 1 domain."
            : "{$label} connected. It can see {$domains} domains."]);

        return back();
    }

    public function destroy(string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, DnsProviders::KEYS, true), 404);

        DnsProviders::save($provider, null);
        Inertia::flash('toast', ['type' => 'success', 'message' => DnsProviders::LABELS[$provider].' disconnected. Its records are left as they are.']);

        return back();
    }

    /**
     * The panel's own public IPv4 address, as the internet sees it. Kept for a day.
     */
    public static function panelIp(): ?string
    {
        return Cache::remember('panel-public-ip', 86400, function () {
            try {
                $ip = trim(Http::timeout(5)->get(self::IP_ECHO)->body());
            } catch (ConnectionException|RequestException) {
                return null;
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $ip : null;
        });
    }
}
