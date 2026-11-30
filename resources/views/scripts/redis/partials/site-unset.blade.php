{{-- Takes the site's Redis settings out of its .env or wp-config.php. --}}
@if ($type->value === 'wordpress')
WP_PATH="$SITE_ROOT/public"
if [ -f "$WP_PATH/wp-config.php" ]; then
@foreach ($redisWordPress as $name => $constant)
as_site wp --path="$WP_PATH" config delete {{ $name }} --quiet 2>/dev/null || true
@endforeach
echo "Removed the Redis settings from wp-config.php."
fi
@else
ENV_FILE="$SITE_ROOT/shared/.env"
if [ -f "$ENV_FILE" ]; then
@foreach ($redisEnv as $key => $value)
@if (! in_array($key, ['CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER', 'REDIS_HOST', 'REDIS_PORT'], true))
unset_env "$ENV_FILE" {{ $key }}
@endif
@endforeach
@if ($type->value === 'laravel')
# Laravel's own defaults since version 11. Older apps may need their cache, jobs and sessions tables.
for key in CACHE_STORE CACHE_DRIVER QUEUE_CONNECTION SESSION_DRIVER; do
    if grep -q "^$key=redis\$" "$ENV_FILE"; then
        set_env "$ENV_FILE" "$key" database
        echo "$key is now database."
    fi
done
@endif
chown "$SITE_USER:$SITE_USER" "$ENV_FILE"
echo "Removed the Redis settings from the site's .env."
fi
@endif
