<?php

namespace App\Http\Controllers\Settings;

use App\Dns\Cloudflare;
use App\Dns\CloudflareException;
use App\Dns\CloudflareSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Cloudflare token the panel uses to point a site's domain at its server.
 */
class DnsProviderController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('settings/dns', [
            // The token is a secret: the page only learns whether one is saved.
            'cloudflare' => CloudflareSettings::token() !== null,
            'tokenUrl' => Cloudflare::TOKEN_URL,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'cloudflare_token' => ['required', 'string', 'min:20', 'max:200', 'regex:/^[A-Za-z0-9_-]+$/'],
        ], [
            'cloudflare_token.regex' => 'That does not look like a Cloudflare API token. Copy the token itself, not the Global API Key.',
        ]);

        // Tried before it is saved, so a wrong token never replaces a working one.
        try {
            $zones = (new Cloudflare($input['cloudflare_token']))->verify();
        } catch (CloudflareException $e) {
            return back()->withErrors(['cloudflare_token' => $e->getMessage()]);
        }

        CloudflareSettings::save($input['cloudflare_token']);
        Inertia::flash('toast', ['type' => 'success', 'message' => $zones === 1
            ? 'Cloudflare connected. The token can see 1 domain.'
            : "Cloudflare connected. The token can see {$zones} domains."]);

        return back();
    }

    public function destroy(): RedirectResponse
    {
        CloudflareSettings::save(null);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Cloudflare disconnected. Its records are left as they are.']);

        return back();
    }
}
