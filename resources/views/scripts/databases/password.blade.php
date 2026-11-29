@include('scripts.partials.prelude')
@if ($site)
@include('scripts.sites.partials.vars', $site)
@endif

step "Changing the password"
@if ($engine->value === 'mysql')
mysql <<'PANEL_SQL'
ALTER USER '{!! $username->value !!}'@'localhost' IDENTIFIED BY '{!! $password->value !!}';
ALTER USER '{!! $username->value !!}'@'127.0.0.1' IDENTIFIED BY '{!! $password->value !!}';
FLUSH PRIVILEGES;
PANEL_SQL
@else
(cd /tmp && sudo -u postgres psql -q -c "ALTER ROLE \"{!! $username->value !!}\" WITH PASSWORD '{!! $password->value !!}'")
@endif
echo "The password for {!! $username->value !!} has changed."

@if ($site)
step "Updating the site"
@if ($site['type']->value === 'wordpress')
as_site wp --path="$SITE_ROOT/public" config set DB_PASSWORD {{ $password }} --quiet
echo "Updated wp-config.php."
@else
set_env "$SITE_ROOT/shared/.env" DB_PASSWORD {{ $password }}
chown "$SITE_USER:$SITE_USER" "$SITE_ROOT/shared/.env"
if [ -d "$SITE_ROOT/current" ] && [ -f "$SITE_ROOT/current/artisan" ]; then
    (cd "$SITE_ROOT/current" && as_site php artisan optimize)
fi
echo "Updated DB_PASSWORD in the site's .env."
@endif
@endif
