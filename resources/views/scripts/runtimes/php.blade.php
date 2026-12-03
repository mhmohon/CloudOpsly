@include('scripts.partials.prelude')
@include('scripts.runtimes.partials.node')
# Installs or removes one PHP version, or makes it the one the php command runs.
export NEEDRESTART_MODE=a
export NEEDRESTART_SUSPEND=1
APT=(apt-get -y -q -o DPkg::Lock::Timeout=600 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)
PHP_VERSION={{ $version }}

@if ($action->value === 'install')
step "Adding the PHP package source"
@include('scripts.runtimes.partials.php-source')

step "Installing PHP {!! $version->value !!}"
# Installing a version can move the php command to it; the default stays as it was.
previous="$(readlink -f /usr/bin/php 2>/dev/null || true)"
@include('scripts.runtimes.partials.php-install')
if [ -n "$previous" ] && [ -x "$previous" ]; then
    update-alternatives --set php "$previous"
else
    # The first PHP on the server: Composer and WP-CLI run with it.
    update-alternatives --set php "/usr/bin/php$PHP_VERSION"
fi
@elseif ($action->value === 'remove')
step "Removing PHP {!! $version->value !!}"
if [ "$(readlink -f /usr/bin/php 2>/dev/null)" = "$(readlink -f "/usr/bin/php$PHP_VERSION")" ]; then
    echo "PHP $PHP_VERSION is what the php command runs. Make another version the default first."
    exit 1
fi
systemctl disable --now "php$PHP_VERSION-fpm" >/dev/null 2>&1 || true
packages="$(dpkg-query -W -f='${Package} ${Status}\n' "php$PHP_VERSION*" 2>/dev/null | awk '/install ok installed/ { print $1 }')"
if [ -n "$packages" ]; then
    # shellcheck disable=SC2086
    "${APT[@]}" purge $packages
    "${APT[@]}" autoremove --purge
fi
rm -rf "/etc/php/$PHP_VERSION" "/var/log/php$PHP_VERSION-fpm.log"*
echo "PHP $PHP_VERSION is removed."
@else
step "Making PHP {!! $version->value !!} the default"
if [ ! -x "/usr/bin/php$PHP_VERSION" ]; then
    echo "PHP $PHP_VERSION isn't installed."
    exit 1
fi
update-alternatives --set php "/usr/bin/php$PHP_VERSION"
for tool in phar phar.phar php-config phpize; do
    if [ -e "/usr/bin/$tool$PHP_VERSION" ]; then
        update-alternatives --set "$tool" "/usr/bin/$tool$PHP_VERSION" >/dev/null 2>&1 || true
    fi
done
php -r 'echo "The php command now runs PHP ", PHP_VERSION, ".", PHP_EOL;'
@endif

step "Listing the installed versions"
@include('scripts.runtimes.partials.inventory')
