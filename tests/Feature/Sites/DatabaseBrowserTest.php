<?php

use App\Enums\DatabaseEngine;
use App\Models\Database;
use App\Models\User;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSshConnector;

beforeEach(function () {
    $this->ssh = new FakeSshConnector;
    $this->app->instance(SshConnector::class, $this->ssh);
    $this->actingAs(User::factory()->create());
});

/**
 * A command as the server's bash -c runs it: the panel sends each one wrapped in single quotes.
 */
function unwrapped(string $command): string
{
    return str_replace("'\\''", "'", $command);
}

/**
 * The SQL a command sent, decoded from the base64 it travels in.
 */
function sentSql(string $command): string
{
    preg_match("/printf %s '([A-Za-z0-9+\\/=]+)'/", unwrapped($command), $match);

    return base64_decode($match[1] ?? '');
}

it('opens the browser page without touching the server', function () {
    $database = Database::factory()->create(['status' => Database::STATUS_ACTIVE]);

    $this->get(route('databases.show', $database))
        ->assertInertia(fn (Assert $page) => $page->component('databases/show')
            ->where('database.name', $database->name)
            ->where('pageSize', 50)
            ->missing('database.password'));
    expect($this->ssh->commands)->toBe([]);
});

it('lists tables sorted by name, through a read-only MySQL session', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::MySql, 'name' => 'shop', 'status' => Database::STATUS_ACTIVE]);
    $this->ssh->queue(implode("\n", [
        '{"name": "users", "rows": 12, "bytes": 32768}',
        '{"name": "migrations", "rows": 4, "bytes": 16384}',
        '',
    ]));

    $this->getJson(route('databases.tables', $database))->assertOk()->assertExactJson(['tables' => [
        ['name' => 'migrations', 'rows' => 4, 'bytes' => 16384],
        ['name' => 'users', 'rows' => 12, 'bytes' => 32768],
    ]]);

    $command = $this->ssh->commands[0];
    expect(unwrapped($command))->toContain("| base64 -d | mysql --batch --raw --skip-column-names --default-character-set=utf8mb4 'shop'")
        ->and(sentSql($command))->toStartWith("SET SESSION TRANSACTION READ ONLY;\n")
        ->and(sentSql($command))->toContain("table_schema = 'shop'");
});

it('shows a page of rows newest first, with long values cut', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::MySql, 'name' => 'shop', 'status' => Database::STATUS_ACTIVE]);
    $rows = array_map(fn (int $id) => json_encode([(string) $id, $id === 51 ? str_repeat('x', 301) : "user{$id}", null]), range(51, 1));
    $this->ssh->queue(
        implode("\n", [
            '{"name": "id", "type": "bigint unsigned", "primary": 1}',
            '{"name": "name", "type": "varchar(255)", "primary": 0}',
            '{"name": "deleted_at", "type": "timestamp", "primary": 0}',
        ]),
        implode("\n", $rows),
    );

    $response = $this->getJson(route('databases.rows', [$database, 'users', 'page' => 2]))->assertOk();

    expect($response->json('columns.0'))->toBe(['name' => 'id', 'type' => 'bigint unsigned', 'primary' => true])
        ->and($response->json('rows'))->toHaveCount(50)
        ->and($response->json('rows.0'))->toBe(['51', str_repeat('x', 300).'…', null])
        ->and($response->json('has_more'))->toBeTrue()
        ->and($response->json('page'))->toBe(2)
        ->and($response->json('ordered_by'))->toBe('id')
        ->and(sentSql($this->ssh->commands[1]))->toContain('SELECT JSON_ARRAY(LEFT(`id`, 301), LEFT(`name`, 301), LEFT(`deleted_at`, 301)) FROM `shop`.`users` ORDER BY `id` DESC LIMIT 51 OFFSET 50');
});

