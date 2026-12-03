{{--
    Uninstalls the web and database software and its data, package sources, the panel's
    swap file and firewall rules. Shared by the wipe and by a fresh setup, which also
    removes $others: Apache, Caddy and MariaDB, which the panel never installs.
    Needs APT and the needrestart exports from the including script.
--}}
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
for service in mysql mariadb postgresql redis-server; do
    systemctl stop "$service" >/dev/null 2>&1 || true
done
# Uninstalled first, while their own files are still there for the uninstall scripts.
purge_packages "$(installed_packages '^(mysql-.+|postgresql(-.+)?|redis-server|redis-tools{!! $others ? '|mariadb-.+' : '' !!})$')"
rm -rf /var/lib/mysql /var/lib/mysql-files /var/lib/mysql-keyring /var/log/mysql /etc/mysql \
    /var/lib/postgresql /var/log/postgresql /etc/postgresql /etc/postgresql-common \
    /var/lib/redis /var/log/redis /etc/redis
echo "MySQL, {{ $others ? 'MariaDB, ' : '' }}PostgreSQL and Redis are uninstalled and their data is deleted."
@if ($others)
for service in apache2 caddy; do
    systemctl stop "$service" >/dev/null 2>&1 || true
done
purge_packages "$(installed_packages '^(apache2(-.+)?|libapache2-.+|caddy)$')"
rm -rf /etc/apache2 /var/log/apache2 /etc/caddy /var/lib/caddy /var/log/caddy
echo "Apache and Caddy are uninstalled, so Nginx can take ports 80 and 443."
@endif

step "Uninstalling software"
purge_packages "$(installed_packages '^(nginx|nginx-.+|libnginx-mod-.+|php[0-9.]*(-.+)?|php-.+|nodejs|certbot|python3-certbot(-.+)?|supervisor|fail2ban|debsuryorg-archive-keyring)$')"
"${APT[@]}" autoremove --purge
rm -f /usr/local/bin/composer /usr/local/bin/wp
# Node.js versions the panel unpacked from nodejs.org, and the default's links.
for tool in node npm npx corepack; do
    case "$(readlink "/usr/local/bin/$tool" 2>/dev/null)" in /opt/panel/node/*) rm -f "/usr/local/bin/$tool" ;; esac
done
rm -rf /opt/panel/node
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

