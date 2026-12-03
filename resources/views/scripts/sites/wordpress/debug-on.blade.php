step "Turning on debug logging"
wpq config set WP_DEBUG true --raw --quiet
wpq config set WP_DEBUG_LOG true --raw --quiet
wpq config set WP_DEBUG_DISPLAY false --raw --quiet
echo "Errors go to wp-content/debug.log. Read it under Logs."
