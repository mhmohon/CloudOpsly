@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')

@if ($enabled)
step "Turning the scheduler on"
cat > /etc/cron.d/panel-$SITE_USER <<PANEL_CRON
# Managed by the panel: the Laravel scheduler for $DOMAIN.
PATH=$SITE_PATH
* * * * * $SITE_USER cd $SITE_ROOT/current && php artisan schedule:run >> /dev/null 2>&1
PANEL_CRON
chmod 644 /etc/cron.d/panel-$SITE_USER
echo "schedule:run now runs every minute as $SITE_USER."
@else
step "Turning the scheduler off"
rm -f /etc/cron.d/panel-$SITE_USER
echo "The scheduler is off."
@endif
