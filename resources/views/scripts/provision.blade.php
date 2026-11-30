@include('scripts.partials.prelude')
# Provisions a fresh Ubuntu 22.04 or 24.04 server. Safe to run again: every step
# checks what is already in place, so a retry quickly passes finished steps.

export NEEDRESTART_MODE=a
export NEEDRESTART_SUSPEND=1
export COMPOSER_ALLOW_SUPERUSER=1
APT=(apt-get -y -q -o DPkg::Lock::Timeout=600 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)

@if ($fresh)
# Chosen when the server already had software on it: remove it with its data first,
# so what follows installs onto a clean system.
@include('scripts.partials.remove-software', ['others' => true])

@endif
step "Preparing the system"
if command -v cloud-init >/dev/null 2>&1; then
    echo "Waiting for first-boot setup (cloud-init) to finish..."
    timeout 600 cloud-init status --wait >/dev/null 2>&1 || true
fi
"${APT[@]}" update
"${APT[@]}" upgrade
"${APT[@]}" install curl ca-certificates gnupg software-properties-common lsb-release \
    unzip zip git acl rsync jq cron ufw fail2ban unattended-upgrades
timedatectl set-timezone UTC 2>/dev/null || ln -sf /usr/share/zoneinfo/UTC /etc/localtime
systemctl enable --now cron >/dev/null

step "Adding swap"
memory_mb=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)
if [ -n "$(swapon --noheadings 2>/dev/null)" ]; then
    echo "Swap is already enabled."
elif [ "$memory_mb" -ge 3500 ]; then
    echo "${memory_mb} MB of memory; no swap needed."
else
    if [ ! -f /swapfile ]; then
        fallocate -l 2G /swapfile 2>/dev/null || dd if=/dev/zero of=/swapfile bs=1M count=2048 status=none
        chmod 600 /swapfile
        mkswap /swapfile >/dev/null
    fi
    if swapon /swapfile 2>/dev/null; then
        grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
        echo 'vm.swappiness=10' > /etc/sysctl.d/60-panel-swap.conf
        sysctl -q -p /etc/sysctl.d/60-panel-swap.conf || true
        echo "Added a 2 GB swap file."
    else
        rm -f /swapfile
        echo "This machine does not allow swap (common in containers). Continuing without it."
    fi
fi

step "Configuring the firewall"
ufw allow {{ $sshPort }}/tcp >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443/tcp >/dev/null
ufw --force enable
ufw status verbose
systemctl enable --now fail2ban >/dev/null
echo "fail2ban is watching SSH logins."

step "Enabling automatic security updates"
cat > /etc/apt/apt.conf.d/20auto-upgrades <<'CONF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
CONF
echo "Security updates will install daily."

step "Installing Nginx"
"${APT[@]}" install nginx
rm -f /etc/nginx/sites-enabled/default
# Hide the Nginx version. Ubuntu's nginx.conf already has a server_tokens line
# (commented out on 22.04 and 24.04, set to "build" on 26.04), so set it there.
if grep -qE '^\s*#?\s*server_tokens\s' /etc/nginx/nginx.conf; then
    sed -i -E 's/^(\s*)#?\s*server_tokens\s+[^;]*;.*/\1server_tokens off;/' /etc/nginx/nginx.conf
    tokens=""
else
    tokens="server_tokens off;"
fi
printf '# Managed by the panel.\n%s\nclient_max_body_size 128m;\n' "$tokens" > /etc/nginx/conf.d/00-panel.conf
cat > /etc/nginx/sites-available/000-catch-all <<'CONF'
# Managed by the panel. Requests for unknown domains are dropped.
server {
    listen 80 default_server;
    listen [::]:80 default_server;
    server_name _;
    return 444;
}
CONF
ln -sf /etc/nginx/sites-available/000-catch-all /etc/nginx/sites-enabled/000-catch-all
nginx -t
systemctl enable nginx >/dev/null
systemctl reload-or-restart nginx

@if (count($php) > 0)
step "Installing PHP"
. /etc/os-release
if grep -rqsE "ondrej/php|packages\.sury\.org/php" /etc/apt/sources.list /etc/apt/sources.list.d/; then
    echo "The PHP package repository is already set up."
elif [ "$VERSION_CODENAME" = jammy ] || [ "$VERSION_CODENAME" = noble ]; then
    add-apt-repository -y ppa:ondrej/php
else
    # Newer Ubuntu releases are not in the Launchpad PPA yet; the same maintainer
    # publishes them at packages.sury.org.
    echo "Using packages.sury.org for PHP on Ubuntu $VERSION_ID ($VERSION_CODENAME)."
    curl -fsSL https://packages.sury.org/debsuryorg-archive-keyring.deb -o /tmp/debsuryorg-archive-keyring.deb
    dpkg -i /tmp/debsuryorg-archive-keyring.deb
    rm -f /tmp/debsuryorg-archive-keyring.deb
    echo "deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ $VERSION_CODENAME main" > /etc/apt/sources.list.d/php-sury.list
fi
"${APT[@]}" update
PHP_VERSIONS=()
@foreach ($php as $version)
PHP_VERSIONS+=({{ $version }})
@endforeach
for v in "${PHP_VERSIONS[@]}"; do
    if ! apt-cache show "php$v-fpm" >/dev/null 2>&1; then
        echo "PHP $v is not available for this Ubuntu release."
        exit 1
    fi
    packages=()
    for ext in fpm cli common mysql pgsql sqlite3 redis curl gd mbstring xml zip bcmath intl readline soap imagick opcache; do
        if apt-cache show "php$v-$ext" >/dev/null 2>&1; then packages+=("php$v-$ext"); fi
    done
    echo "Installing PHP $v..."
    "${APT[@]}" install "${packages[@]}"
    cat > "/etc/php/$v/fpm/conf.d/99-panel.ini" <<'INI'
