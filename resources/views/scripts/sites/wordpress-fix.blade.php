@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# One-click WordPress fixes, run in the order the panel chose. wp-cli skips plugins and
# themes wherever it can, so a plugin that crashes the site cannot stop the repair.
WP_PATH="$SITE_ROOT/public"
WP_BACKUPS="$SITE_HOME/.panel-wp-backups"
wpq() { as_site wp --path="$WP_PATH" --skip-plugins --skip-themes "$@"; }

if [ ! -f "$WP_PATH/wp-load.php" ]; then
    echo "$WP_PATH has no WordPress in it."
    exit 1
fi

@foreach ($actions as $action)
@include('scripts.sites.wordpress.'.$action['key']->value, ['plugin' => $action['plugin']])

@endforeach
@if (! in_array('health-check', array_map(fn ($a) => $a['key']->value, $actions), true))
step "Checking the site"
if ! wait_for_site 5; then
    echo "::warn:: The home page still does not answer properly. Run a health check, or look at the logs."
fi
@endif
