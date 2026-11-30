<?php

namespace App\Http\Controllers;

use App\Databases\RedisManager;
use App\Enums\SiteStatus;
use App\Models\RedisUser;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A site's own Redis user: add it, show its password, re-key it, remove it.
 */
class SiteRedisController extends Controller
{
    /**
     * Add Redis to the site, or try again after adding it failed.
     */
    public function store(Request $request, Site $site, RedisManager $manager): RedirectResponse
    {
        $this->ensureActive($site);
        abort_unless($site->type->supportsRedis(), 409, 'A static site has no code that could use Redis.');
        abort_unless($site->server->hasSoftware('redis'), 409, "Redis is not installed on {$site->server->name}.");

        $redis = $site->redisUser;

        if ($redis !== null) {
            abort_unless($redis->status === RedisUser::STATUS_FAILED, 409, 'This site already has Redis.');
            $manager->retry($redis, $request->user());

            return back();
        }

        try {
            $manager->add($site, $request->user());
        } catch (RuntimeException $e) {
            abort(409, $e->getMessage());
        }

        return back();
    }

    public function credentials(Site $site): JsonResponse
    {
        $redis = $site->redisUser ?? abort(404);

        return response()->json([
            'host' => '127.0.0.1',
            'port' => RedisUser::PORT,
            'username' => $redis->username,
            'password' => $redis->password,
            'prefix' => $redis->prefix,
            'database' => $redis->database,
            'cache_database' => $redis->cache_database,
        ]);
    }

    public function resetPassword(Request $request, Site $site, RedisManager $manager): RedirectResponse
    {
        $this->ensureActive($site);
        $redis = $this->settled($site);

        $manager->resetPassword($redis, $request->user());

        return back();
    }

    public function destroy(Request $request, Site $site, RedisManager $manager): RedirectResponse
    {
        $this->ensureActive($site);
        $redis = $this->settled($site);

        $manager->remove($redis, $request->user());

        return back();
    }

    /** The site's Redis user, when no change to it is running. */
    private function settled(Site $site): RedisUser
    {
        $redis = $site->redisUser ?? abort(404);

        abort_if(
            in_array($redis->status, [RedisUser::STATUS_CREATING, RedisUser::STATUS_REMOVING], true),
            409,
            'Wait until the current Redis change has finished.',
        );

        return $redis;
    }

    private function ensureActive(Site $site): void
    {
        abort_unless($site->status === SiteStatus::Active, 409, 'Wait until the site has finished setting up.');
    }
}
