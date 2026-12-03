RELEASE={{ $release }}
RELEASE_DIR=$SITE_ROOT/releases/$RELEASE
REPOSITORY_URL=https://github.com/{!! $repository->value !!}.git
PREVIOUS_RELEASE=$(readlink "$SITE_ROOT/current" 2>/dev/null || true)
@if (isset($nodeVersion) && $nodeVersion !== null)
link_site_node
@endif
# On a retry, current may already point at this release. That is not one to switch back to.
if [ "$PREVIOUS_RELEASE" = "$RELEASE_DIR" ]; then
    PREVIOUS_RELEASE=""
fi

# A release that fails stays on the server, so a retry can continue from the step that
# failed instead of fetching and building again. What other failed runs left behind is
# removed here, so failed attempts never push good releases out of the rollback window.
@foreach ($staleReleases as $stale)
rm -rf "${SITE_ROOT:?}/releases/"{{ $stale }}
@endforeach

@if ($token)
# The token goes in through the environment, so it never appears in a process list
# or in the repository's saved configuration.
export GIT_CONFIG_COUNT=1
export GIT_CONFIG_KEY_0=http.https://github.com/.extraheader
GIT_CONFIG_VALUE_0="AUTHORIZATION: basic $(printf 'x-access-token:%s' {{ $token }} | base64 -w0)"
export GIT_CONFIG_VALUE_0
@endif

# Read one detail of the commit in the release folder. Git runs as the site user, who owns the folder.
release_commit() {
    as_site git -C "$RELEASE_DIR" log -1 --format="$1" 2>/dev/null || true
}

report_commit() {
    echo "::fact:: commit=$(release_commit %H)"
    echo "::fact:: commit_message=$(release_commit %s)"
    echo "::fact:: commit_author=$(release_commit %an)"
}

# A retry that continues after the fetch uses the code the failed run left in the release
# folder. That only holds while the code is still there and the branch has not moved on.
if [ -n "$PANEL_RESUME_FROM" ] && [ "$PANEL_RESUME_FROM" != "Fetching the code" ]; then
    kept_commit=$(release_commit %H)
    branch_commit=$(timeout 60 git ls-remote "$REPOSITORY_URL" refs/heads/{{ $branch }} 2>/dev/null | cut -f1 || true)
    if [ -z "$kept_commit" ]; then
        echo "The code from the last run is no longer on the server, so it is fetched again."
        PANEL_RESUME_FROM="Fetching the code"
    elif [ -z "$branch_commit" ]; then
        echo "Could not check the branch on GitHub, so the code is fetched again."
        PANEL_RESUME_FROM="Fetching the code"
    elif [ "$kept_commit" != "$branch_commit" ]; then
        echo "The branch has new commits since the last run, so the code is fetched again."
        PANEL_RESUME_FROM="Fetching the code"
    else
        echo "Using the code the last run fetched: $(release_commit '%h %s')"
        report_commit
    fi
fi

if step "Fetching the code"; then
    mkdir -p "$SITE_ROOT/releases"
    clone_branch "$REPOSITORY_URL" {{ $branch }} "$RELEASE_DIR"
@if (! empty($commit))
    # This deploy waited for the checks on one commit, so it ships that commit even if the branch moved on.
    if [ "$(git -C "$RELEASE_DIR" rev-parse HEAD)" != {{ $commit }} ]; then
        echo "The branch has moved on since the checked commit, so that commit is fetched."
        git -C "$RELEASE_DIR" fetch --quiet --depth 1 origin {{ $commit }}
        git -C "$RELEASE_DIR" checkout --quiet --detach FETCH_HEAD
    fi
@endif
    chown -R "$SITE_USER:$SITE_USER" "$RELEASE_DIR"
    report_commit
    echo "Fetched $(release_commit '%h %s')"
fi
unset GIT_CONFIG_COUNT GIT_CONFIG_KEY_0 GIT_CONFIG_VALUE_0

# Step bodies from here on are not indented, because the here-documents in them end at the start of a line.
if step "Linking shared files"; then
mkdir -p "$SITE_ROOT/shared"
@if ($type->value === 'laravel')
for dir in app/public framework/cache/data framework/sessions framework/views logs; do
    mkdir -p "$SITE_ROOT/shared/storage/$dir"
done
if [ ! -f "$SITE_ROOT/shared/.panel-storage-seeded" ] && [ -d "$RELEASE_DIR/storage" ]; then
    cp -an "$RELEASE_DIR/storage/." "$SITE_ROOT/shared/storage/"
    touch "$SITE_ROOT/shared/.panel-storage-seeded"
