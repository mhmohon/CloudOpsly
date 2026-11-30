WP_PATH="$SITE_ROOT/public"

if step "Installing WordPress"; then
if as_site wp --path="$WP_PATH" core is-installed 2>/dev/null; then
    echo "WordPress is already installed."
else
    if [ ! -f "$WP_PATH/wp-load.php" ]; then
        as_site wp --path="$WP_PATH" core download --quiet
    fi
    if [ ! -f "$WP_PATH/wp-config.php" ]; then
        # The password is read from standard input, so it never appears in a process list.
        printf '%s' {{ $database['password'] }} | as_site wp --path="$WP_PATH" config create \
            --dbname={{ $database['name'] }} --dbuser={{ $database['username'] }} --dbhost=127.0.0.1 \
            --prompt=dbpass --skip-check --quiet
    fi
    printf '%s' {{ $wordpress['password'] }} | as_site wp --path="$WP_PATH" core install \
        --url="http://$DOMAIN" --title={{ $wordpress['title'] }} \
        --admin_user={{ $wordpress['user'] }} --admin_email={{ $wordpress['email'] }} \
        --prompt=admin_password --skip-email --quiet
    as_site wp --path="$WP_PATH" config set FS_METHOD direct --quiet
    echo "WordPress $(as_site wp --path="$WP_PATH" core version) is installed."
fi
@if ($redis)
@include('scripts.redis.partials.site-set')
@endif
chmod 640 "$WP_PATH/wp-config.php"
setfacl -b "$WP_PATH/wp-config.php" 2>/dev/null || true
fi

if step "Checking the site"; then
wait_for_site 5
fi
