<?php

namespace App\Dns;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * A workspace's Cloudflare API token, used to point its domains at its servers.
 * The token is a secret, so it is stored encrypted and never sent to the page.
 */
final class CloudflareSettings
{
    private const TOKEN = 'cloudflare_token';

    public static function token(?int $workspaceId = null): ?string
    {
        $value = Setting::get(Setting::workspaceKey(self::TOKEN, $workspaceId));

        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }

    public static function save(?string $token, ?int $workspaceId = null): void
    {
        Setting::put(Setting::workspaceKey(self::TOKEN, $workspaceId), $token !== null ? Crypt::encryptString($token) : null);
    }

    public static function client(?int $workspaceId = null): ?Cloudflare
    {
        $token = self::token($workspaceId);

        return $token !== null ? new Cloudflare($token) : null;
    }
}
