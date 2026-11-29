# Write the site's Nginx config: HTTPS when a certificate exists, plain HTTP otherwise.
write_nginx() {
    if [ -f /etc/letsencrypt/live/{!! $nginx['certName'] !!}/fullchain.pem ]; then
        cat > /etc/nginx/sites-available/$DOMAIN <<'PANEL_NGINX_SSL'
@include('scripts.sites.partials.nginx-server', [...$nginx, 'ssl' => true])
PANEL_NGINX_SSL
        echo "Nginx: HTTPS with a redirect from HTTP."
    else
        cat > /etc/nginx/sites-available/$DOMAIN <<'PANEL_NGINX_PLAIN'
@include('scripts.sites.partials.nginx-server', [...$nginx, 'ssl' => false])
PANEL_NGINX_PLAIN
        echo "Nginx: HTTP only (no certificate yet)."
    fi
    ln -sf /etc/nginx/sites-available/$DOMAIN /etc/nginx/sites-enabled/$DOMAIN
    nginx -t
    systemctl reload nginx
}