fi
rm -rf "$RELEASE_DIR/storage"
ln -s "$SITE_ROOT/shared/storage" "$RELEASE_DIR/storage"
# Apps on SQLite keep their database here, outside the release folders.
touch "$SITE_ROOT/shared/database.sqlite"
# Nginx serves files under storage/app/public through the public/storage link.
setfacl -m u:www-data:x "$SITE_ROOT/shared/storage" "$SITE_ROOT/shared/storage/app"
setfacl -R -m u:www-data:rX,d:u:www-data:rX "$SITE_ROOT/shared/storage/app/public"
@endif
# Sites set up before the panel marked its folders are claimed on their next deploy.
[ -f "$SITE_MARKER" ] || claim_site
@if ($envDefaults !== null)
if [ ! -s "$SITE_ROOT/shared/.env" ]; then
    if [ -f "$RELEASE_DIR/.env.example" ]; then
        cp "$RELEASE_DIR/.env.example" "$SITE_ROOT/shared/.env"
        echo "Created .env from .env.example."
    else
        touch "$SITE_ROOT/shared/.env"
        echo "Created an empty .env."
    fi
@foreach ($envDefaults as $key => $value)
    set_env "$SITE_ROOT/shared/.env" {{ $key }} {{ $value }}
@endforeach
fi
@endif
@if (! empty($envResync))
# Setup has just given the database user and Redis user their passwords, so an .env that was
# already there (an earlier attempt, or the app's own .env.example) gets the current settings.
@foreach ($envResync as $key => $value)
set_env "$SITE_ROOT/shared/.env" {{ $key }} {{ $value }}
@endforeach
@if (isset($envResync['CACHE_STORE']))
# Laravel 10 and older read CACHE_DRIVER instead of CACHE_STORE.
if grep -q '^CACHE_DRIVER=' "$SITE_ROOT/shared/.env"; then
    set_env "$SITE_ROOT/shared/.env" CACHE_DRIVER redis
fi
@endif
echo "The database and Redis settings in .env match the site's own."
@endif
if [ -f "$SITE_ROOT/shared/.env" ]; then
    ln -sfn "$SITE_ROOT/shared/.env" "$RELEASE_DIR/.env"
    chmod 640 "$SITE_ROOT/shared/.env"
    setfacl -b "$SITE_ROOT/shared/.env" 2>/dev/null || true
fi
chown -R "$SITE_USER:$SITE_USER" "$SITE_ROOT/shared"
chown -h "$SITE_USER:$SITE_USER" "$RELEASE_DIR/.env" 2>/dev/null || true
echo "Shared files are linked."
fi

if step "Running the deploy script"; then
cat > "$RELEASE_DIR/.panel-deploy.sh" <<'PANEL_DEPLOY_SCRIPT'
set -e
{!! $deployScript !!}
PANEL_DEPLOY_SCRIPT
chown "$SITE_USER:$SITE_USER" "$RELEASE_DIR/.panel-deploy.sh"
(cd "$RELEASE_DIR" && as_site env CI=true COMPOSER_NO_INTERACTION=1 bash -o pipefail .panel-deploy.sh)
rm -f "$RELEASE_DIR/.panel-deploy.sh"
@if ($type->value === 'laravel')
# Laravel Passport signs tokens with a key pair in storage/, which no repository contains.
# Without it every request that touches Passport fails with "Invalid key supplied".
# The keys are made once in the shared storage, so every later release uses the same ones.
if [ -d "$RELEASE_DIR/vendor/laravel/passport" ] \
    && [ ! -f "$SITE_ROOT/shared/storage/oauth-private.key" ] && [ ! -f "$SITE_ROOT/shared/storage/oauth-public.key" ] \
    && ! grep -qE '^PASSPORT_PRIVATE_KEY=.+' "$SITE_ROOT/shared/.env" 2>/dev/null; then
    (cd "$RELEASE_DIR" && as_site php artisan passport:keys --no-interaction)
fi
@endif
fi

if step "Going live"; then
ln -sfn "$RELEASE_DIR" "$SITE_ROOT/current.panel-tmp"
mv -Tf "$SITE_ROOT/current.panel-tmp" "$SITE_ROOT/current"
@include('scripts.sites.partials.reload')
echo "::fact:: release=$RELEASE"
echo "Now serving $RELEASE."
fi

if step "Checking the site"; then
if ! wait_for_site {{ $healthAttempts }}; then
    if [ -n "$PREVIOUS_RELEASE" ] && [ -d "$PREVIOUS_RELEASE" ]; then
        echo "Switching back to $(basename "$PREVIOUS_RELEASE")."
        ln -sfn "$PREVIOUS_RELEASE" "$SITE_ROOT/current.panel-tmp"
        mv -Tf "$SITE_ROOT/current.panel-tmp" "$SITE_ROOT/current"
@include('scripts.sites.partials.reload')
        echo "::fact:: release=$(basename "$PREVIOUS_RELEASE")"
        echo "::fact:: rolled_back=1"
    fi
    echo "The new release did not respond correctly."
@if ($type->value === 'node')
    echo "Recent app logs:"
    journalctl -u "site-$SITE_USER" -n 30 --no-pager || true
@endif
    exit 1
fi
fi

if step "Cleaning up old releases"; then
current_target=$(basename "$(readlink "$SITE_ROOT/current")")
ls -1 "$SITE_ROOT/releases" | sort | head -n -{{ $keepReleases }} | while read -r old; do
    if [ "$old" != "$current_target" ]; then
        rm -rf "${SITE_ROOT:?}/releases/$old"
        echo "Removed release $old."
    fi
done
echo "Keeping the last {!! $keepReleases->value !!} releases."
fi
