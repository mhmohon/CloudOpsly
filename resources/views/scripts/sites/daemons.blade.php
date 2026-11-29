@include('scripts.partials.prelude')
@include('scripts.sites.partials.vars')
# Rewrites every Supervisor program for this site from the panel's list.

step "Updating background processes"
rm -f /etc/supervisor/conf.d/$SITE_USER-daemon-*.conf
@foreach ($programs as $program)
cat > /etc/supervisor/conf.d/{!! $program['name']->value !!}.conf <<'PANEL_SUPERVISOR'
; Managed by the panel.
[program:{!! $program['name']->value !!}]
command=/bin/bash -c {!! $program['command'] !!}
directory={!! $program['directory']->value !!}
user={!! $program['user']->value !!}
environment=HOME="{!! $program['home']->value !!}",PATH="{!! $program['path']->value !!}"
numprocs={!! $program['processes']->value !!}
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
startsecs=1
stopasgroup=true
killasgroup=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile={!! $program['log']->value !!}
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=3
PANEL_SUPERVISOR
@endforeach
supervisorctl reread
supervisorctl update
sleep 2
supervisorctl status | grep "^$SITE_USER-daemon-" || echo "No background processes for this site."
