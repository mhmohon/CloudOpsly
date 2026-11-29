<?php

use App\Models\Server;
use App\Scripts\Script;

beforeEach(function () {
    $dir = resource_path('views/scripts/testing');
    @mkdir($dir, 0755, true);
    file_put_contents($dir.'/echo.blade.php', "step \"Say it\"\necho {{ \$value }}\necho {!! \$value !!}\n@foreach (\$items as \$item)\nls {{ \$item }}\n@endforeach\n{!! \$raw ?? '' !!}\n");
});

afterEach(function () {
    array_map('unlink', glob(resource_path('views/scripts/testing/*.blade.php')) ?: []);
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

it('reads planned steps from steps a retry can skip', function () {
    file_put_contents(resource_path('views/scripts/testing/wrapped.blade.php'), "if step \"One\"; then\necho 1\nfi\nstep 'Two'\n  if step \"Three\" ; then\n:\nfi\n");

    expect(Script::render('scripts.testing.wrapped')->plannedSteps())->toBe(['One', 'Two', 'Three']);
});

it('skips the steps before the one a retry continues from', function (?string $resumeFrom, array $expected) {
    file_put_contents(resource_path('views/scripts/testing/resume.blade.php'), implode("\n", [
        "@include('scripts.partials.prelude')",
        'if step "One"; then', 'echo ran one', 'fi',
        'if step "Two"; then', 'echo ran two', 'fi',
        'if step "Three"; then', 'echo ran three', 'fi',
        '',
    ]));
    $path = tempnam(sys_get_temp_dir(), 'script');
    file_put_contents($path, Script::render('scripts.testing.resume', ['resumeFrom' => $resumeFrom])->contents);

    exec('bash '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(0, implode("\n", $output))
        ->and(array_values(array_filter($output, fn (string $line) => str_starts_with($line, 'ran '))))->toBe($expected);
})->with([
    'a full run' => [null, ['ran one', 'ran two', 'ran three']],
    'from the second step' => ['Two', ['ran two', 'ran three']],
    'from the last step' => ['Three', ['ran three']],
]);

it('renders diagnostics as valid bash', function () {
    $path = tempnam(sys_get_temp_dir(), 'script');
    file_put_contents($path, Script::render('scripts.diagnostics')->contents);

    exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    expect($code)->toBe(0, implode("\n", $output));
});
