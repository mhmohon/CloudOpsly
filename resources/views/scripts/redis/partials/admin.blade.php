{{-- The panel's own Redis login. Its password is made on the server and never leaves it. --}}
REDIS_ACL_FILE=/etc/redis/users.acl
REDIS_ADMIN_FILE=/etc/redis/panel-admin.pass

# Run Redis commands as the panel, one per line from standard input, so no password
# appears in a process list. The optional argument is the database to run them in.
# Fails on any error reply, which redis-cli would otherwise only print.
panel_redis() {
    local db="${1:-0}" out
    if ! out=$(REDISCLI_AUTH="$(cat "$REDIS_ADMIN_FILE")" redis-cli --user panel --no-auth-warning -n "$db" 2>&1); then
        printf '%s\n' "$out"
        return 1
    fi
    if printf '%s\n' "$out" | grep -qE '^(\(error\) )?(ERR|WRONGPASS|NOPERM|NOAUTH|LOADING|READONLY)'; then
        printf '%s\n' "$out"
        return 1
    fi
    printf '%s\n' "$out"
}
