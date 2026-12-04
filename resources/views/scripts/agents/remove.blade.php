@include('scripts.partials.prelude')
@include('scripts.agents.partials.env')
# Removes {!! $label->value !!}: its service, its user with everything in its home folder,
# its sudo rule and its npm package.

step "Removing {!! $label->value !!}"
@if ($agent->value === 'openclaw')
if [ -f /etc/systemd/system/openclaw-gateway.service ]; then
    systemctl disable --now openclaw-gateway.service >/dev/null 2>&1 || true
    rm -f /etc/systemd/system/openclaw-gateway.service
    systemctl daemon-reload
    echo "Stopped and removed the OpenClaw gateway service."
fi
@endif
if id "$AGENT_USER" >/dev/null 2>&1; then
    pkill -KILL -u "$AGENT_USER" 2>/dev/null || true
    sleep 1
    userdel --remove "$AGENT_USER" 2>/dev/null || userdel "$AGENT_USER"
    rm -rf "${AGENT_HOME:?}"
    echo "Removed the user $AGENT_USER and its home folder."
fi
rm -f "/etc/sudoers.d/$AGENT_USER"
@if ($last)
rm -rf "${AGENTS_ROOT:?}"
echo "No other agents are left: removed $AGENTS_ROOT with its Node.js."
@else
if [ -x "$AGENTS_ROOT/node/$NODE_MAJOR/bin/npm" ]; then
    env PATH="$AGENTS_ROOT/node/$NODE_MAJOR/bin:$PATH" HOME=/root \
        npm uninstall --global --prefix "$AGENTS_ROOT/npm" --loglevel=error {{ $package }} || true
    echo "Removed the npm package {!! $package->value !!}."
fi
@endif
