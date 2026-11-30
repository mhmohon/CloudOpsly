{{-- Makes a live site pick up changed Redis settings: config cache, PHP, app service and daemons. --}}
if [ -e "$SITE_ROOT/current" ] || [ -f "$SITE_ROOT/public/wp-config.php" ]; then
@if ($type->value === 'laravel')
(cd "$SITE_ROOT/current" && as_site php artisan optimize)
@endif
@include('scripts.sites.partials.reload')
echo "The site is using the new settings."
else
echo "No release is live yet. The settings are used by the first deploy."
fi
