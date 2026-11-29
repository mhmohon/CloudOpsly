@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# Switches the site back to a release that is still on the server. Nothing is rebuilt.

TARGET="$SITE_ROOT/releases/"{{ $release }}
PREVIOUS_RELEASE=$(readlink "$SITE_ROOT/current" 2>/dev/null || true)

step "Switching releases"
if [ ! -d "$TARGET" ]; then
    echo "Release {!! $release->value !!} is no longer on the server."
    exit 1
fi
ln -sfn "$TARGET" "$SITE_ROOT/current.panel-tmp"
mv -Tf "$SITE_ROOT/current.panel-tmp" "$SITE_ROOT/current"
@include('scripts.sites.partials.reload')
echo "::fact:: release={!! $release->value !!}"
echo "::fact:: commit=$(git -C "$TARGET" rev-parse HEAD 2>/dev/null || true)"
echo "Now serving {!! $release->value !!}."

step "Checking the site"
if ! wait_for_site {{ $healthAttempts }}; then
    if [ -n "$PREVIOUS_RELEASE" ] && [ -d "$PREVIOUS_RELEASE" ]; then
        ln -sfn "$PREVIOUS_RELEASE" "$SITE_ROOT/current.panel-tmp"
        mv -Tf "$SITE_ROOT/current.panel-tmp" "$SITE_ROOT/current"
@include('scripts.sites.partials.reload')
        echo "::fact:: release=$(basename "$PREVIOUS_RELEASE")"
        echo "Switched back to $(basename "$PREVIOUS_RELEASE")."
    fi
    exit 1
fi
