if step "Issuing an SSL certificate"; then
if certbot certonly --webroot -w "$SITE_ROOT/acme" \
@foreach ($nginx['domains'] as $name)
    -d {!! $name->value !!} \
@endforeach
    --cert-name {!! $nginx['certName'] !!} \
@if ($sslEmail)
    --non-interactive --agree-tos --email {{ $sslEmail }} \
@else
    --non-interactive --agree-tos --register-unsafely-without-email \
@endif
    --keep-until-expiring --deploy-hook "systemctl reload nginx"; then
    write_nginx
@if ($type->value === 'wordpress')
    as_site wp --path="$SITE_ROOT/public" option update home "https://$DOMAIN" --quiet
    as_site wp --path="$SITE_ROOT/public" option update siteurl "https://$DOMAIN" --quiet
@elseif ($type->value === 'laravel')
    if [ -f "$SITE_ROOT/shared/.env" ]; then
        set_env "$SITE_ROOT/shared/.env" APP_URL "https://$DOMAIN"
        if [ -d "$SITE_ROOT/current" ]; then
            (cd "$SITE_ROOT/current" && as_site php artisan optimize >/dev/null)
        fi
        echo "APP_URL is now https://$DOMAIN."
    fi
@endif
    echo "::fact:: ssl=issued"
    echo "HTTPS is on. The certificate renews automatically."
else
    echo "::fact:: ssl=failed"
    echo "::warn:: SSL could not be issued"
    echo "Could not issue a certificate. Check that the domain's DNS points to this server, then use Issue SSL."
@if (! $optional)
    exit 1
@endif
fi
fi
