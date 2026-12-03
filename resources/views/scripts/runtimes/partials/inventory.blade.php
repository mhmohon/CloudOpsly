# List every PHP and Node.js version on the server, and which ones the commands run,
# as facts the panel records.
for conf in /etc/php/*/fpm; do
    v="$(basename "$(dirname "$conf")")"
    if [ -x "/usr/sbin/php-fpm$v" ] && [ -x "/usr/bin/php$v" ]; then
        echo "::fact:: php.$v=$("/usr/bin/php$v" -r 'echo PHP_VERSION;' 2>/dev/null)"
    fi
done
if [ -x /usr/bin/php ]; then
    echo "::fact:: php_default=$(/usr/bin/php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' 2>/dev/null)"
fi
for bin in "$NODE_ROOT"/*/bin/node; do
    [ -x "$bin" ] || continue
    echo "::fact:: node.$(basename "$(dirname "$(dirname "$bin")")")=$("$bin" -v | sed 's/^v//')"
done
if [ -x /usr/bin/node ]; then
    v="$(/usr/bin/node -v | sed 's/^v//')"
    [ -x "$NODE_ROOT/${v%%.*}/bin/node" ] || echo "::fact:: node.${v%%.*}=$v"
fi
for bin in /usr/local/bin/node /usr/bin/node; do
    if [ -x "$bin" ]; then
        v="$("$bin" -v | sed 's/^v//')"
        echo "::fact:: node=$v"
        echo "::fact:: node_default=${v%%.*}"
        break
    fi
done
echo "::fact:: runtimes=listed"
