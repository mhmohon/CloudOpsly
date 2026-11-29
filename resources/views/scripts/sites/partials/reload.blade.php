@if ($phpVersion)
systemctl reload php{{ $phpVersion }}-fpm
@endif
@if ($type->value === 'node')
systemctl restart "site-$SITE_USER"
@endif
@foreach ($daemons as $program)
supervisorctl restart {!! $program->value !!}:* >/dev/null || echo "Could not restart daemon {!! $program->value !!}."
@endforeach
