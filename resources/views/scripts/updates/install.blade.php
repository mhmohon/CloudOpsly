@include('scripts.partials.prelude')
# Installs operating system updates. Config files the panel or an admin changed are kept.
# needrestart restarts the services that use updated libraries, without asking.
export NEEDRESTART_MODE=a
APT=(apt-get -y -q -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold)

# Another apt run (often Ubuntu's own daily update) holds the lock for a while.
wait_for_apt() {
    for _ in $(seq 1 60); do
        if ! fuser /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock >/dev/null 2>&1; then
            return 0
        fi
        echo "Waiting for another package installation to finish..."
        sleep 5
    done
    echo "Another package installation is still running after five minutes. Try again later."
    exit 1
}

step "Waiting for other package installs"
wait_for_apt

step "Downloading the package lists"
"${APT[@]}" update

@if ($mode->value === 'security')
step "Installing security updates"
if ! command -v unattended-upgrade >/dev/null 2>&1; then
    "${APT[@]}" install unattended-upgrades
fi
# Installs only what comes from the security pocket, the same as Ubuntu's daily run.
unattended-upgrade -v
@else
step "Installing all updates"
# --with-new-pkgs lets new kernels and other new dependencies come in, without removing anything.
"${APT[@]}" upgrade --with-new-pkgs
"${APT[@]}" autoremove --purge
@endif

step "Checking what is left"
if [ -x /usr/lib/update-notifier/update-motd-updates-available ]; then
    /usr/lib/update-notifier/update-motd-updates-available --force >/dev/null 2>&1 || true
fi
left=$(apt list --upgradable 2>/dev/null | grep -c / || true)
echo "::fact:: updates_left=$left"
if [ -f /var/run/reboot-required ]; then
    echo "::fact:: reboot_required=1"
    echo "A restart is needed to finish installing the updates."
    cat /var/run/reboot-required.pkgs 2>/dev/null | sort -u | sed 's/^/  needs it: /' || true
else
    echo "::fact:: reboot_required=0"
fi
echo "$left updates are still waiting."
