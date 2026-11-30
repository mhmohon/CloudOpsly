{{--
    Turns on Redis users the first time a site on this server gets Redis: the passwordless
    default user is switched off, the panel gets its own admin user, users are kept in an ACL
    file, and there are enough databases to give each site two. Safe to run again.
--}}
@include('scripts.redis.partials.admin')
REDIS_CONF=/etc/redis/redis.conf
if ! command -v redis-cli >/dev/null 2>&1 || [ ! -f "$REDIS_CONF" ]; then
    echo "Redis is not installed on this server. Install it from the server page first."
    exit 1
fi
if ! grep -q '^aclfile ' "$REDIS_CONF"; then
    if grep -qE '^(requirepass|user) ' "$REDIS_CONF"; then
        echo "Redis already has passwords set in $REDIS_CONF. Remove them, or move them into an ACL file, and try again."
        exit 1
    fi
    if [ ! -s "$REDIS_ADMIN_FILE" ]; then
        (umask 077 && openssl rand -hex 32 > "$REDIS_ADMIN_FILE")
    fi
    chown root:root "$REDIS_ADMIN_FILE"
    chmod 600 "$REDIS_ADMIN_FILE"
    admin_hash=$(printf '%s' "$(cat "$REDIS_ADMIN_FILE")" | sha256sum | cut -d' ' -f1)
    cp "$REDIS_CONF" "$REDIS_CONF.panel-backup"
    printf 'user default off resetchannels -@all\nuser panel on #%s ~* &* +@all\n' "$admin_hash" > "$REDIS_ACL_FILE"
    chown redis:redis "$REDIS_ACL_FILE"
    chmod 640 "$REDIS_ACL_FILE"
    if grep -q '^databases ' "$REDIS_CONF"; then
        sed -i 's/^databases .*/databases {!! $redisDatabases->value !!}/' "$REDIS_CONF"
    else
        echo 'databases {!! $redisDatabases->value !!}' >> "$REDIS_CONF"
    fi
    printf '\n# Added by the panel: every site has its own Redis user, kept in this file.\naclfile %s\n' "$REDIS_ACL_FILE" >> "$REDIS_CONF"
    if ! systemctl restart redis-server; then
        cp "$REDIS_CONF.panel-backup" "$REDIS_CONF"
        systemctl restart redis-server || true
        echo "Redis did not start with users turned on, so the change was undone."
        exit 1
    fi
    echo "Redis now requires a username and password. Connections without one are refused."
elif [ ! -s "$REDIS_ADMIN_FILE" ]; then
    echo "Redis on this server uses an ACL file the panel did not set up ($(grep '^aclfile ' "$REDIS_CONF")). The panel cannot manage its users."
    exit 1
else
    echo "Redis users are already turned on."
fi
for _ in $(seq 1 15); do
    if panel_redis <<< 'PING' >/dev/null 2>&1; then
        break
    fi
    sleep 1
done
panel_redis <<< 'PING' >/dev/null
