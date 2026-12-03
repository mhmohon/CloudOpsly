@include('scripts.sites.partials.vars')
# Reads a WordPress site's state for its page. Changes nothing. Each answer is one
# "::key:: value" line; wp-cli prints its JSON on one line. Plugins and themes are not
# loaded, so a plugin that breaks the site does not break this check too.
WP_PATH="$SITE_ROOT/public"
wpq() { as_site wp --path="$WP_PATH" --skip-plugins --skip-themes "$@" 2>/dev/null; }

if wpq core is-installed; then echo "::installed:: yes"; else echo "::installed:: no"; fi
echo "::version:: $(wpq core version || true)"
echo "::core_updates:: $(wpq core check-update --format=json || true)"
echo "::plugins:: $(wpq plugin list --format=json --fields=name,title,status,version,update,update_version || echo '[]')"
echo "::themes:: $(wpq theme list --format=json --fields=name,title,status,version,update,update_version || echo '[]')"
echo "::debug:: $(wpq config get WP_DEBUG || echo false)"
echo "::safe_mode:: $(wpq option get panel_safe_mode_plugins --format=json || echo null)"
if [ -f "$WP_PATH/.maintenance" ]; then echo "::maintenance:: yes"; else echo "::maintenance:: no"; fi
if [ -f "$WP_PATH/wp-content/object-cache.php" ]; then echo "::object_cache:: yes"; else echo "::object_cache:: no"; fi
echo "::foreign_files:: $(find "$WP_PATH" ! -user "$SITE_USER" -print 2>/dev/null | head -n 1000 | wc -l)"
echo "::http:: $(site_status)"
echo "::fatal:: $( { tail -c 200000 "$WP_PATH/wp-content/debug.log" 2>/dev/null; tail -c 200000 "/var/log/nginx/$DOMAIN.error.log" 2>/dev/null; } | grep -a 'PHP Fatal error' | tail -n 1 | cut -c1-800 || true)"
