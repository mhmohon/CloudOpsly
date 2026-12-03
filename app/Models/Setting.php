<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Panel-wide settings, such as the public URL GitHub sends webhooks to, and each
 * workspace's own settings, stored under keys that start with the workspace.
 */
class Setting extends Model
{
    public const PUBLIC_URL = 'public_url';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::query()->find($key)->value ?? $default;
    }

    public static function put(string $key, ?string $value): void
    {
        self::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }

    /**
     * The key a workspace's own setting is stored under. Without a workspace: the
     * current person's, or outside a request the primary one.
     */
    public static function workspaceKey(string $key, ?int $workspaceId = null): string
    {
        $workspaceId ??= Workspace::currentId() ?? Workspace::primaryId();

        return "workspace:{$workspaceId}:{$key}";
    }

    /**
     * The address GitHub can reach the panel on, without a trailing slash.
     */
    public static function publicUrl(): ?string
    {
        $url = self::get(self::PUBLIC_URL);

        return $url === null || $url === '' ? null : rtrim($url, '/');
    }

    public const PANEL_ID = 'panel_id';

    /**
     * A random id for this panel, made once. Written next to every site the panel sets up,
     * so a second panel managing the same server cannot take a site over by accident.
     */
    public static function panelId(): string
    {
        $id = self::get(self::PANEL_ID);

        if ($id === null || $id === '') {
            $id = Str::lower(Str::random(16));
            self::put(self::PANEL_ID, $id);
        }

        return $id;
    }

    /**
     * The panel's own address for links in messages and on GitHub: the public URL when set.
     */
    public static function panelUrl(): string
    {
        return self::publicUrl() ?? rtrim((string) config('app.url'), '/');
    }
}
