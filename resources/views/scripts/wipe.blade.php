@include('scripts.partials.prelude')
# Removes what the panel set up on this server, in the parts chosen: its sites, its
# databases, or everything, including the software provisioning installed, its package
# sources, swap file and firewall rules, and last the panel's own SSH key. Safe to run
# again after a failure: each step skips what is already gone.

export NEEDRESTART_MODE=a
export NEEDRESTART_SUSPEND=1
APT=(apt-get -y -q -o DPkg::Lock::Timeout=600)

@if ($removeSites)
step "Stopping and removing sites"
for unit in /etc/systemd/system/site-*.service; do
    [ -f "$unit" ] || continue
    systemctl disable --now "$(basename "$unit")" >/dev/null 2>&1 || true
    rm -f "$unit"
done
systemctl daemon-reload
rm -f /etc/supervisor/conf.d/*-daemon-*.conf /etc/cron.d/panel-*
if command -v supervisorctl >/dev/null 2>&1; then
    supervisorctl reread >/dev/null 2>&1 || true
    supervisorctl update >/dev/null 2>&1 || true
fi
@foreach ($sites as $site)
@foreach ($site['domains'] as $domain)
rm -f /etc/nginx/sites-enabled/{{ $domain }} /etc/nginx/sites-available/{{ $domain }} \
    /var/log/nginx/{{ $domain }}.access.log* /var/log/nginx/{{ $domain }}.error.log*
@endforeach
@if ($site['cert'])
if command -v certbot >/dev/null 2>&1 && [ -d /etc/letsencrypt/live/{{ $site['cert'] }} ]; then
    certbot delete --cert-name {{ $site['cert'] }} --non-interactive >/dev/null 2>&1 || true
fi
@endif
@if ($site['user'])
rm -f /etc/php/*/fpm/pool.d/{{ $site['user'] }}.conf
# Only an ordinary user (uid 1000 or more) is removed, never a system account.
if id -u {{ $site['user'] }} >/dev/null 2>&1 && [ "$(id -u {{ $site['user'] }})" -ge 1000 ]; then
    pkill -u {{ $site['user'] }} || true
    sleep 1
    userdel --remove {{ $site['user'] }} 2>/dev/null || userdel {{ $site['user'] }} || true
    echo "Removed the site user {!! $site['user']->value !!} and its files."
fi
rm -rf "/home/"{{ $site['user'] }}
@endif
@if ($site['redis'] && ! $removeSoftware)
@include('scripts.redis.partials.drop', ['redis' => $site['redis'], 'optional' => true])
@endif
@endforeach
@unless ($removeSoftware)
# The software stays, so it is reloaded without the removed sites.
if command -v nginx >/dev/null 2>&1; then
    nginx -t >/dev/null 2>&1 && systemctl reload nginx