it('treats a table name only as quoted data, and reports tables that do not exist', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::MySql, 'name' => 'shop', 'status' => Database::STATUS_ACTIVE]);
    $this->ssh->queue('');
    $hostile = "x'; DROP TABLE users; -- `\\";

    $this->getJson(route('databases.rows', [$database, $hostile]))->assertNotFound();

    expect($this->ssh->commands)->toHaveCount(1)
        ->and($this->ssh->commands[0])->not->toContain('DROP TABLE')
        ->and(sentSql($this->ssh->commands[0]))->toContain("table_name = 'x''; DROP TABLE users; -- `\\\\'");
});

it('reads PostgreSQL through psql as postgres, read-only, with quoted identifiers', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::PostgreSql, 'name' => 'app', 'status' => Database::STATUS_ACTIVE]);
    $this->ssh->queue(
        '{"name" : "key", "type" : "character varying(255)", "primary" : true}',
        '["a", "1"]',
    );

    $this->getJson(route('databases.rows', [$database, 'Cache"Table']))->assertOk()->assertJson(['rows' => [['a']], 'has_more' => false]);

    expect(unwrapped($this->ssh->commands[0]))->toContain("sudo -u postgres psql -X -q -At -v ON_ERROR_STOP=1 -d 'app'")
        ->and(sentSql($this->ssh->commands[0]))->toStartWith("SET default_transaction_read_only = on;\n")
        ->and(sentSql($this->ssh->commands[0]))->toContain("quote_ident('Cache\"Table')")
        ->and(sentSql($this->ssh->commands[1]))->toContain('FROM public."Cache""Table" ORDER BY "key" DESC LIMIT 51 OFFSET 0');
});

it('goes through sudo for a non-root SSH user', function () {
    $database = Database::factory()->create(['status' => Database::STATUS_ACTIVE]);
    $database->server->update(['ssh_user' => 'deploy']);
    $this->ssh->queue('');

    $this->getJson(route('databases.tables', $database))->assertOk()->assertExactJson(['tables' => []]);
    expect($this->ssh->commands[0])->toStartWith("bash -c 'sudo -n bash -c");
});

it('reports database and connection errors as messages', function () {
    $database = Database::factory()->create(['status' => Database::STATUS_ACTIVE]);
    $this->ssh->queued = [["ERROR 1049 (42000): Unknown database 'x'", 1]];

    $this->getJson(route('databases.tables', $database))->assertStatus(502)
        ->assertJsonPath('message', "The database refused the query: ERROR 1049 (42000): Unknown database 'x'");

    $this->ssh->connectError = SshException::unreachable('10.0.0.1', 22, 'timed out');
    $this->getJson(route('databases.tables', $database))->assertStatus(502);
});

it('only browses databases that are ready', function () {
    $database = Database::factory()->create(['status' => Database::STATUS_CREATING]);

    $this->getJson(route('databases.tables', $database))->assertStatus(409);
    $this->getJson(route('databases.rows', [$database, 'users']))->assertStatus(409);
    expect($this->ssh->commands)->toBe([]);
});

it('runs typed MySQL as the SELECT-only reader, with client commands off, and reads its XML', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::MySql, 'name' => 'shop', 'status' => Database::STATUS_ACTIVE]);
    $this->ssh->queue(<<<'XML'
        <?xml version="1.0"?>

        <resultset statement="SELECT ..." xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">
          <row>
            <field name="id">7</field>
            <field name="note" xsi:nil="true" />
            <field name="text">a &lt;b&gt; &amp; &quot;c&quot;
        line two</field>
            <field name="blank"></field>
          </row>
        </resultset>
        XML);

    $response = $this->postJson(route('databases.query', $database), ['sql' => "SELECT * FROM users;\n"])->assertOk();

    expect($response->json('columns'))->toBe(['id', 'note', 'text', 'blank'])
        ->and($response->json('rows'))->toBe([['7', null, "a <b> & \"c\"\nline two", '']])
        ->and($response->json('truncated'))->toBeFalse();

    $command = unwrapped($this->ssh->commands[0]);
    expect($command)->toContain('sudo -u panelreader mysql --user=panelreader --binary-mode --xml --safe-updates --select-limit=501')
        ->and($command)->not->toContain('SELECT * FROM users')
        ->and($command)->toContain(base64_encode('SELECT * FROM users'))
        ->and(base64_decode(collect(explode("'", $command))->first(fn ($part) => str_starts_with((string) base64_decode($part, true), 'CREATE USER'))))
        ->toContain("IDENTIFIED WITH auth_socket;\nGRANT SELECT, SHOW VIEW ON `shop`.* TO 'panelreader'@'localhost';");
});

