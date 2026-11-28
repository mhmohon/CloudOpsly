@include('scripts.partials.prelude')

step "Checking operating system"
. /etc/os-release
echo "System: ${PRETTY_NAME}"
echo "Kernel: $(uname -r)"
echo "Architecture: $(uname -m)"

step "Checking access"
echo "Running as: $(id -un) (uid $(id -u))"
if [ "$(id -u)" -ne 0 ]; then
    echo "The panel needs root, or a user with passwordless sudo."
    exit 1
fi

step "Checking resources"
echo "CPU cores: $(nproc)"
free -m | awk '/^Mem:/ { print "Memory: " $2 " MB total, " $7 " MB available" }'
df -Pm / | awk 'NR == 2 { print "Disk (/): " $2 " MB total, " $4 " MB free" }'
echo "Uptime: $(uptime -p 2>/dev/null || uptime)"
