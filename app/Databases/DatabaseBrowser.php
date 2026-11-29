<?php

namespace App\Databases;

use App\Enums\DatabaseEngine;
use App\Models\Database;
use App\Servers\Remote;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use App\Ssh\SshSession;
use RuntimeException;

/**
 * Reads a database's tables and rows over SSH, for looking at data in the panel.
 *
 * Browsing runs only SQL the panel builds itself, inside a read-only session, and a
 * table name is only ever used once the database has confirmed that table exists.
 *
 * SQL the user types runs differently, because a session setting can be switched
 * back by the SQL itself. It runs as `panelreader`, a database account that is only
 * granted SELECT on the one database, through a Linux user of the same name that
 * can do nothing else. The client's own commands (`\!` runs a shell) are turned off.
 *
 * Each cell is cut short, so one large value cannot fill the page.
 */
class DatabaseBrowser
{
    public const PAGE_SIZE = 50;

    public const CELL_CHARS = 300;

    /** The most rows a typed query returns, and the most output read from the server for it. */
    public const QUERY_ROWS = 500;

    public const QUERY_BYTES = 2_000_000;

    public const QUERY_SECONDS = 30;

    /** The database account and Linux user that typed queries run as. */
    public const READER = 'panelreader';

    public function __construct(private SshConnector $ssh) {}

