step "Fixing file ownership and permissions"
chown -R "$SITE_USER:$SITE_USER" "$WP_PATH"
find "$WP_PATH" -type d -exec chmod 755 {} +
find "$WP_PATH" -type f -exec chmod 644 {} +
# Nginx reads static files through an ACL, as at setup. wp-config.php stays private.
setfacl -R -m u:www-data:rX,d:u:www-data:rX "$WP_PATH"
chmod 640 "$WP_PATH/wp-config.php" 2>/dev/null || true
setfacl -b "$WP_PATH/wp-config.php" 2>/dev/null || true
echo "Folders are 755, files 644, wp-config.php 640, all owned by $SITE_USER."
