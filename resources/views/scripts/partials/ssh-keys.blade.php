# Your SSH keys live in a block the panel owns inside each user's authorized_keys.
# Lines outside the block, such as the panel's own key or keys added by hand, are kept.
panel_keys_block() {
@if (count($sshKeys ?? []) > 0)
    echo '# BEGIN cloud-panel keys. Managed by the panel: this block is rewritten when keys change.'
@foreach ($sshKeys as $sshKey)
    printf '%s\n' {{ $sshKey }}
@endforeach
    echo '# END cloud-panel keys'
@else
    :
@endif
}

# Replace the block for one user. It runs as that user, so a site cannot point its
# authorized_keys somewhere else and have root write there.
write_panel_keys() {
    local target="$1"
    if ! id -u "$target" >/dev/null 2>&1; then
        echo "There is no user $target on this server, so it was skipped."
        return 0
    fi

    if [ "$target" = "$(id -un)" ]; then
        panel_keys_block | bash -c "$PANEL_KEYS_WRITER"
    else
        panel_keys_block | sudo -u "$target" -H bash -c "$PANEL_KEYS_WRITER"
    fi
    echo "Keys updated for $target."
}

# Reads the new block on stdin and swaps it into ~/.ssh/authorized_keys.
PANEL_KEYS_WRITER='
set -euo pipefail
umask 077
cd ~
mkdir -p .ssh
chmod 700 .ssh
f=.ssh/authorized_keys
touch "$f"
{ awk "/^# BEGIN cloud-panel keys/ { skip = 1; next } /^# END cloud-panel keys/ { skip = 0; next } !skip" "$f"; cat; } > "$f.panel-tmp"
chmod 600 "$f.panel-tmp"
mv -f "$f.panel-tmp" "$f"
'