    /**
     * Every table, by name. Row counts are the engine's own estimates, and null
     * when PostgreSQL has not counted a table yet.
     *
     * @return list<array{name: string, rows: int|null, bytes: int}>
     *
     * @throws SshException|RuntimeException
     */
    public function tables(Database $database): array
    {
        $name = self::literal($database->engine, $database->name);

        $sql = match ($database->engine) {
            DatabaseEngine::MySql => 'SELECT JSON_OBJECT('
                ."'name', table_name, 'rows', table_rows, 'bytes', COALESCE(data_length, 0) + COALESCE(index_length, 0))"
                ." FROM information_schema.tables WHERE table_schema = {$name} AND table_type = 'BASE TABLE'",
            DatabaseEngine::PostgreSql => 'SELECT json_build_object('
                ."'name', c.relname, 'rows', CASE WHEN c.reltuples < 0 THEN NULL ELSE c.reltuples::bigint END,"
                ." 'bytes', pg_total_relation_size(c.oid))::text"
                ." FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'p') AND n.nspname = 'public'",
        };

        $tables = array_map(fn (array $row) => [
            'name' => (string) $row['name'],
            'rows' => isset($row['rows']) ? (int) $row['rows'] : null,
            'bytes' => (int) ($row['bytes'] ?? 0),
        ], $this->withSession($database, fn (SshSession $session) => $this->query($session, $database, $sql)));

        usort($tables, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return $tables;
    }

    /**
     * One page of a table's rows: newest first when the table has a primary key.
     *
     * @return array{columns: list<array{name: string, type: string, primary: bool}>, rows: list<list<string|null>>, page: int, has_more: bool, ordered_by: string|null}|null null when the table does not exist
     *
     * @throws SshException|RuntimeException
     */
    public function rows(Database $database, string $table, int $page = 1): ?array
    {
        $page = max(1, $page);
        $engine = $database->engine;

        return $this->withSession($database, function (SshSession $session) use ($database, $engine, $table, $page) {
            $columns = array_map(fn (array $column) => [
                'name' => (string) $column['name'],
                'type' => (string) $column['type'],
                'primary' => (bool) $column['primary'],
            ], $this->query($session, $database, $this->columnsSql($database, $table)));

            if ($columns === []) {
                return null;
            }

            $primary = array_values(array_filter($columns, fn (array $column) => $column['primary']))[0]['name'] ?? null;
            $cells = array_map(fn (array $column) => self::cell($engine, $column['name']), $columns);
            $from = $engine === DatabaseEngine::MySql
                ? self::identifier($engine, $database->name).'.'.self::identifier($engine, $table)
                : 'public.'.self::identifier($engine, $table);
            $order = $primary !== null ? ' ORDER BY '.self::identifier($engine, $primary).' DESC' : '';
            // One row more than a page tells whether there is a next page.
            $limit = sprintf(' LIMIT %d OFFSET %d', self::PAGE_SIZE + 1, ($page - 1) * self::PAGE_SIZE);

            $sql = match ($engine) {
                DatabaseEngine::MySql => 'SELECT JSON_ARRAY('.implode(', ', $cells).") FROM {$from}{$order}{$limit}",
                DatabaseEngine::PostgreSql => 'SELECT json_build_array('.implode(', ', array_map(fn (int $i) => "page.c{$i}", array_keys($cells))).')::text'
                    .' FROM (SELECT '.implode(', ', array_map(fn (string $cell, int $i) => "{$cell} AS c{$i}", $cells, array_keys($cells)))
                    ." FROM {$from}{$order}{$limit}) AS page",
            };

            // json_build_array takes at most 100 arguments, so very wide PostgreSQL tables are read as objects.
            if ($engine === DatabaseEngine::PostgreSql && count($cells) > 100) {
                $sql = 'SELECT row_to_json(page)::text FROM (SELECT '
                    .implode(', ', array_map(fn (string $cell, int $i) => "{$cell} AS c{$i}", $cells, array_keys($cells)))
                    ." FROM {$from}{$order}{$limit}) AS page";
            }

            $rows = array_map(
                fn (array $row) => array_map(self::trimCell(...), array_values($row)),
                $this->query($session, $database, $sql),
            );

            return [
                'columns' => $columns,
                'rows' => array_slice($rows, 0, self::PAGE_SIZE),
                'page' => $page,
                'has_more' => count($rows) > self::PAGE_SIZE,
                'ordered_by' => $primary,
            ];
        });
    }

    /**
     * Run SQL the user typed, read-only, and return the result of its last statement.
     *
     * @return array{columns: list<string>, rows: list<list<string|null>>, truncated: bool, milliseconds: int}
     *
     * @throws SshException
     * @throws QueryFailed when the database rejects the SQL
     */
    public function runQuery(Database $database, string $sql): array
    {
        $sql = rtrim(trim($sql), ';');

        // Both clients read a line that starts with a backslash as one of their own commands.
        if (str_starts_with(ltrim($sql), '\\')) {
            throw new QueryFailed('Client commands such as \\d or \\! are not available here. Use SQL, for example SHOW TABLES or a query on information_schema.');
        }

        $nullMarker = 'PANEL_NULL_'.bin2hex(random_bytes(8));
        $bash = $this->readerScript($database, $sql, $nullMarker);

        if ($database->server->ssh_user !== 'root') {
            $bash = 'sudo -n bash -c '.escapeshellarg($bash);
        }

        $started = microtime(true);
        [$code, $output] = $this->withSession($database, fn (SshSession $session) => Remote::capture($session, $bash, self::QUERY_SECONDS + 15));
        $milliseconds = (int) round((microtime(true) - $started) * 1000);

        // 141 is the client being stopped once the output reached its limit.
        $cut = strlen($output) >= self::QUERY_BYTES;
        if ($code !== 0 && ! ($code === 141 && $cut)) {
            throw new QueryFailed(self::errorMessage($output, $code));
        }

        $result = $database->engine === DatabaseEngine::MySql
            ? self::parseXml($output, $cut)
            : self::parseCsv($output, $nullMarker, $cut);

        $truncated = $cut || count($result['rows']) > self::QUERY_ROWS;

        return [
            'columns' => $result['columns'],
            'rows' => array_slice($result['rows'], 0, self::QUERY_ROWS),
            'truncated' => $truncated,
            'milliseconds' => $milliseconds,
        ];
    }

    /**
     * Make sure the reader can read this database, then run the SQL as the reader.
     */
    private function readerScript(Database $database, string $sql, string $nullMarker): string
    {
        $reader = self::READER;
        $db = escapeshellarg($database->name);
        // The SQL travels base64-encoded, so nothing in it can reach the shell.
        $typed = 'printf %s '.escapeshellarg(base64_encode($sql)).' | base64 -d';
        $setup = "id -u {$reader} >/dev/null 2>&1 || useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin {$reader}\n";
        $prepared = ' || { echo "Could not prepare the read-only database account."; exit 1; }';
        $limits = sprintf('timeout %d', self::QUERY_SECONDS);

        if ($database->engine === DatabaseEngine::MySql) {
            $grant = $this->base64Pipe(
                "CREATE USER IF NOT EXISTS '{$reader}'@'localhost' IDENTIFIED WITH auth_socket;\n"
                .'GRANT SELECT, SHOW VIEW ON '.self::identifier(DatabaseEngine::MySql, $database->name).".* TO '{$reader}'@'localhost';\n",
            ).' | mysql'.$prepared;

            // The first line caps how long a SELECT may run; a query's own LIMIT still applies.
            $run = sprintf(
                '{ printf %%s %1$s | base64 -d; %2$s; echo; } | (cd /tmp && %3$s sudo -u %4$s mysql --user=%4$s --binary-mode --xml --safe-updates --select-limit=%5$d --max-join-size=1000000000 %6$s)',
                escapeshellarg(base64_encode(sprintf("SET SESSION MAX_EXECUTION_TIME = %d;\n", self::QUERY_SECONDS * 1000))),
                $typed, $limits, $reader, self::QUERY_ROWS + 1, $db,
            );
        } else {
            $grant = '(cd /tmp && '.$this->base64Pipe(
                "DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '{$reader}') THEN CREATE ROLE {$reader} LOGIN; END IF; END \$\$;\n"
                ."ALTER ROLE {$reader} SET default_transaction_read_only = on;\n"
                .'GRANT CONNECT ON DATABASE '.self::identifier(DatabaseEngine::PostgreSql, $database->name)." TO {$reader};\n",
            )." | sudo -u postgres psql -X -q -v ON_ERROR_STOP=1 >/dev/null){$prepared}\n"
                .'(cd /tmp && '.$this->base64Pipe(
                    "GRANT USAGE ON SCHEMA public TO {$reader};\nGRANT SELECT ON ALL TABLES IN SCHEMA public TO {$reader};\n",
                )." | sudo -u postgres psql -X -q -v ON_ERROR_STOP=1 -d {$db} >/dev/null){$prepared}";

            // psql runs -c text as one of its own commands only when it starts with a backslash.
            // The comment in front means it never does, so the text always goes to the server as SQL.
            $typed = 'printf %s '.escapeshellarg(base64_encode("/* panel */ {$sql}")).' | base64 -d';
            $run = sprintf(
                '(cd /tmp && %s sudo -u %s psql -X -q --csv -v SHOW_ALL_RESULTS=off -P null=%s -d %s -c "$(%s)")',
                $limits, $reader, $nullMarker, $db, $typed,
            );
        }

        // The client's exit status is kept, not that of head, which only cuts the output short.
        $clientIndex = $database->engine === DatabaseEngine::MySql ? 1 : 0;

        return $setup.$grant."\n".$run.sprintf(' 2>&1 | head -c %d', self::QUERY_BYTES)."\nexit \${PIPESTATUS[{$clientIndex}]}";
    }

    private function base64Pipe(string $sql): string
    {
        return 'printf %s '.escapeshellarg(base64_encode($sql)).' | base64 -d';
    }

    /**
     * mysql --xml prints one <resultset> per statement; the last one is the answer.
     *
     * @return array{columns: list<string>, rows: list<list<string|null>>}
     */
    private static function parseXml(string $output, bool $cut): array
    {
        $start = strrpos($output, '<resultset');
        if ($start === false) {
            return ['columns' => [], 'rows' => []];
        }

        $last = substr($output, $start);
        preg_match_all('/<row>(.*?)<\/row>/s', $last, $rowMatches);

        $columns = [];
        $rows = [];
        foreach ($rowMatches[1] as $rowXml) {
            preg_match_all('/<field name="([^"]*)"(?: xsi:nil="true" \/>|>(.*?)<\/field>)/s', $rowXml, $fields, PREG_SET_ORDER);

            if ($columns === []) {
                $columns = array_map(fn (array $field) => self::xmlText($field[1]), $fields);
            }

            $rows[] = array_map(
                fn (array $field) => array_key_exists(2, $field) ? self::trimCell(self::xmlText($field[2])) : null,
                $fields,
            );
        }

        return ['columns' => $columns, 'rows' => $rows];
    }

    private static function xmlText(string $text): string
    {
        return html_entity_decode($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * psql --csv prints a header line, then one record per row. NULL prints as the marker.
     *
     * @return array{columns: list<string>, rows: list<list<string|null>>}
     */
    private static function parseCsv(string $output, string $nullMarker, bool $cut): array
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return ['columns' => [], 'rows' => []];
        }

        fwrite($stream, $output);
        rewind($stream);

        $records = [];
        while (($record = fgetcsv($stream, escape: '')) !== false) {
            if ($record !== [null]) {
                $records[] = $record;
            }
        }
        fclose($stream);

        // A cut-off output may end part-way through a record.
        if ($cut) {
            array_pop($records);
        }

        $header = array_shift($records) ?? [];

        return [
            'columns' => array_map(fn (mixed $name) => (string) $name, $header),
            'rows' => array_map(
                fn (array $record) => array_map(
                    fn (mixed $cell) => $cell === $nullMarker ? null : self::trimCell((string) $cell),
                    $record,
                ),
                $records,
            ),
        ];
    }

    private static function errorMessage(string $output, int $code): string
    {
        if ($code === 124) {
            return sprintf('The query took longer than %d seconds and was stopped.', self::QUERY_SECONDS);
        }

        $output = trim(mb_scrub($output, 'UTF-8'));
        // Keep the database's own message, without the XML header mysql printed before it.
        $output = trim((string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $output));
        // Line numbers count the line the panel adds before the typed SQL, so they would mislead.
        $output = (string) preg_replace('/^(ERROR \d+ \(\w+\)) at line \d+:/m', '$1:', $output);

        return $output !== '' ? mb_strimwidth($output, 0, 2000, '…') : "The query failed (exit status {$code}).";
    }

    private function columnsSql(Database $database, string $table): string
    {
        $engine = $database->engine;
        $name = self::literal($engine, $table);

        return match ($engine) {
            DatabaseEngine::MySql => "SELECT JSON_OBJECT('name', column_name, 'type', column_type, 'primary', column_key = 'PRI')"
                .' FROM information_schema.columns WHERE table_schema = '.self::literal($engine, $database->name)
                ." AND table_name = {$name} ORDER BY ordinal_position",
            DatabaseEngine::PostgreSql => "SELECT json_build_object('name', a.attname, 'type', format_type(a.atttypid, a.atttypmod),"
                ." 'primary', EXISTS (SELECT 1 FROM pg_index i WHERE i.indrelid = a.attrelid AND i.indisprimary AND a.attnum = ANY (i.indkey)))::text"
                ." FROM pg_attribute a WHERE a.attrelid = to_regclass('public.' || quote_ident({$name}))"
                .' AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum',
        };
    }

    /**
     * Run one read-only query that prints a JSON value per line, and decode the lines.
     *
     * @return list<array<mixed>>
     */
    private function query(SshSession $session, Database $database, string $sql): array
    {
        $sql = match ($database->engine) {
            DatabaseEngine::MySql => "SET SESSION TRANSACTION READ ONLY;\n{$sql};\n",
            DatabaseEngine::PostgreSql => "SET default_transaction_read_only = on;\n{$sql};\n",
        };

        // The SQL goes in base64, so no quoting in it can reach the shell.
        $client = match ($database->engine) {
            DatabaseEngine::MySql => 'mysql --batch --raw --skip-column-names --default-character-set=utf8mb4 '.escapeshellarg($database->name),
            DatabaseEngine::PostgreSql => '(cd /tmp && sudo -u postgres psql -X -q -At -v ON_ERROR_STOP=1 -d '.escapeshellarg($database->name).')',
        };
        $bash = 'printf %s '.escapeshellarg(base64_encode($sql)).' | base64 -d | '.$client;

        // The database clients run as root, so a non-root SSH user goes through sudo.
        if ($database->server->ssh_user !== 'root') {
            $bash = 'sudo -n bash -c '.escapeshellarg($bash);
        }

        [$code, $output] = Remote::capture($session, $bash, 30);

        if ($code !== 0) {
            throw new RuntimeException('The database refused the query: '.trim(mb_scrub($output, 'UTF-8')));
        }

        $rows = [];
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if ($line === '' || $line === 'NULL') {
                continue;
            }

            $row = json_decode($line, true);
            if (! is_array($row)) {
                throw new RuntimeException('The database answered in a form the panel could not read.');
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @template T
     *
     * @param  callable(SshSession): T  $callback
     * @return T
     */
    private function withSession(Database $database, callable $callback): mixed
    {
        $session = $this->ssh->connect($database->server);

        try {
            return $callback($session);
        } finally {
            $session->disconnect();
        }
    }

    /**
     * A column's value as text, one character longer than is shown, so a cut value can be marked.
     */
    private static function cell(DatabaseEngine $engine, string $column): string
    {
        $length = self::CELL_CHARS + 1;
        $name = self::identifier($engine, $column);

        return match ($engine) {
            DatabaseEngine::MySql => "LEFT({$name}, {$length})",
            DatabaseEngine::PostgreSql => "left({$name}::text, {$length})",
        };
    }

    private static function trimCell(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = is_scalar($value) ? (string) $value : (string) json_encode($value);

        return mb_strlen($text) > self::CELL_CHARS ? mb_substr($text, 0, self::CELL_CHARS).'…' : $text;
    }

    private static function identifier(DatabaseEngine $engine, string $name): string
    {
        return match ($engine) {
            DatabaseEngine::MySql => '`'.str_replace('`', '``', $name).'`',
            DatabaseEngine::PostgreSql => '"'.str_replace('"', '""', $name).'"',
        };
    }

    private static function literal(DatabaseEngine $engine, string $value): string
    {
        return match ($engine) {
            // MySQL also treats a backslash as an escape inside quotes.
            DatabaseEngine::MySql => "'".str_replace(['\\', "'"], ['\\\\', "''"], $value)."'",
            DatabaseEngine::PostgreSql => "'".str_replace("'", "''", $value)."'",
        };
    }
}
