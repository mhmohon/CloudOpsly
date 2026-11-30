<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Vite;
use Throwable;

/**
 * Which commit the panel runs, and which commit its pages were built from.
 *
 * The code's commit is read from .git, without running git, so it works where running
 * programs is not allowed. The build's commit is written into public/build/version.json
 * by `npm run build`. When the two differ, the pages in the browser are older than the
 * code: `git pull` updates the PHP, but the pages only change with a new build.
 */
class AppVersion
{
    /** @var array<string, mixed>|null */
    private ?array $resolved = null;

    public function __construct(private string $basePath, private string $buildPath) {}

    public static function make(): self
    {
        return new self(base_path(), public_path('build'));
    }

    /**
     * @return array{commit: string|null, short: string|null, date: string|null, subject: string|null, url: string|null, build: array{commit: string, short: string, dirty: bool}|null, stale: bool}
     */
    public function toArray(): array
    {
        if ($this->resolved !== null) {
            /** @var array{commit: string|null, short: string|null, date: string|null, subject: string|null, url: string|null, build: array{commit: string, short: string, dirty: bool}|null, stale: bool} */
            return $this->resolved;
        }

        $commit = $this->commit();
        $details = $commit !== null ? $this->details($commit) : ['date' => null, 'subject' => null];
        $build = $this->build();

        return $this->resolved = [
            'commit' => $commit,
            'short' => $commit !== null ? substr($commit, 0, 7) : null,
            'date' => $details['date'],
            'subject' => $details['subject'],
            'url' => $commit !== null && ($repository = $this->githubRepository()) !== null
                ? "https://github.com/{$repository}/commit/{$commit}"
                : null,
            'build' => $build,
            'stale' => $this->isStale($commit, $build),
        ];
    }

    public function stale(): bool
    {
        return $this->toArray()['stale'];
    }

    /**
     * The commit HEAD points at, from .git/HEAD and the ref files.
     */
    public function commit(): ?string
    {
        $git = $this->gitDirectory();

        if ($git === null || ! is_file($git.'/HEAD')) {
            return null;
        }

        $head = trim((string) file_get_contents($git.'/HEAD'));

        if (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return $head;
        }

        if (! str_starts_with($head, 'ref: ')) {
            return null;
        }

        $ref = substr($head, 5);

        // A worktree keeps its refs in the main repository.
        $common = is_file($git.'/commondir') ? $git.'/'.trim((string) file_get_contents($git.'/commondir')) : $git;

        foreach ([$git, $common] as $directory) {
            if (is_file($directory.'/'.$ref)) {
                $sha = trim((string) file_get_contents($directory.'/'.$ref));

                return preg_match('/^[0-9a-f]{40}$/', $sha) ? $sha : null;
            }
        }

        if (is_file($common.'/packed-refs')) {
            foreach (file($common.'/packed-refs', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^([0-9a-f]{40}) (.+)$/', $line, $match) && $match[2] === $ref) {
                    return $match[1];
                }
            }
        }

        return null;
    }

    /**
     * The commit's date and first line, from git when it may run. Kept per commit.
     *
     * @return array{date: string|null, subject: string|null}
     */
    private function details(string $commit): array
    {
        return Cache::rememberForever("app-version:{$commit}", function () use ($commit) {
            try {
                $result = Process::path($this->basePath)->timeout(5)
                    ->run(['git', 'log', '-1', '--format=%cI%x1f%s', $commit]);

                if ($result->successful() && str_contains($result->output(), "\x1f")) {
                    [$date, $subject] = explode("\x1f", trim($result->output()), 2);

                    return ['date' => $date, 'subject' => $subject];
                }
            } catch (Throwable) {
                // git is not installed, or running programs is not allowed.
            }

            return ['date' => null, 'subject' => null];
        });
    }

    /**
     * @return array{commit: string, short: string, dirty: bool}|null
     */
    public function build(): ?array
    {
        $file = $this->buildPath.'/version.json';

        if (! is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        $commit = is_array($data) ? ($data['commit'] ?? null) : null;

        if (! is_string($commit) || ! preg_match('/^[0-9a-f]{40}$/', $commit)) {
            return null;
        }

        return ['commit' => $commit, 'short' => substr($commit, 0, 7), 'dirty' => (bool) ($data['dirty'] ?? false)];
    }

    /**
     * The pages are older than the code: built from another commit, or before builds
     * recorded theirs. Not while the Vite dev server serves the pages, nor without git.
     *
     * @param  array{commit: string}|null  $build
     */
    private function isStale(?string $commit, ?array $build): bool
    {
        if ($commit === null || ! is_file($this->buildPath.'/manifest.json') || Vite::isRunningHot()) {
            return false;
        }

        return $build === null || $build['commit'] !== $commit;
    }

    /** "owner/name" when origin is on GitHub. */
    private function githubRepository(): ?string
    {
        $git = $this->gitDirectory();
        $common = $git !== null && is_file($git.'/commondir') ? $git.'/'.trim((string) file_get_contents($git.'/commondir')) : $git;
        $config = $common !== null && is_file($common.'/config') ? (string) file_get_contents($common.'/config') : '';

        if (! preg_match('/\[remote "origin"\][^\[]*?url = (\S+)/s', $config, $match)) {
            return null;
        }

        return preg_match('#github\.com[:/]([\w.-]+/[\w.-]+?)(?:\.git)?/?$#', $match[1], $repo) ? $repo[1] : null;
    }

    /** .git, or the folder a .git file points to (worktrees, submodules). */
    private function gitDirectory(): ?string
    {
        $path = $this->basePath.'/.git';

        if (is_dir($path)) {
            return $path;
        }

        if (is_file($path) && preg_match('/^gitdir: (.+)$/m', (string) file_get_contents($path), $match)) {
            $dir = trim($match[1]);

            return str_starts_with($dir, '/') ? $dir : $this->basePath.'/'.$dir;
        }

        return null;
    }
}
