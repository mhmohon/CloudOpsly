<?php

use App\Models\Server;
use App\Scripts\Script;

beforeEach(function () {
    $dir = resource_path('views/scripts/testing');
    @mkdir($dir, 0755, true);
    file_put_contents($dir.'/echo.blade.php', "step \"Say it\"\necho {{ \$value }}\necho {!! \$value !!}\n@foreach (\$items as \$item)\nls {{ \$item }}\n@endforeach\n{!! \$raw ?? '' !!}\n");
});

afterEach(function () {
    @unlink(resource_path('views/scripts/testing/echo.blade.php'));
    @rmdir(resource_path('views/scripts/testing'));
});

it('shell-escapes every value, with either Blade echo', function (string $hostile) {
    $script = Script::render('scripts.testing.echo', ['value' => $hostile, 'items' => [$hostile]]);

    $quoted = escapeshellarg($hostile);
    expect($script->contents)
        ->toContain("echo {$quoted}\necho {$quoted}\n")
        ->toContain("ls {$quoted}");

    // The value survives a real shell as one literal word.
    $line = explode("\n", $script->contents)[1];
    expect(rtrim(shell_exec($line.' 2>&1') ?? '', "\n"))->toBe($hostile);
})->with([
    'command substitution' => ['$(touch /tmp/pwned)'],
    'backticks' => ['`id`'],
    'quotes and semicolon' => ["'; rm -rf / #"],
    'html-ish' => ['<b>"&"</b>'],
]);

it('passes raw values through unchanged', function () {
    $script = Script::render('scripts.testing.echo', ['value' => 'x', 'items' => [], 'raw' => Script::raw('export A=1')]);

    expect($script->contents)->toContain("\nexport A=1\n");
});

it('refuses values it cannot escape safely', function () {
    Script::render('scripts.testing.echo', ['value' => Server::factory()->make(), 'items' => []]);
})->throws(InvalidArgumentException::class);

it('reads planned steps from step lines', function () {
    $script = Script::render('scripts.diagnostics');

    expect($script->plannedSteps())->toBe([
        'Checking operating system',
        'Checking access',
        'Checking resources',
    ]);
});

it('renders diagnostics as valid bash', function () {
    $path = tempnam(sys_get_temp_dir(), 'script');
    file_put_contents($path, Script::render('scripts.diagnostics')->contents);

    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(0, implode("\n", $output));
});
