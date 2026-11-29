@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
@include('scripts.sites.partials.nginx')
OLD_DOMAIN={{ $oldDomain }}
# Moves the site from $OLD_DOMAIN to $DOMAIN. The site's folder keeps its name.

step "Pointing Nginx at the new domain"
write_nginx
if [ "$OLD_DOMAIN" != "$DOMAIN" ]; then
    rm -f "/etc/nginx/sites-enabled/$OLD_DOMAIN" "/etc/nginx/sites-available/$OLD_DOMAIN"
    nginx -t
    systemctl reload nginx
fi
echo "Nginx now answers for {!! $nginx['serverNames'] !!}."

@if ($type->value === 'laravel')
step "Updating APP_URL"
if [ -f "$SITE_ROOT/shared/.env" ]; then
    set_env "$SITE_ROOT/shared/.env" APP_URL "http://$DOMAIN"
    if [ -d "$SITE_ROOT/current" ]; then
        (cd "$SITE_ROOT/current" && as_site php artisan optimize)
    fi
    echo "APP_URL is http://$DOMAIN. It changes to https once SSL is issued."
fi
@elseif ($type->value === 'wordpress')
step "Updating WordPress links"
as_site wp --path="$SITE_ROOT/public" search-replace "//$OLD_DOMAIN" "//$DOMAIN" --all-tables-with-prefix --skip-columns=guid --report-changed-only
as_site wp --path="$SITE_ROOT/public" option update home "http://$DOMAIN" --quiet
as_site wp --path="$SITE_ROOT/public" option update siteurl "http://$DOMAIN" --quiet
as_site wp --path="$SITE_ROOT/public" cache flush --quiet || true
@endif
@include('scripts.sites.partials.reload')

step "Removing the old certificate"
if [ -d "/etc/letsencrypt/live/$OLD_DOMAIN" ] && [ "$OLD_DOMAIN" != "$DOMAIN" ]; then
    certbot delete --cert-name "$OLD_DOMAIN" --non-interactive || echo "Could not remove the certificate for $OLD_DOMAIN."
else
    echo "There was no certificate for $OLD_DOMAIN."
fi

step "Checking the site"
wait_for_site {{ $healthAttempts }} || echo "Check the site after its DNS is set up."
echo "::fact:: domain=$DOMAIN"
echo "The site now answers at http://$DOMAIN"
