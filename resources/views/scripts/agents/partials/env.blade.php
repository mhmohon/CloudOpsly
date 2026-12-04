# AI agents run as a Linux user of their own, each with its key in ~/.panel/agent.env and
# its work in ~/workspace. They share one Node.js and npm prefix under {!! $root->value !!},
# apart from the Node.js versions the sites use.
AGENTS_ROOT={!! $root->value !!}
NODE_MAJOR={{ $nodeMajor }}
AGENT_USER={{ $agentUser }}
AGENT_HOME="/home/$AGENT_USER"
AGENT_BIN="$AGENTS_ROOT/npm/bin/"{{ $bin }}
AGENT_PATH="$AGENTS_ROOT/npm/bin:$AGENTS_ROOT/node/$NODE_MAJOR/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"

# Run a command as the agent's user, in its workspace, with its key loaded and nothing
# else from this script's environment.
run_agent() {
    sudo -u "$AGENT_USER" -H env -i \
        PATH="$AGENT_PATH" HOME="$AGENT_HOME" USER="$AGENT_USER" LOGNAME="$AGENT_USER" \
        LANG=C.UTF-8 LC_ALL=C.UTF-8 TERM=dumb CI=true NO_COLOR=1 \
        bash -c 'set -a; . "$HOME/.panel/agent.env"; set +a; cd "$HOME/workspace"; exec "$@"' agent "$@"
}
