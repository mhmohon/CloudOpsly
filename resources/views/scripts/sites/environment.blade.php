@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')

step "Saving the environment file"
ENV_FILE="$SITE_ROOT/shared/.env"
cat > "$ENV_FILE.panel-new" <<'{!! $terminator !!}'
{!! $contents !!}
{!! $terminator !!}
chown "$SITE_USER:$SITE_USER" "$ENV_FILE.panel-new"
chmod 640 "$ENV_FILE.panel-new"
mv -f "$ENV_FILE.panel-new" "$ENV_FILE"
echo "Saved $(grep -c '=' "$ENV_FILE" || true) settings."

# A site whose first setup failed has no release yet, so there is nothing to reload.
if [ ! -e "$SITE_ROOT/current" ]; then
    echo "No release is live yet. The settings are used by the next deploy."
    exit 0
fi

@if ($type->value === 'laravel' && $clearCaches)
step "Clearing the caches"
(cd "$SITE_ROOT/current" && as_site php artisan optimize:clear)
@endif
@if ($type->value === 'laravel' && $cacheConfig)
step "Caching the configuration"
(cd "$SITE_ROOT/current" && as_site php artisan config:cache)
@endif
@include('scripts.sites.partials.reload')
echo "The site is using the new settings."
