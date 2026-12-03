step "Updating WordPress"
wpq core update
wpq core update-db
echo "WordPress is at $(wpq core version)."
