@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# Removes everything the panel set up for this site. Safe to run again.

step "Stopping the site"
rm -f /etc/nginx/sites-enabled/$DOMAIN /etc/nginx/sites-available/$DOMAIN
nginx -t && systemctl reload nginx
if [ -f /etc/systemd/system/site-$SITE_USER.service ]; then
    systemctl disable --now "site-$SITE_USER" >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/site-$SITE_USER.service
    systemctl daemon-reload
fi
if ls /etc/supervisor/conf.d/$SITE_USER-daemon-*.conf >/dev/null 2>&1; then
    rm -f /etc/supervisor/conf.d/$SITE_USER-daemon-*.conf
    supervisorctl reread >/dev/null
    supervisorctl update
fi
rm -f /etc/cron.d/panel-$SITE_USER
for pool in /etc/php/*/fpm/pool.d/$SITE_USER.conf; do
    [ -f "$pool" ] || continue
    version=$(echo "$pool" | cut -d/ -f4)
    rm -f "$pool"
    systemctl reload "php$version-fpm"
done
echo "Nginx, PHP, app service, daemons and scheduler entries are removed."

step "Removing the certificate"
if [ -d /etc/letsencrypt/live/{!! $certName !!} ]; then
    certbot delete --cert-name {!! $certName !!} --non-interactive
else
    echo "No certificate."
fi

@if ($database)
step "Deleting the database"
@include('scripts.databases.partials.drop', $database)
@endif

@if ($redis)
step "Removing the Redis user"
@include('scripts.redis.partials.drop', ['optional' => true])
@endif

step "Removing log files"
# Nginx keeps a site's logs outside its folder, and rotation adds numbered and gzipped copies.
@foreach ($logNames as $logName)
rm -f /var/log/nginx/{!! $logName->value !!}.access.log* /var/log/nginx/{!! $logName->value !!}.error.log*
@endforeach
echo "Removed the Nginx logs."

step "Deleting files and the site user"
if id -u "$SITE_USER" >/dev/null 2>&1; then
    pkill -u "$SITE_USER" || true
    sleep 1
    userdel --remove "$SITE_USER" 2>/dev/null || userdel "$SITE_USER"
fi
rm -rf "${SITE_HOME:?}"
echo "Removed $SITE_HOME and user $SITE_USER."
