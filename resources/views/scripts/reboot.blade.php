@include('scripts.partials.prelude')
# Restarts the server. The restart is scheduled a few seconds ahead, so this script can
# finish and report back before the connection drops.

step "Scheduling the restart"
if command -v systemd-run >/dev/null 2>&1; then
    systemd-run --on-active={{ $delay }} --description="Restart requested from the panel" /bin/systemctl reboot >/dev/null
else
    nohup sh -c 'sleep {{ $delay }}; systemctl reboot' >/dev/null 2>&1 &
fi
echo "The server restarts in {!! $delay->value !!} seconds."
echo "Its sites are offline until it has started again, usually within a minute or two."
