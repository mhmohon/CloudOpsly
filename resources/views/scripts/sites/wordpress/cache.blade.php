step "Clearing caches"
wpq cache flush || echo "::warn:: The object cache could not be flushed."
wpq transient delete --all || true
# Plugins add permalink rules, so this one loads them. A crashing plugin only skips it.
if ! as_site wp --path="$WP_PATH" rewrite flush --hard 2>/dev/null; then
    echo "Permalinks were not rebuilt: a plugin stopped WordPress from loading."
fi
rm -rf "$WP_PATH/wp-content/cache/"* 2>/dev/null || true
@if ($phpVersion)
systemctl reload php{{ $phpVersion }}-fpm
echo "PHP OPcache was reset."
@endif
