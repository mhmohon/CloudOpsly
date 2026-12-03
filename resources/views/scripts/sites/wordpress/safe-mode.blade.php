step "Turning off all plugins"
saved=$(wpq option get panel_safe_mode_plugins --format=json 2>/dev/null || true)
if [ -n "$saved" ] && [ "$saved" != "null" ]; then
    echo "Safe mode is already on; the plugins it turned off are still remembered."
else
    active=$(wpq plugin list --status=active --field=name --format=json)
    wpq option update panel_safe_mode_plugins "$active" --format=json --autoload=no
fi
wpq plugin deactivate --all