; Managed by the panel.
memory_limit = 256M
upload_max_filesize = 128M
post_max_size = 128M
max_execution_time = 60
expose_php = Off
INI
    cp "/etc/php/$v/fpm/conf.d/99-panel.ini" "/etc/php/$v/cli/conf.d/99-panel.ini"
    sed -i 's/^max_execution_time = 60$/max_execution_time = 0/' "/etc/php/$v/cli/conf.d/99-panel.ini"
    systemctl enable "php$v-fpm" >/dev/null
    systemctl restart "php$v-fpm"
done
update-alternatives --set php /usr/bin/php{{ $defaultPhp }}
php -r 'echo "Default PHP: ", PHP_VERSION, PHP_EOL;'

step "Installing Composer"
if command -v composer >/dev/null 2>&1; then
    composer self-update --no-interaction --quiet || echo "Could not update Composer; keeping the installed version."
else
    expected="$(curl -fsSL https://composer.github.io/installer.sig)"
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    actual="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
    if [ "$expected" != "$actual" ]; then
        rm -f /tmp/composer-setup.php
        echo "The Composer installer's checksum did not match. Not installing it."
        exit 1
    fi
    php /tmp/composer-setup.php --quiet --install-dir=/usr/local/bin --filename=composer
    rm -f /tmp/composer-setup.php
fi
composer --version --no-interaction

step "Installing WP-CLI"
curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /tmp/wp-cli.phar
expected="$(curl -fsSL https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar.sha512)"
if [ "$(sha512sum /tmp/wp-cli.phar | cut -d' ' -f1)" != "$expected" ]; then
    rm -f /tmp/wp-cli.phar
    echo "WP-CLI's checksum did not match. Not installing it."
    exit 1
fi
install -m 0755 /tmp/wp-cli.phar /usr/local/bin/wp
rm -f /tmp/wp-cli.phar
wp --info --allow-root | grep -i "wp-cli version"
@endif

@if ($node)
step "Installing Node.js"
NODE_MAJOR={{ $nodeMajor }}
if ! grep -qs "node_${NODE_MAJOR}.x" /etc/apt/sources.list.d/nodesource.list; then
    install -d -m 0755 /etc/apt/keyrings
    curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key | gpg --dearmor --yes -o /etc/apt/keyrings/nodesource.gpg
    echo "deb [signed-by=/etc/apt/keyrings/nodesource.gpg] https://deb.nodesource.com/node_${NODE_MAJOR}.x nodistro main" > /etc/apt/sources.list.d/nodesource.list
    "${APT[@]}" update
fi
"${APT[@]}" install nodejs
echo "Node.js $(node -v), npm $(npm -v)"
@endif

@if ($mysql)
step "Installing MySQL"
"${APT[@]}" install mysql-server
systemctl enable --now mysql >/dev/null
echo "MySQL $(mysql -NBe 'SELECT VERSION()') is listening on $(mysql -NBe "SHOW VARIABLES LIKE 'bind_address'" | cut -f2)"
@endif

@if ($postgresql)
step "Installing PostgreSQL"
"${APT[@]}" install postgresql
systemctl enable --now postgresql >/dev/null
(cd /tmp && sudo -u postgres psql -tAc "SELECT 'PostgreSQL ' || current_setting('server_version') || ' is listening on ' || current_setting('listen_addresses')")
@endif

@if ($redis)
step "Installing Redis"
"${APT[@]}" install redis-server
systemctl enable --now redis-server >/dev/null
redis-cli ping
@endif

step "Installing Certbot and Supervisor"
"${APT[@]}" install certbot python3-certbot-nginx supervisor
systemctl enable --now supervisor >/dev/null
certbot --version

step "Checking services"
services=(nginx fail2ban cron supervisor)
@foreach ($php as $version)
services+=(php{{ $version }}-fpm)
@endforeach
@if ($mysql)
services+=(mysql)
@endif
@if ($postgresql)
services+=(postgresql)
@endif
@if ($redis)
services+=(redis-server)
@endif
stopped=0
for service in "${services[@]}"; do
    if systemctl is-active --quiet "$service"; then
        echo "Running: $service"
    else
        echo "Not running: $service"
        stopped=1
    fi
done
if [ "$stopped" -ne 0 ]; then
    echo "Some services are not running. Their logs: journalctl -u <service>"
    exit 1
fi

. /etc/os-release
echo "::fact:: os_name=${PRETTY_NAME}"
echo "::fact:: nginx=$(nginx -v 2>&1 | sed -E 's|.*/([0-9.]+).*|\1|')"
@foreach ($php as $version)
echo "::fact:: php.{!! $version->value !!}=$(php{{ $version }} -r 'echo PHP_VERSION;')"
@endforeach
@if (count($php) > 0)
echo "::fact:: composer=$(composer --version --no-interaction 2>/dev/null | awk '{ print $3 }')"
@endif
@if ($node)
echo "::fact:: node=$(node -v | sed 's/^v//')"
@endif
@if ($mysql)
echo "::fact:: mysql=$(mysql -NBe 'SELECT VERSION()' | cut -d- -f1)"
@endif
@if ($postgresql)
echo "::fact:: postgresql=$(cd /tmp && sudo -u postgres psql -tAc 'SHOW server_version' | cut -d' ' -f1)"
@endif
@if ($redis)
echo "::fact:: redis=$(redis-server -v | sed -E 's/.* v=([0-9.]+).*/\1/')"
@endif
echo "::fact:: certbot=$(certbot --version 2>&1 | awk '{ print $2 }')"
echo "The server is ready."
