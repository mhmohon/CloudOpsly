@include('scripts.partials.prelude')
# Restores one file of a backup, downloaded through a signed link that expires.

WORK=$(mktemp -d /var/tmp/panel-restore.XXXXXX)
chmod 700 "$WORK"
trap 'rm -rf "$WORK"' EXIT

step "Downloading the backup"
curl --fail --silent --show-error --retry 3 --retry-delay 5 --max-time 7200 -o "$WORK/backup.gz" {{ $url }}
echo "Downloaded $(( $(stat -c %s "$WORK/backup.gz") / 1024 )) KB."
gzip -t "$WORK/backup.gz"

@if ($type->value === 'database')
step "Restoring the database"
@if ($engine->value === 'mysql')
# The dump drops and recreates each table it contains. Tables it does not contain are left alone.
gunzip -c "$WORK/backup.gz" | mysql --default-character-set=utf8mb4 {{ $name }}
@else
chmod 755 "$WORK"
chmod 644 "$WORK/backup.gz"
# The dump drops each object before creating it again.
gunzip -c "$WORK/backup.gz" | (cd /tmp && sudo -u postgres psql -q -v ON_ERROR_STOP=1 -d {{ $name }})
(cd /tmp && sudo -u postgres psql -q -d {{ $name }} -c 'GRANT ALL ON ALL TABLES IN SCHEMA public TO "{!! $owner->value !!}"; GRANT ALL ON ALL SEQUENCES IN SCHEMA public TO "{!! $owner->value !!}"')
@endif
echo "Restored {{ $name->value }}."
@else
step "Restoring the files"
if [ ! -d {{ $root }} ]; then
    echo "The site's folder {{ $root->value }} is missing."
    exit 1
fi
# Files in the backup replace those on the server. Files that are not in it are left alone.
tar -xzf "$WORK/backup.gz" -C {{ $root }} --no-same-owner
chown -R {{ $user }}:{{ $user }} {{ $root }}/shared 2>/dev/null || true
if [ ! -d {{ $root }}/releases ]; then
    find {{ $root }} -path {{ $root }}/acme -prune -o -exec chown {{ $user }}:{{ $user }} {} +
fi
echo "Restored the files into {{ $root->value }}."
@endif
