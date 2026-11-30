@include('scripts.partials.prelude')
# Backs up databases and site files. Each is compressed into a temporary folder and
# uploaded straight to backup storage through a signed link that allows only that
# one upload, so the server never holds the storage's keys.

# A single upload can be at most 5 GB in S3-compatible storage.
MAX_UPLOAD_BYTES=5368709120
WORK=$(mktemp -d /var/tmp/panel-backup.XXXXXX)
chmod 700 "$WORK"
trap 'rm -rf "$WORK"' EXIT

upload() {
    local file=$1 url=$2 index=$3 size
    size=$(stat -c %s "$file")
    if [ "$size" -gt "$MAX_UPLOAD_BYTES" ]; then
        echo "$(basename "$file") is $((size / 1048576)) MB, more than the 5 GB a single upload may be."
        exit 1
    fi
    echo "Uploading $((size / 1024)) KB"
    curl --fail --silent --show-error --retry 3 --retry-delay 5 --max-time 7200 \
        -X PUT -H 'Content-Type: application/gzip' --upload-file "$file" "$url"
    echo "::fact:: size.$index=$size"
    rm -f "$file"
}

@foreach ($items as $index => $item)
step "{!! $item['label']->value !!}"
@if ($item['type']->value === 'database')
@if ($item['engine']->value === 'mysql')
mysqldump --single-transaction --quick --routines --triggers --events --no-tablespaces \
    --default-character-set=utf8mb4 {{ $item['name'] }} | gzip -6 > "$WORK"/{{ $item['file'] }}
@else
(cd /tmp && sudo -u postgres pg_dump --clean --if-exists {{ $item['name'] }}) | gzip -6 > "$WORK"/{{ $item['file'] }}
@endif
@else
if [ ! -d {{ $item['root'] }} ]; then
    echo "The site's folder {{ $item['root']->value }} is missing."
    exit 1
fi
@if ($item['sharedOnly'])
# The code comes from Git, so only the shared files are kept: .env, storage and uploads.
set +e
tar -czf "$WORK"/{{ $item['file'] }} -C {{ $item['root'] }} shared
status=$?
set -e
@else
set +e
tar -czf "$WORK"/{{ $item['file'] }} -C {{ $item['root'] }} --exclude=./acme .
status=$?
set -e
@endif
# 1 means some files changed while they were read, as logs do. The archive is still usable.
if [ "$status" -gt 1 ]; then
    echo "tar failed with status $status."
    exit "$status"
fi
@endif
upload "$WORK"/{{ $item['file'] }} {{ $item['url'] }} {!! $index !!}

@endforeach
echo "Backup finished."
