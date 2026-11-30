{{--
    Removes the site's Redis user and empties its two databases. With $optional (deleting
    the whole site), a Redis that is down or gone is reported and the script carries on.
--}}
@include('scripts.redis.partials.admin')
if [ -s "$REDIS_ADMIN_FILE" ] && command -v redis-cli >/dev/null 2>&1; then
    if panel_redis >/dev/null <<'PANEL_REDIS' && panel_redis {!! $redis['database']->value !!} <<< 'FLUSHDB' >/dev/null && panel_redis {!! $redis['cacheDatabase']->value !!} <<< 'FLUSHDB' >/dev/null; then
ACL DELUSER {!! $redis['username']->value !!}
ACL SAVE
PANEL_REDIS
        echo "Removed Redis user {!! $redis['username']->value !!} and emptied databases {!! $redis['database']->value !!} and {!! $redis['cacheDatabase']->value !!}."
    else
        echo "Could not remove Redis user {!! $redis['username']->value !!}. Is Redis running?"
@if (empty($optional))
        exit 1
@endif
    fi
else
    echo "Redis users are not turned on here, so there is no Redis user to remove."
fi
