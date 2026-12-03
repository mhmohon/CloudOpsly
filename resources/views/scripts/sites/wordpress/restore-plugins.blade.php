step "Turning plugins back on"
saved=$(wpq option get panel_safe_mode_plugins --format=json 2>/dev/null || true)
if [ -z "$saved" ] || [ "$saved" = "null" ]; then
    echo "Safe mode is not on, so there is nothing to turn back on."
else
    mapfile -t names < <(printf '%s' "$saved" | as_site php -r 'foreach (json_decode(stream_get_contents(STDIN), true) ?: [] as $n) { echo $n, PHP_EOL; }')
    if [ "${#names[@]}" -gt 0 ]; then
        wpq plugin activate "${names[@]}" || echo "::warn:: Some plugins could not be turned on."
    fi
    wpq option delete panel_safe_mode_plugins
fi
