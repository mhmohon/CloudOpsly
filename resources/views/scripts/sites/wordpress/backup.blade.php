step "Backing up the database"
mkdir -p "$WP_BACKUPS"
chown "$SITE_USER:$SITE_USER" "$WP_BACKUPS"
chmod 700 "$WP_BACKUPS"
backup_file="$WP_BACKUPS/db-$(date -u +%Y%m%d-%H%M%S).sql"
wpq db export "$backup_file" --quiet
gzip -f "$backup_file"
echo "Saved $backup_file.gz ($(du -h "$backup_file.gz" | cut -f1))."
# Keep the newest five.
ls -1t "$WP_BACKUPS"/db-*.sql.gz 2>/dev/null | tail -n +6 | xargs -r rm -f
