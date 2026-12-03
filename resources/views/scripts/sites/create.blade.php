@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
@include('scripts.sites.partials.nginx')
@include('scripts.partials.ssh-keys')
# Sets up a new site and deploys it for the first time. Safe to run again.
# Step bodies are not indented, because the here-documents in them end at the start of a line.

if step "Creating the site user"; then
if id -u "$SITE_USER" >/dev/null 2>&1; then
    echo "User $SITE_USER already exists."
else
    useradd --create-home --shell /bin/bash "$SITE_USER"
    echo "Created user $SITE_USER."
fi
chmod 750 "$SITE_HOME"
# Nginx may pass through the home folder to reach the site, nothing more.
setfacl -m u:www-data:x "$SITE_HOME"
mkdir -p "$SITE_ROOT/acme" "$SITE_ROOT/shared" "$SITE_BIN"
@if ($type->value === 'wordpress')
mkdir -p "$SITE_ROOT/public"
@else
mkdir -p "$SITE_ROOT/releases"
@endif
chown -R "$SITE_USER:$SITE_USER" "$SITE_HOME"
setfacl -R -m u:www-data:rX,d:u:www-data:rX "$SITE_ROOT"
setfacl -b "$SITE_ROOT/shared"
setfacl -m u:www-data:x "$SITE_ROOT/shared"
@if ($phpVersion)
ln -sfn /usr/bin/php{{ $phpVersion }} "$SITE_BIN/php"
@endif
@if ($nodeVersion)
link_site_node
@endif
grep -qs 'panel-bin' "$SITE_HOME/.profile" || echo 'export PATH="$HOME/.panel-bin:$PATH"' >> "$SITE_HOME/.profile"
claim_site
@if (count($sshKeys ?? []) > 0)
write_panel_keys "$SITE_USER"
@endif
echo "Site folder: $SITE_ROOT"
fi

@if ($database)
if step "Creating the database"; then
@include('scripts.databases.partials.create', $database)
fi
@endif

@if ($redis)
if step "Creating the Redis user"; then
@include('scripts.redis.partials.secure')
@include('scripts.redis.partials.user')
fi
@endif

@if ($phpVersion)
if step "Creating the PHP pool"; then
cat > /etc/php/{!! $phpVersion->value !!}/fpm/pool.d/$SITE_USER.conf <<PANEL_POOL
; Managed by the panel.
[$SITE_USER]
user = $SITE_USER
group = $SITE_USER
listen = {!! $nginx['phpSocket'] !!}
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 10
pm.process_idle_timeout = 30s
pm.max_requests = 500
php_admin_value[upload_tmp_dir] = $SITE_HOME/.panel-tmp
php_admin_value[session.save_path] = $SITE_HOME/.panel-tmp
PANEL_POOL
mkdir -p "$SITE_HOME/.panel-tmp"
chown "$SITE_USER:$SITE_USER" "$SITE_HOME/.panel-tmp"
chmod 700 "$SITE_HOME/.panel-tmp"
php-fpm{{ $phpVersion }} -t 2>&1 | tail -n 1
systemctl reload php{{ $phpVersion }}-fpm
echo "PHP {!! $phpVersion->value !!} pool runs as $SITE_USER."
fi
@endif

@if ($type->value === 'node')
if step "Creating the app service"; then
cat > /etc/systemd/system/site-$SITE_USER.service <<PANEL_UNIT
# Managed by the panel.
[Unit]
Description=Node.js app for $DOMAIN
After=network.target

[Service]
Type=simple
User=$SITE_USER
WorkingDirectory=$SITE_ROOT/current
Environment=NODE_ENV=production
Environment=PORT={!! $nginx['nodePort'] !!}
Environment=HOST=127.0.0.1
EnvironmentFile=-$SITE_ROOT/shared/.env
@if ($nodeVersion)
Environment=PATH=$SITE_PATH
ExecStart=$SITE_BIN/npm start
@else
ExecStart=/usr/bin/npm start
@endif
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
PANEL_UNIT
systemctl daemon-reload
systemctl enable "site-$SITE_USER" >/dev/null 2>&1
echo "The app will listen on 127.0.0.1:{!! $nginx['nodePort'] !!}."
fi
@endif

if step "Configuring Nginx"; then
write_nginx
fi

@if ($type->value === 'wordpress')
@include('scripts.sites.partials.wordpress')
@else
@include('scripts.sites.partials.release')
@endif

@if ($issueSsl)
@include('scripts.sites.partials.ssl', ['optional' => true])
@endif

echo "The site is ready: $DOMAIN"
