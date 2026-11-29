{{-- A theme or plugin kept in GitHub, copied into the WordPress install. No release folders. --}}
TARGET_DIR="$SITE_ROOT/public/wp-content/{!! $wordpressTarget['folder'] !!}/{!! $wordpressTarget['name'] !!}"
CHECKOUT="$SITE_HOME/.panel-checkout"

step "Fetching the code"
@if ($token)
export GIT_CONFIG_COUNT=1
export GIT_CONFIG_KEY_0=http.https://github.com/.extraheader
GIT_CONFIG_VALUE_0="AUTHORIZATION: basic $(printf 'x-access-token:%s' {{ $token }} | base64 -w0)"
export GIT_CONFIG_VALUE_0
@endif
clone_branch https://github.com/{!! $repository->value !!}.git {{ $branch }} "$CHECKOUT"
unset GIT_CONFIG_COUNT GIT_CONFIG_KEY_0 GIT_CONFIG_VALUE_0
echo "::fact:: commit=$(git -C "$CHECKOUT" rev-parse HEAD)"
echo "::fact:: commit_message=$(git -C "$CHECKOUT" log -1 --format=%s)"
echo "::fact:: commit_author=$(git -C "$CHECKOUT" log -1 --format=%an)"
chown -R "$SITE_USER:$SITE_USER" "$CHECKOUT"

step "Running the deploy script"
cat > "$CHECKOUT/.panel-deploy.sh" <<'PANEL_DEPLOY_SCRIPT'
set -e
{!! $deployScript !!}
PANEL_DEPLOY_SCRIPT
chown "$SITE_USER:$SITE_USER" "$CHECKOUT/.panel-deploy.sh"
(cd "$CHECKOUT" && as_site env CI=true bash -o pipefail .panel-deploy.sh)

step "Going live"
mkdir -p "$TARGET_DIR"
rsync -a --delete --exclude .git --exclude .panel-deploy.sh "$CHECKOUT/" "$TARGET_DIR/"
chown -R "$SITE_USER:$SITE_USER" "$TARGET_DIR"
rm -rf "$CHECKOUT"
systemctl reload php{{ $phpVersion }}-fpm
echo "Copied into wp-content/{!! $wordpressTarget['folder'] !!}/{!! $wordpressTarget['name'] !!}."

step "Checking the site"
wait_for_site 5
