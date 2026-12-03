step "Checking WordPress core files"
if wpq core verify-checksums; then
    echo "Core files match WordPress.org."
else
    echo "::warn:: Some core files differ from WordPress.org. \"Restore core files\" downloads them again."
fi

step "Checking plugins"
wpq plugin list --fields=name,status,version,update
if ! wpq plugin verify-checksums --all --strict >/dev/null 2>&1; then
    echo "Some plugins could not be verified. Plugins not from WordPress.org cannot be, which is normal."
fi

step "Checking the database"
if wpq db check; then
    echo "Every table is fine."
else
    echo "::warn:: Some tables need repair. \"Repair the database\" fixes them."
fi

step "Checking file ownership"
foreign=$(find "$WP_PATH" ! -user "$SITE_USER" -print 2>/dev/null | head -n 1000 | wc -l)
if [ "$foreign" -gt 0 ]; then
    echo "::warn:: $foreign files are not owned by $SITE_USER. \"Fix file permissions\" gives them back."
else
    echo "Every file is owned by $SITE_USER."
fi

step "Checking the site"
if ! wait_for_site 3; then
    echo "::warn:: The home page does not answer properly."
    if [ -f "$WP_PATH/wp-content/debug.log" ]; then
        echo "Last errors in debug.log:"
        grep -a 'PHP Fatal error' "$WP_PATH/wp-content/debug.log" | tail -n 3 || true
    fi
fi
