@include('scripts.partials.prelude')

if [ "$(systemctl show -p LoadState --value {{ $service }})" != "loaded" ]; then
    echo "{{ $service->value }} is not installed on this server."
    exit 1
fi

echo "Restarting {{ $service->value }}"
systemctl restart {{ $service }}
sleep 2

if systemctl is-active --quiet {{ $service }}; then
    echo "{{ $service->value }} is running."
else
    echo "{{ $service->value }} did not come back up. Its latest log lines:"
    journalctl -u {{ $service }} -n 30 --no-pager || true
    exit 1
fi