fi
for fpm in /etc/php/*/fpm; do
    [ -d "$fpm" ] || continue
    systemctl reload "php$(echo "$fpm" | cut -d/ -f4)-fpm" >/dev/null 2>&1 || true
done
@endunless
echo "Sites, their files, certificates, background processes and scheduled jobs are removed."
@endif

@if ($removeDatabases && ! $removeSoftware)
step "Deleting the databases"
@forelse ($databases as $database)
@if ($database['engine']->value === 'mysql')
if command -v mysql >/dev/null 2>&1; then
@else
if command -v psql >/dev/null 2>&1; then
@endif
@include('scripts.databases.partials.drop', $database)
fi
@empty
echo "The panel has no databases on this server."
@endforelse
@endif

@if ($removeSoftware)
# Exact names of installed packages matching a pattern, so nothing else is touched.
installed_packages() {
    dpkg-query -W -f='${Package} ${db:Status-Status}\n' 2>/dev/null \
        | awk '$2 == "installed" || $2 == "config-files" { print $1 }' \
        | grep -E "$1" || true
}

purge_packages() {
    local packages="$1"
    if [ -z "$packages" ]; then
        return 0
    fi
    echo "Removing: $(echo $packages)"
    # shellcheck disable=SC2086
    "${APT[@]}" purge $packages
}

step "Removing databases and their data"
for service in mysql postgresql redis-server; do
    systemctl stop "$service" >/dev/null 2>&1 || true
done
# Uninstalled first, while their own files are still there for the uninstall scripts.
purge_packages "$(installed_packages '^(mysql-.+|postgresql(-.+)?|redis-server|redis-tools)$')"
rm -rf /var/lib/mysql /var/lib/mysql-files /var/lib/mysql-keyring /var/log/mysql /etc/mysql \
    /var/lib/postgresql /var/log/postgresql /etc/postgresql /etc/postgresql-common \
    /var/lib/redis /var/log/redis /etc/redis
echo "MySQL, PostgreSQL and Redis are uninstalled and their data is deleted."

step "Uninstalling software"
purge_packages "$(installed_packages '^(nginx|nginx-.+|libnginx-mod-.+|php[0-9.]*(-.+)?|php-.+|nodejs|certbot|python3-certbot(-.+)?|supervisor|fail2ban|debsuryorg-archive-keyring)$')"
"${APT[@]}" autoremove --purge
rm -f /usr/local/bin/composer /usr/local/bin/wp
rm -rf /etc/nginx /var/log/nginx /etc/php /var/lib/php /var/log/php*-fpm.log* \
    /etc/letsencrypt /var/lib/letsencrypt /var/log/letsencrypt \
    /etc/supervisor /var/log/supervisor /etc/fail2ban /var/lib/fail2ban \
    /root/.composer /root/.config/composer /root/.cache/composer /root/.wp-cli /root/.npm
echo "Nginx, PHP, Composer, WP-CLI, Node.js, Certbot, Supervisor and fail2ban are uninstalled."

step "Removing package sources"
rm -f /etc/apt/sources.list.d/nodesource.list /etc/apt/keyrings/nodesource.gpg \
    /etc/apt/sources.list.d/php-sury.list \
    /etc/apt/sources.list.d/ondrej-ubuntu-php-* /etc/apt/trusted.gpg.d/ondrej-ubuntu-php*
"${APT[@]}" update >/dev/null
echo "The PHP and Node.js package sources are removed."

step "Removing swap and firewall rules"
# The panel only adds a swap file when there was none, and marks it with this file.
if [ -f /etc/sysctl.d/60-panel-swap.conf ]; then
    swapoff /swapfile 2>/dev/null || true
    rm -f /swapfile /etc/sysctl.d/60-panel-swap.conf
    sed -i '\#^/swapfile #d' /etc/fstab
    sysctl -q vm.swappiness=60 || true
    echo "Removed the panel's swap file."
else
    echo "There is no swap file from the panel."
fi
if command -v ufw >/dev/null 2>&1; then
    ufw --force reset >/dev/null
    rm -f /etc/ufw/*.rules.[0-9]*
    echo "The firewall's rules are cleared and it is off, as on a fresh Ubuntu."
fi

step "Removing the panel's access"
userdel panelreader >/dev/null 2>&1 || true
rm -rf /root/.panel
LOGIN_HOME=$(getent passwd {{ $sshUser }} | cut -d: -f6)
if [ -n "$LOGIN_HOME" ] && [ -f "$LOGIN_HOME/.ssh/authorized_keys" ]; then
    f="$LOGIN_HOME/.ssh/authorized_keys"
    grep -vF -- {{ $keyMaterial }} "$f" > "$f.panel-tmp" || true
    cat "$f.panel-tmp" > "$f"
    rm -f "$f.panel-tmp"
fi
rm -rf "$LOGIN_HOME/.panel"
echo "The panel's SSH key is removed, so the panel can no longer log in."
echo "Your own SSH keys and the system's other settings are kept."
@endif
