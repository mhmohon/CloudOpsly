@include('scripts.partials.prelude')
@include('scripts.runtimes.partials.node')
# Installs or removes one Node.js version, or makes it the one the node command runs.
export NEEDRESTART_MODE=a
export NEEDRESTART_SUSPEND=1
APT=(apt-get -y -q -o DPkg::Lock::Timeout=600 -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)
NODE_MAJOR={{ $version }}

@if ($action->value === 'install')
step "Installing Node.js {!! $version->value !!}"
install_node "$NODE_MAJOR"
if [ ! -x /usr/local/bin/node ] && [ ! -x /usr/bin/node ]; then
    # The first Node.js on the server becomes the default.
    link_default_node "$NODE_MAJOR"
fi
@elseif ($action->value === 'remove')
step "Removing Node.js {!! $version->value !!}"
bin="$(node_dir "$NODE_MAJOR")"
current=""
for link in /usr/local/bin/node /usr/bin/node; do
    if [ -x "$link" ]; then current="$(readlink -f "$link")"; break; fi
done
if [ -z "$bin" ]; then
    echo "Node.js $NODE_MAJOR isn't installed."
elif [ "$current" = "$(readlink -f "$bin/node")" ]; then
    echo "Node.js $NODE_MAJOR is what the node command runs. Make another version the default first."
    exit 1
elif [ "$bin" = /usr/bin ]; then
    # Installed from NodeSource when the server was set up.
    "${APT[@]}" purge nodejs
    rm -f /etc/apt/sources.list.d/nodesource.list /etc/apt/keyrings/nodesource.gpg
    echo "Node.js $NODE_MAJOR and its NodeSource package source are removed."
else
    rm -rf "${NODE_ROOT:?}/$NODE_MAJOR"
    echo "Node.js $NODE_MAJOR is removed."
fi
@else
step "Making Node.js {!! $version->value !!} the default"
link_default_node "$NODE_MAJOR"
@endif

step "Listing the installed versions"
@include('scripts.runtimes.partials.inventory')
