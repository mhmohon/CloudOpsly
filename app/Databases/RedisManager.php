<?php

namespace App\Databases;

use App\Models\RedisUser;
use App\Models\Site;
use App\Models\Task;
use App\Models\User;
use App\Scripts\Script;
use App\Sites\SiteScripts;
use RuntimeException;

/**
 * Gives a site its own Redis user, re-keys it and removes it. Each change runs as a task
 * under the server's lock, since the first one on a server restarts Redis.
 */
class RedisManager
{
    /**
     * Record the site's Redis user, with the next free pair of databases on its server.
     *
     * @throws RuntimeException when the server has no databases left
     */
    public function record(Site $site): RedisUser
    {
        $databases = RedisUser::freeDatabases($site->server)
            ?? throw new RuntimeException("Redis on {$site->server->name} has no databases left for another site.");

        $redis = RedisUser::create([
            'server_id' => $site->server_id,
            'site_id' => $site->id,
            'username' => $site->system_user,
            'password' => RedisUser::generatePassword(),
            'prefix' => $site->system_user.':',
            'database' => $databases[0],
            'cache_database' => $databases[1],
            'status' => RedisUser::STATUS_CREATING,
        ]);

        $site->setRelation('redisUser', $redis);

        return $redis;
    }

    public function add(Site $site, ?User $user = null): Task
    {
        $redis = $this->record($site);

        return $this->queue($site, $redis, 'Add Redis to '.$site->domain, 'scripts.redis.create', 'redis-create', $user);
    }

    /**
     * Retry a Redis user whose creation failed, keeping its databases.
     */
    public function retry(RedisUser $redis, ?User $user = null): Task
    {
        $redis->update(['status' => RedisUser::STATUS_CREATING]);

        return $this->queue($redis->site, $redis, 'Add Redis to '.$redis->site->domain, 'scripts.redis.create', 'redis-create', $user);
    }

    /**
     * Generate a new password and write it into the site. It is kept only once Redis has accepted it.
     */
    public function resetPassword(RedisUser $redis, ?User $user = null): Task
    {
        $next = $redis->replicate();
        $next->password = RedisUser::generatePassword();

        return $this->queue($redis->site, $next, 'Reset Redis password for '.$redis->site->domain, 'scripts.redis.password', 'redis-password', $user, [
            'redis_user_id' => $redis->id,
            'password' => encrypt($next->password),
        ]);
    }

    public function remove(RedisUser $redis, ?User $user = null): Task
    {
        $redis->update(['status' => RedisUser::STATUS_REMOVING]);

        return $this->queue($redis->site, $redis, 'Remove Redis from '.$redis->site->domain, 'scripts.redis.remove', 'redis-remove', $user);
    }

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $meta
     */
    private function queue(Site $site, RedisUser $redis, string $name, string $view, string $kind, ?User $user, array $meta = []): Task
    {
        return Task::queue(
            server: $site->server,
            name: $name,
            script: Script::render($view, [...SiteScripts::base($site), ...SiteScripts::redisValues($site, $redis)]),
            onFinish: RedisTaskFinished::class,
            meta: ['kind' => $kind, 'site_id' => $site->id, 'redis_user_id' => $redis->id, ...$meta],
            timeout: 300,
            user: $user,
        );
    }
}