it('reads typed PostgreSQL results as CSV, telling NULL from an empty value', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::PostgreSql, 'name' => 'app', 'status' => Database::STATUS_ACTIVE]);
    // The marker for NULL is random per query, so the fake answers with the one the command carries.
    $this->app->instance(SshConnector::class, $fake = new class extends FakeSshConnector
    {
        public function run(string $command, callable $onOutput, int $timeout): int
        {
            $this->commands[] = $command;
            preg_match('/null=(PANEL_NULL_[0-9a-f]+)/', $command, $m);
            $onOutput("id,note,text\n1,{$m[1]},\"a,\"\"b\nline two\"\n2,,plain\n");

            return 0;
        }
    });

    $response = $this->postJson(route('databases.query', $database), ['sql' => 'SELECT id, note, text FROM posts'])->assertOk();

    expect($response->json('columns'))->toBe(['id', 'note', 'text'])
        ->and($response->json('rows'))->toBe([['1', null, "a,\"b\nline two"], ['2', '', 'plain']]);
    $command = unwrapped($fake->commands[0]);
    expect($command)->toContain('sudo -u panelreader psql -X -q --csv -v SHOW_ALL_RESULTS=off')
        ->and($command)->toContain(base64_encode('/* panel */ SELECT id, note, text FROM posts'));
});

it('marks a result cut at 500 rows', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::MySql, 'status' => Database::STATUS_ACTIVE]);
    $rows = implode('', array_map(fn (int $i) => "<row><field name=\"n\">{$i}</field></row>\n", range(1, 501)));
    $this->ssh->queue("<resultset statement=\"x\">\n{$rows}</resultset>");

    $response = $this->postJson(route('databases.query', $database), ['sql' => 'SELECT n FROM t'])->assertOk();

    expect($response->json('rows'))->toHaveCount(500)
        ->and($response->json('truncated'))->toBeTrue();
});

it('shows the database\'s own error for refused SQL, without misleading line numbers', function () {
    $database = Database::factory()->create(['engine' => DatabaseEngine::MySql, 'status' => Database::STATUS_ACTIVE]);
    $this->ssh->queued = [["ERROR 1142 (42000) at line 2: DELETE command denied to user 'panelreader'@'localhost' for table 'users'\n", 1]];

    $this->postJson(route('databases.query', $database), ['sql' => 'DELETE FROM users'])
        ->assertStatus(422)
        ->assertJsonPath('message', "ERROR 1142 (42000): DELETE command denied to user 'panelreader'@'localhost' for table 'users'");

    $this->ssh->queued = [['', 124]];
    $this->postJson(route('databases.query', $database), ['sql' => 'SELECT SLEEP(99)'])
        ->assertStatus(422)
        ->assertJsonPath('message', 'The query took longer than 30 seconds and was stopped.');
});

it('refuses client commands before reaching the server', function (string $sql) {
    $database = Database::factory()->create(['status' => Database::STATUS_ACTIVE]);

    $this->postJson(route('databases.query', $database), ['sql' => $sql])
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'Client commands'));
    expect($this->ssh->commands)->toBe([]);
})->with(['\! id', "  \n\\! id", '\d users']);

it('needs SQL, and a database that is ready', function () {
    $database = Database::factory()->create(['status' => Database::STATUS_ACTIVE]);
    $this->postJson(route('databases.query', $database), ['sql' => ''])->assertStatus(422)->assertJsonValidationErrors('sql');

    $database->update(['status' => Database::STATUS_CREATING]);
    $this->postJson(route('databases.query', $database), ['sql' => 'SELECT 1'])->assertStatus(409);
    expect($this->ssh->commands)->toBe([]);
});
