{{-- Creates a database and its own user. Names are validated by the panel; the password is letters and numbers. --}}
@if ($engine->value === 'mysql')
mysql <<'PANEL_SQL'
CREATE DATABASE IF NOT EXISTS `{!! $name->value !!}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '{!! $username->value !!}'@'localhost' IDENTIFIED BY '{!! $password->value !!}';
CREATE USER IF NOT EXISTS '{!! $username->value !!}'@'127.0.0.1' IDENTIFIED BY '{!! $password->value !!}';
ALTER USER '{!! $username->value !!}'@'localhost' IDENTIFIED BY '{!! $password->value !!}';
ALTER USER '{!! $username->value !!}'@'127.0.0.1' IDENTIFIED BY '{!! $password->value !!}';
GRANT ALL PRIVILEGES ON `{!! $name->value !!}`.* TO '{!! $username->value !!}'@'localhost';
GRANT ALL PRIVILEGES ON `{!! $name->value !!}`.* TO '{!! $username->value !!}'@'127.0.0.1';
FLUSH PRIVILEGES;
PANEL_SQL
echo "MySQL database {!! $name->value !!} is ready for user {!! $username->value !!}."
@else
(cd /tmp && sudo -u postgres psql -v ON_ERROR_STOP=1 -q <<'PANEL_SQL'
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '{!! $username->value !!}') THEN
        CREATE ROLE "{!! $username->value !!}" LOGIN PASSWORD '{!! $password->value !!}';
    ELSE
        ALTER ROLE "{!! $username->value !!}" WITH LOGIN PASSWORD '{!! $password->value !!}';
    END IF;
END
$$;
PANEL_SQL
)
if ! (cd /tmp && sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname = '{!! $name->value !!}'") | grep -q 1; then
    (cd /tmp && sudo -u postgres createdb --owner={!! $username->value !!} --encoding=UTF8 {!! $name->value !!})
fi
(cd /tmp && sudo -u postgres psql -q -c 'GRANT ALL PRIVILEGES ON DATABASE "{!! $name->value !!}" TO "{!! $username->value !!}"')
echo "PostgreSQL database {!! $name->value !!} is ready for user {!! $username->value !!}."
@endif
