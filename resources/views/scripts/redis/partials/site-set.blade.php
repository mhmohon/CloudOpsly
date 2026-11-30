{{-- Writes the site's Redis settings into its .env, or into wp-config.php for WordPress. --}}
@if ($type->value === 'wordpress')
WP_PATH="$SITE_ROOT/public"
if [ -f "$WP_PATH/wp-config.php" ]; then
@foreach ($redisWordPress as $name => $constant)
as_site wp --path="$WP_PATH" config set {{ $name }} {{ $constant['value'] }}{!! $constant['raw'] ? ' --raw' : '' !!} --quiet
@endforeach
echo "Wrote the Redis settings into wp-config.php. A Redis object cache plugin, such as Redis Object Cache, uses them."
else
echo "WordPress is not installed yet, so wp-config.php has no Redis settings."
fi
@else
ENV_FILE="$SITE_ROOT/shared/.env"
@foreach ($redisEnv as $key => $value)
set_env "$ENV_FILE" {{ $key }} {{ $value }}
@endforeach
@if ($type->value === 'laravel')
# Laravel 10 and older read CACHE_DRIVER instead of CACHE_STORE.
if grep -q '^CACHE_DRIVER=' "$ENV_FILE"; then
    set_env "$ENV_FILE" CACHE_DRIVER redis
fi
@endif
chown "$SITE_USER:$SITE_USER" "$ENV_FILE"
chmod 640 "$ENV_FILE"
echo "Wrote the Redis settings into the site's .env."
@endif
