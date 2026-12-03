SITE_USER={{ $user }}
SITE_KIND={{ $type ?? '' }}
DOMAIN={{ $domain }}
SITE_HOME=/home/$SITE_USER
SITE_DIR={{ $directory ?? $domain }}
SITE_ROOT=$SITE_HOME/$SITE_DIR
SITE_BIN=$SITE_HOME/.panel-bin
SITE_PATH="$SITE_BIN:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"
@if (isset($nodeVersion) && $nodeVersion !== null)

@include('scripts.runtimes.partials.node')
# The site's node, npm and npx are links to its own Node.js version, in front on its PATH.
link_site_node() {
    local bin
    bin="$(node_dir {{ $nodeVersion }})"
    if [ -z "$bin" ]; then
        echo "Node.js {!! $nodeVersion->value !!} isn't installed on this server. Install it from the server's Runtimes tab, or choose another version in the site's settings."
        exit 1
    fi
    mkdir -p "$SITE_BIN"
    for tool in node npm npx; do
        ln -sfn "$bin/$tool" "$SITE_BIN/$tool"
    done
}
@endif

# Which panel and site own this folder: "<panel id> site-<id> <panel address>". Setup and
# deploys write it; every site script stops when another panel's site is in the same place,
# so two panels managing one server cannot overwrite each other's site.
SITE_OWNER={{ $owner ?? '' }}
SITE_MARKER="$SITE_ROOT/.panel-site"
if [ -n "$SITE_OWNER" ] && [ -f "$SITE_MARKER" ]; then
    read -r marker_panel marker_site marker_address < "$SITE_MARKER" || true
    read -r owner_panel owner_site _ <<< "$SITE_OWNER"
    if [ "${marker_panel:-}" != "$owner_panel" ] || [ "${marker_site:-}" != "$owner_site" ]; then
        echo "$SITE_ROOT belongs to another site, set up by ${marker_address:-another panel}."
        echo "Two panels (or a site this panel no longer has) are using the same folder, database user and domain."
        echo "Manage this site from the panel that set it up, or remove it there first. Nothing was changed."
        exit 1
    fi
fi

# Record this panel and site as the folder's owner.
claim_site() {
    [ -n "$SITE_OWNER" ] || return 0
    printf '%s\n' "$SITE_OWNER" > "$SITE_MARKER"
    chmod 644 "$SITE_MARKER"
}

# Run a command as the site user, with the site's PHP first on PATH.
as_site() {
    sudo -u "$SITE_USER" -H env PATH="$SITE_PATH" HOME="$SITE_HOME" "$@"
}

# Set KEY=VALUE in an env file, replacing an existing line or appending one.
set_env() {
    local file="$1" key="$2" value="$3"
    touch "$file"
    if grep -q "^${key}=" "$file"; then
        KEY="$key" VALUE="$value" awk 'BEGIN { k = ENVIRON["KEY"]; v = ENVIRON["VALUE"] } index($0, k "=") == 1 { print k "=" v; next } { print }' "$file" > "$file.panel-tmp"
        cat "$file.panel-tmp" > "$file"
        rm -f "$file.panel-tmp"
    else
        printf '%s=%s\n' "$key" "$value" >> "$file"
    fi
}

# Remove KEY=... from an env file, when it is there.
unset_env() {
    local file="$1" key="$2"
    [ -f "$file" ] || return 0
    KEY="$key" awk 'BEGIN { k = ENVIRON["KEY"] } index($0, k "=") != 1 { print }' "$file" > "$file.panel-tmp"
    cat "$file.panel-tmp" > "$file"
    rm -f "$file.panel-tmp"
}

# Clone one branch of a repository into a folder, without its history.
#
# A download that is cut off cannot be continued, so it is started again, up to three
# times. The later attempts use HTTP/1.1, which gets through on some connections that
# drop HTTP/2 streams part-way. Progress is shown, since a large repository or a slow
# connection can take minutes.
clone_branch() {
    local url="$1" branch="$2" dir="$3" attempt version=HTTP/2 found=0

    # A branch that is not there, or a repository GitHub will not show, fails at once:
    # trying again would not change it.
    local probe
    probe=$(timeout 120 git ls-remote --exit-code "$url" "refs/heads/$branch" 2>&1 >/dev/null) || found=$?
    if [ "$found" = 2 ]; then
        echo "The repository has no branch named $branch."
        return 1
    fi
    if [ "$found" != 0 ] && printf '%s' "$probe" | grep -qiE 'permission denied|repository not found'; then
        echo "$probe"
        if [ -n "${GIT_SSH_COMMAND:-}" ]; then
            echo "GitHub did not accept the site's deploy key. Add it under the repository's Settings → Deploy keys (it is on the site's page in the panel), then retry."
        else
            echo "GitHub would not show this repository. Give the GitHub App access to it, then retry."
        fi
        return 1
    fi

    for attempt in 1 2 3; do
        if [ "$attempt" -gt 1 ]; then
            echo "The download did not finish. Trying again, attempt $attempt of 3."
            sleep 5
            version=HTTP/1.1
        fi
        rm -rf "$dir"
        if git -c http.version="$version" clone --progress --depth 1 --single-branch --branch "$branch" "$url" "$dir"; then
            return 0
        fi
    done

    echo "The code could not be fetched from GitHub after 3 attempts."
    return 1
}

# Request the site through Nginx on this server. Prints the HTTP status, 000 when nothing answered.
site_status() {
    curl -s -o /dev/null -w '%{http_code}' --max-time 15 --resolve "$DOMAIN:80:127.0.0.1" "http://$DOMAIN/" || true
}

# Succeed once the home page answers properly: 2xx, 3xx, or 401 for sites behind a login.
# Node.js apps may also answer 404, since API-only apps often have nothing at /.
wait_for_site() {
    local attempts="$1" code="000"
    for _ in $(seq 1 "$attempts"); do
        code=$(site_status)
        case "$code" in
            2??|3??|401) echo "The site answered with HTTP $code."; return 0 ;;
            404) if [ "${SITE_KIND:-}" = node ]; then echo "The app answered with HTTP 404 at /, which is fine for an API."; return 0; fi ;;
        esac
        sleep 2
    done
    echo "The home page answered with HTTP $code, so the release is not working."
    return 1
}
