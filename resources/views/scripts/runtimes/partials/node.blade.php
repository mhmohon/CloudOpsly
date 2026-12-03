# Node.js versions live side by side, each in its own folder from nodejs.org:
# {!! $nodeRoot->value !!}/<major>. The default one is linked into /usr/local/bin. Servers set
# up before this have one version from NodeSource in /usr/bin, which still counts.
NODE_ROOT={!! $nodeRoot->value !!}

# The folder holding a major version's node, npm and npx, or nothing when it isn't installed.
node_dir() {
    if [ -x "$NODE_ROOT/$1/bin/node" ]; then
        echo "$NODE_ROOT/$1/bin"
    elif [ -x /usr/bin/node ] && [ "$(/usr/bin/node -v 2>/dev/null | sed -E 's/^v([0-9]+).*/\1/')" = "$1" ]; then
        echo /usr/bin
    fi
}

# Download the newest release of a major version, check it against the published
# checksums, and unpack it into its folder.
install_node() {
    local major="$1" arch file version base sums expected dir="$NODE_ROOT/$1"
    case "$(uname -m)" in
        x86_64) arch=x64 ;;
        aarch64 | arm64) arch=arm64 ;;
        *) echo "Node.js isn't published for $(uname -m) processors."; exit 1 ;;
    esac
    command -v xz >/dev/null 2>&1 || "${APT[@]}" install xz-utils
    base="https://nodejs.org/dist/latest-v${major}.x"
    if ! sums="$(curl -fsSL "$base/SHASUMS256.txt")"; then
        echo "Could not reach nodejs.org for Node.js $major."
        exit 1
    fi
    file="$(printf '%s\n' "$sums" | awk -v arch="$arch" '$2 ~ ("^node-v[0-9.]+-linux-" arch "\\.tar\\.xz$") { print $2; exit }')"
    if [ -z "$file" ]; then
        echo "nodejs.org has no Node.js $major release for linux-$arch."
        exit 1
    fi
    version="$(echo "$file" | sed -E 's/^node-v([0-9.]+)-.*/\1/')"
    if [ -x "$dir/bin/node" ] && [ "$("$dir/bin/node" -v)" = "v$version" ]; then
        echo "Node.js $version is already installed."
        return 0
    fi
    echo "Downloading Node.js $version..."
    curl -fsSL "$base/$file" -o "/tmp/$file"
    expected="$(printf '%s\n' "$sums" | awk -v f="$file" '$2 == f { print $1 }')"
    if [ "$(sha256sum "/tmp/$file" | cut -d' ' -f1)" != "$expected" ]; then
        rm -f "/tmp/$file"
        echo "The download's checksum did not match nodejs.org's. Not installing it."
        exit 1
    fi
    rm -rf "$dir.panel-tmp"
    mkdir -p "$dir.panel-tmp"
    tar -xJf "/tmp/$file" -C "$dir.panel-tmp" --strip-components=1 --no-same-owner
    rm -f "/tmp/$file"
    rm -rf "$dir"
    mv "$dir.panel-tmp" "$dir"
    echo "Node.js $("$dir/bin/node" -v), npm $("$dir/bin/npm" -v 2>/dev/null) in $dir"
}

# Point node, npm and npx in /usr/local/bin at a major version.
link_default_node() {
    local bin
    bin="$(node_dir "$1")"
    if [ -z "$bin" ]; then
        echo "Node.js $1 isn't installed."
        exit 1
    fi
    for tool in node npm npx corepack; do
        if [ -e "$bin/$tool" ]; then
            ln -sfn "$bin/$tool" "/usr/local/bin/$tool"
        elif [ -L "/usr/local/bin/$tool" ]; then
            rm -f "/usr/local/bin/$tool"
        fi
    done
    echo "The node command now runs Node.js $(/usr/local/bin/node -v)."
}
