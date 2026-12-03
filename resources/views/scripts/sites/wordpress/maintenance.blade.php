step "Ending maintenance mode"
if [ -f "$WP_PATH/.maintenance" ]; then
    rm -f "$WP_PATH/.maintenance"
    echo "Removed .maintenance. Visitors see the site again."
else
    echo "The site is not in maintenance mode."
fi
