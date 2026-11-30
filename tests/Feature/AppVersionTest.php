<?php

use App\Models\User;
use App\Support\AppVersion;
use Illuminate\Support\Facades\Process;

const VERSION_HEAD_SHA = '0270291254962aaaaaaaaaaaaaaaaaaaaaaaaaaa';
const VERSION_OLDER_SHA = '2fd8fb3727c66ac4b65251277bf737baefd88ddc';

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/panel-version-'.bin2hex(random_bytes(4));
    mkdir($this->root.'/.git/refs/heads', 0777, true);
    mkdir($this->root.'/build', 0777, true);
    file_put_contents($this->root.'/.git/HEAD', "ref: refs/heads/master\n");
    file_put_contents($this->root.'/.git/config', "[core]\n\tbare = false\n[remote \"origin\"]\n\turl = git@github.com:mhmohon/DeployNest.git\n\tfetch = +refs/heads/*:refs/remotes/origin/*\n");
    file_put_contents($this->root.'/.git/refs/heads/master', VERSION_HEAD_SHA."\n");
    file_put_contents($this->root.'/build/manifest.json', '{}');
    Process::fake(['*' => Process::result("2026-11-30T11:05:37+00:00\x1fMerge pull request #6")]);
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->root));
});

function version(): AppVersion
{
    return new AppVersion(test()->root, test()->root.'/build');
}

function writeBuild(?string $commit, bool $dirty = false): void
{
    file_put_contents(test()->root.'/build/version.json', json_encode(['commit' => $commit, 'dirty' => $dirty]));
}

it('reads the commit, its details and its GitHub link', function () {
    writeBuild(VERSION_HEAD_SHA);

    expect(version()->toArray())->toMatchArray([
        'commit' => VERSION_HEAD_SHA,
        'short' => '0270291',
        'date' => '2026-11-30T11:05:37+00:00',
        'subject' => 'Merge pull request #6',
        'url' => 'https://github.com/mhmohon/DeployNest/commit/'.VERSION_HEAD_SHA,
        'build' => ['commit' => VERSION_HEAD_SHA, 'short' => '0270291', 'dirty' => false],
        'stale' => false,
    ]);
});

it('finds a ref that git has packed', function () {
    unlink($this->root.'/.git/refs/heads/master');
    file_put_contents($this->root.'/.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n".VERSION_OLDER_SHA." refs/heads/other\n".VERSION_HEAD_SHA." refs/heads/master\n");

    expect(version()->commit())->toBe(VERSION_HEAD_SHA);
});

it('reads a detached HEAD and a worktree', function () {
    file_put_contents($this->root.'/.git/HEAD', VERSION_OLDER_SHA."\n");
    expect(version()->commit())->toBe(VERSION_OLDER_SHA);

    $worktree = $this->root.'/worktree';
    mkdir($worktree);
    mkdir($this->root.'/.git/worktrees/w', 0777, true);
    file_put_contents($worktree.'/.git', "gitdir: {$this->root}/.git/worktrees/w\n");
    file_put_contents($this->root.'/.git/worktrees/w/HEAD', "ref: refs/heads/master\n");
    file_put_contents($this->root.'/.git/worktrees/w/commondir', "../..\n");

    expect((new AppVersion($worktree, $this->root.'/build'))->commit())->toBe(VERSION_HEAD_SHA);
});

it('calls a build from another commit, or from before builds were recorded, old', function () {
    writeBuild(VERSION_OLDER_SHA);
    expect(version()->stale())->toBeTrue();

    unlink($this->root.'/build/version.json');
    expect(version()->stale())->toBeTrue();
});

it('is not old without git or without a build', function () {
    unlink($this->root.'/build/manifest.json');
    expect(version()->stale())->toBeFalse();

    file_put_contents($this->root.'/build/manifest.json', '{}');
    exec('rm -rf '.escapeshellarg($this->root.'/.git'));
    expect(version()->toArray())->toMatchArray(['commit' => null, 'url' => null, 'stale' => false]);
});

it('carries on when git may not run', function () {
    Process::fake(['*' => Process::result('', 'fatal: detected dubious ownership', 128)]);

    expect(version()->toArray())->toMatchArray(['short' => '0270291', 'date' => null, 'subject' => null]);
});

it('warns owners and admins in plain HTML when the pages are old', function () {
    writeBuild(VERSION_OLDER_SHA);
    $this->app->instance(AppVersion::class, version());

    $this->actingAs(User::factory()->create())->get(route('dashboard'))
        ->assertOk()
        ->assertSee('These pages are older than the panel', false)
        ->assertSee('The code is at 0270291, but the pages were built', false)
        ->assertSee('from 2fd8fb3', false);

    $this->actingAs(User::factory()->member()->create())->get(route('dashboard'))
        ->assertDontSee('These pages are older than the panel', false);
});

it('shares the version with the pages', function () {
    writeBuild(VERSION_HEAD_SHA);
    $this->app->instance(AppVersion::class, version());

    $this->actingAs(User::factory()->member()->create())->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->where('appVersion.short', '0270291')->where('appVersion.stale', false))
        ->assertDontSee('These pages are older than the panel', false);
});
