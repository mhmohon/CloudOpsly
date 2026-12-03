step "Turning off debug mode"
wpq config set WP_DEBUG false --raw --quiet
wpq config set WP_DEBUG_LOG false --raw --quiet
wpq config set WP_DEBUG_DISPLAY false --raw --quiet
echo "Debug mode is off."
