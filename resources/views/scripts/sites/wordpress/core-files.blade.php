step "Checking WordPress core files"
if wpq core verify-checksums; then
    echo "Core files match WordPress.org. Nothing to restore."
else
    version=$(wpq core version)
    echo "Downloading WordPress $version again. wp-content and wp-config.php are kept."
    wpq core download --version="$version" --skip-content --force --quiet
    wpq core verify-checksums || echo "::warn:: Extra files are still in the core folders; they were left in place."
fi
