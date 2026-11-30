@include('scripts.partials.prelude')
# Sets how the server installs security updates by itself, through unattended-upgrades.
# Only the panel's own file is written, so Ubuntu's defaults stay untouched beneath it.

step "Configuring automatic updates"
if ! command -v unattended-upgrade >/dev/null 2>&1; then
    apt-get -y -q install unattended-upgrades
fi

cat > /etc/apt/apt.conf.d/20auto-upgrades <<'PANEL_CONF'
APT::Periodic::Update-Package-Lists "{!! $enabled ? '1' : '0' !!}";
APT::Periodic::Unattended-Upgrade "{!! $enabled ? '1' : '0' !!}";
APT::Periodic::AutocleanInterval "7";
PANEL_CONF

cat > /etc/apt/apt.conf.d/52panel-unattended-upgrades <<'PANEL_CONF'
// Written by the panel. Changes made here are replaced the next time it is saved there.
Unattended-Upgrade::Automatic-Reboot "{!! $reboot ? 'true' : 'false' !!}";
Unattended-Upgrade::Automatic-Reboot-WithUsers "true";
Unattended-Upgrade::Automatic-Reboot-Time "{!! $rebootTime->value !!}";
Unattended-Upgrade::Remove-Unused-Kernel-Packages "true";
Unattended-Upgrade::Remove-Unused-Dependencies "true";
PANEL_CONF

systemctl enable --now unattended-upgrades >/dev/null 2>&1 || true
@if ($enabled)
echo "Security updates are installed every day."
@if ($reboot)
echo "When one needs a restart, the server restarts at {!! $rebootTime->value !!}, $(timedatectl show -p Timezone --value 2>/dev/null || echo UTC) time."
@endif
@else
echo "Automatic updates are off. Install updates from the panel."
@endif
