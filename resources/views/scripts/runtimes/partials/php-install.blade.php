# Installs PHP "$PHP_VERSION" with FPM, the common extensions and the panel's settings.
if ! apt-cache show "php$PHP_VERSION-fpm" >/dev/null 2>&1; then
    echo "PHP $PHP_VERSION is not available for this Ubuntu release."
    exit 1
fi
packages=()
for ext in fpm cli common mysql pgsql sqlite3 redis curl gd mbstring xml zip bcmath intl readline soap imagick opcache; do
    if apt-cache show "php$PHP_VERSION-$ext" >/dev/null 2>&1; then packages+=("php$PHP_VERSION-$ext"); fi
done
echo "Installing PHP $PHP_VERSION..."
"${APT[@]}" install "${packages[@]}"
cat > "/etc/php/$PHP_VERSION/fpm/conf.d/99-panel.ini" <<'INI'
; Managed by the panel.
memory_limit = 256M
upload_max_filesize = 128M
post_max_size = 128M
max_execution_time = 60
expose_php = Off
INI
cp "/etc/php/$PHP_VERSION/fpm/conf.d/99-panel.ini" "/etc/php/$PHP_VERSION/cli/conf.d/99-panel.ini"
sed -i 's/^max_execution_time = 60$/max_execution_time = 0/' "/etc/php/$PHP_VERSION/cli/conf.d/99-panel.ini"
systemctl enable "php$PHP_VERSION-fpm" >/dev/null
systemctl restart "php$PHP_VERSION-fpm"
