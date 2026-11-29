@if ($engine->value === 'mysql')
mysql <<'PANEL_SQL'
DROP DATABASE IF EXISTS `{!! $name->value !!}`;
DROP USER IF EXISTS '{!! $username->value !!}'@'localhost', '{!! $username->value !!}'@'127.0.0.1';
PANEL_SQL
@else
(cd /tmp && sudo -u postgres dropdb --if-exists --force {!! $name->value !!})
(cd /tmp && sudo -u postgres dropuser --if-exists {!! $username->value !!})
@endif
echo "Deleted database {!! $name->value !!} and user {!! $username->value !!}."
