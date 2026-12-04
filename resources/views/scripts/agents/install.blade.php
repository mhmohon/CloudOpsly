@include('scripts.partials.prelude')
@include('scripts.runtimes.partials.node')
@include('scripts.agents.partials.env')
# Installs {!! $label->value !!} from npm and sets it up to run as its own user.
# Running it again installs the newest release and rewrites the key and settings.
export NEEDRESTART_MODE=a
export NEEDRESTART_SUSPEND=1
APT=(apt-get -y -q -o DPkg::Lock::Timeout=600 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)

step "Installing Node.js for the agents"
command -v git >/dev/null 2>&1 || "${APT[@]}" install git
install_node "$NODE_MAJOR"
chmod 755 "$AGENTS_ROOT" "$AGENTS_ROOT/node"

step "Installing {!! $label->value !!}"
mkdir -p "$AGENTS_ROOT/npm"
# npm 11.16 and newer run a package's install scripts only when allowed by name; older
# versions ignore the setting.
env PATH="$AGENTS_ROOT/node/$NODE_MAJOR/bin:$PATH" HOME=/root \
    npm install --global --prefix "$AGENTS_ROOT/npm" --no-audit --no-fund --loglevel=error \
    --allow-scripts={{ $package }} {{ $package }}@latest
if [ ! -x "$AGENT_BIN" ]; then
    echo "npm finished, but $AGENT_BIN is missing."
    exit 1
fi
chmod -R a+rX "$AGENTS_ROOT/npm"

step "Creating the agent's user"
if ! id "$AGENT_USER" >/dev/null 2>&1; then
    useradd --create-home --shell /bin/bash "$AGENT_USER"
    echo "Created the user $AGENT_USER."
fi
chmod 750 "$AGENT_HOME"
install -d -m 700 -o "$AGENT_USER" -g "$AGENT_USER" "$AGENT_HOME/.panel" "$AGENT_HOME/workspace"
@if ($sudo)
printf '%s ALL=(ALL) NOPASSWD:ALL\n' "$AGENT_USER" > "/etc/sudoers.d/$AGENT_USER.panel-tmp"
chmod 440 "/etc/sudoers.d/$AGENT_USER.panel-tmp"
visudo -cqf "/etc/sudoers.d/$AGENT_USER.panel-tmp"
mv "/etc/sudoers.d/$AGENT_USER.panel-tmp" "/etc/sudoers.d/$AGENT_USER"
echo "$AGENT_USER may run commands as root with sudo."
@else
rm -f "/etc/sudoers.d/$AGENT_USER"
echo "$AGENT_USER has no sudo rights."
@endif

step "Saving the API key"
API_KEY={{ $apiKey }}
(
    umask 077
    {
@foreach ($keyVariables as $variable)
        printf '%s=%s\n' {{ $variable }} "$API_KEY"
@endforeach
@if ($agent->value === 'openclaw')
        printf 'OPENCLAW_GATEWAY_TOKEN=%s\n' {{ $gatewayToken }}
        printf 'OPENCLAW_SERVICE_REPAIR_POLICY=external\n'
@endif
    } > "$AGENT_HOME/.panel/agent.env"
)
chown "$AGENT_USER:$AGENT_USER" "$AGENT_HOME/.panel/agent.env"
chmod 600 "$AGENT_HOME/.panel/agent.env"
echo "Saved in $AGENT_HOME/.panel/agent.env, readable only by $AGENT_USER."
@if ($agent->value === 'codex')
# Codex works inside a git repository.
[ -d "$AGENT_HOME/workspace/.git" ] || run_agent git init -q .
@endif

@if ($agent->value === 'openclaw')
step "Setting up OpenClaw"
# --reset clears an earlier install's settings and keys, so installing again with another
# provider also switches the default model to it. The workspace is kept. It refuses while
# the gateway runs, and the next step starts the gateway again.
systemctl stop openclaw-gateway 2>/dev/null || true
run_agent openclaw onboard --non-interactive --accept-risk --mode local \
    --reset --reset-scope config+creds+sessions \
@if ($provider->value === 'anthropic')
    --anthropic-api-key "$API_KEY" --secret-input-mode plaintext \
@else
    --auth-choice openai-api-key --secret-input-mode ref \
@endif
    --gateway-port {{ $port }} --gateway-bind loopback \
    --gateway-auth token --gateway-token-ref-env OPENCLAW_GATEWAY_TOKEN \
    --workspace "$AGENT_HOME/workspace" \
    --no-install-daemon --skip-channels --skip-skills --skip-health < /dev/null

step "Starting the OpenClaw gateway"
# A system service with a User= line: it starts at boot without anyone logged in.
cat > /etc/systemd/system/openclaw-gateway.service <<UNIT
[Unit]
Description=OpenClaw gateway (installed by the panel)
After=network-online.target
Wants=network-online.target

[Service]
User=$AGENT_USER
Group=$AGENT_USER
WorkingDirectory=$AGENT_HOME
Environment=HOME=$AGENT_HOME
Environment=PATH=$AGENT_PATH
EnvironmentFile=$AGENT_HOME/.panel/agent.env
ExecStart=$AGENT_BIN gateway --port {!! $port->value !!}
Restart=always
RestartSec=5
RestartPreventExitStatus=78

[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable openclaw-gateway.service >/dev/null 2>&1
systemctl restart openclaw-gateway.service
gateway_listening() {
    [ -n "$(ss -ltnH 'sport = :{!! $port->value !!}' 2>/dev/null || true)" ]
}
for _ in $(seq 1 45); do
    gateway_listening && break
    sleep 2
done
if ! gateway_listening; then
    echo "The gateway did not start listening on 127.0.0.1:{!! $port->value !!}. Its last log lines:"
    journalctl -u openclaw-gateway.service -n 40 --no-pager || true
    exit 1
fi
echo "The gateway is listening on 127.0.0.1:{!! $port->value !!}."
@endif

step "Checking {!! $label->value !!}"
version="$(run_agent "$AGENT_BIN" --version 2>/dev/null | head -n 1 | grep -oE '[0-9]+(\.[0-9]+)+' | head -n 1 || true)"
echo "{!! $label->value !!} ${version:-(version unknown)} is installed for $AGENT_USER."
echo "::fact:: agent_version=${version}"
