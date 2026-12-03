<?php

namespace App\Sites;

use App\Models\Server;
use App\Models\User;
use App\Servers\Remote;
use App\Ssh\KeyPair;
use App\Ssh\SshConnector;
use App\Ssh\SshException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * Deploy keys let a site read a private repository without the workspace's GitHub App:
 * the panel makes a key, and whoever owns the repository adds its public half under the
 * repository's Settings → Deploy keys, read-only. Nothing else on their GitHub is shared.
 *
 * A key is made before the site exists, so its access can be checked from the server
 * first. Until the site is created it waits in the cache, for the person who made it.
 */
final class DeployKey
{
    /** Minutes an unused key is kept while the new-site form is open. */
    public const PENDING_MINUTES = 120;

    /**
     * GitHub's SSH host keys, as GitHub publishes them. Git refuses any other host, so the
     * code cannot be fetched from someone pretending to be GitHub.
     */
    public const GITHUB_KNOWN_HOSTS = <<<'HOSTS'
github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl
github.com ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBEmKSENjQEezOmxkZMy7opKgwFB9nkt5YRrYMjNuG5N87uRgg6CLrbo5wAdT/y6v0mKV0U2w0WZ2YB/++Tpockg=
github.com ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQCj7ndNxQowgcQnjshcLrqPEiiphnt+VTTvDP6mHBL9j1aNUkY4Ue1gvwnGLVlOhGeYrnZaMgRK6+PKCUXaDbC7qtbW8gIkhL7aGCsOr/C56SJMy/BCZfxd1nWzAOxSDPgVsmerOBYfNqltV9/hWCqBywINIR+5dIg6JTJ72pcEpEjcYgXkE2YEFXV1JHnsKgbLWNlhScqb2UmyRkQyytRLtL+38TGxkxCflmO+5Z8CSSNY7GidjMIZ7Q4zMjA2n1nGrlTDkzwDCsw+wqFPGQA179cnfGWOWRVruj16z6XyvxvjJwbz0wQZ75XK5tKSb7FNyeIEs4TT4jk+S4dhPeAUC5y+bDYirYgM4GC7uEnztnZyaVWQ7B381AK4Qdrwt51ZqExKbQpTUNn+EjqoTwvqNj4kqx5QUCI0ThS/YkOxJCXmPUWZbhjpCg56i+2aB6CmK2JGhn57K5mj0MNdBXA4/WnwH6XoPWJzK5Nyu2zB3nAZp+S5hpQs+p1vN1/wsjk=
HOSTS;

    public function __construct(private SshConnector $ssh) {}

    /**
     * Make a key for a site that is about to be created.
     *
     * @return array{id: string, public_key: string}
     */
    public static function issue(User $user, string $repository): array
    {
        $keys = KeyPair::generate(Str::limit(Str::slug(config('app.name')), 20, '').'-deploy '.$repository);
        $id = (string) Str::uuid();

        Cache::put(self::cacheKey($id), Crypt::encryptString((string) json_encode([
            'user_id' => $user->id,
            'repository' => strtolower($repository),
            'private' => $keys->privateKey,
            'public' => $keys->publicKey,
        ])), now()->addMinutes(self::PENDING_MINUTES));

        return ['id' => $id, 'public_key' => $keys->publicKey];
    }

    /**
     * A key made by this person for this repository, or null when it expired or is someone else's.
     *
     * @return array{private: string, public: string}|null
     */
    public static function pending(string $id, User $user, string $repository): ?array
    {
        $stored = Cache::get(self::cacheKey($id));

        if (! is_string($stored)) {
            return null;
        }

        $key = json_decode(Crypt::decryptString($stored), true);

        if (! is_array($key) || ($key['user_id'] ?? null) !== $user->id || ($key['repository'] ?? null) !== strtolower($repository)) {
            return null;
        }

        return ['private' => (string) $key['private'], 'public' => (string) $key['public']];
    }

    public static function forget(string $id): void
    {
        Cache::forget(self::cacheKey($id));
    }

    /**
     * Where git reads the repository over SSH.
     */
    public static function sshUrl(string $repository): string
    {
        return "git@github.com:{$repository}.git";
    }

    /**
     * The page on GitHub where the key is added.
     */
    public static function addUrl(string $repository): string
    {
        return "https://github.com/{$repository}/settings/keys/new";
    }

    /**
     * Ask GitHub, from the server the site will run on, which branches the key can read.
     *
     * @return array{branches: list<string>, default_branch: string|null}
     *
     * @throws DeployKeyRefused when GitHub does not accept the key or the server cannot ask
     */
    public function branches(Server $server, string $privateKey, string $repository): array
    {
        $dir = '/tmp/panel-deploy-key-'.Str::lower(Str::random(12));

        try {
            $session = $this->ssh->connect($server);
        } catch (SshException $e) {
            throw new DeployKeyRefused('The panel could not reach the server to check: '.$e->getMessage());
        }

        try {
            $session->run('mkdir -m 700 '.escapeshellarg($dir), fn () => null, 15);
            $session->upload("{$dir}/key", rtrim($privateKey)."\n", 0600);
            $session->upload("{$dir}/known_hosts", self::GITHUB_KNOWN_HOSTS."\n", 0600);

            [$code, $output] = Remote::capture($session, 'GIT_SSH_COMMAND='.escapeshellarg(self::sshCommand($dir.'/key', $dir.'/known_hosts'))
                .' timeout 30 git ls-remote --symref '.escapeshellarg(self::sshUrl($repository)).' HEAD "refs/heads/*"', 45);
        } finally {
            // The key leaves the server again; the site's own copy is written when it deploys.
            try {
                $session->run('rm -rf '.escapeshellarg($dir), fn () => null, 15);
            } catch (Throwable) {
                // The folder is only readable by the login user, and /tmp is cleared on reboot.
            }

            $session->disconnect();
        }

        if ($code !== 0) {
            throw new DeployKeyRefused(match (true) {
                str_contains($output, 'command not found') => 'Git is not installed on the server yet. Wait until it is set up.',
                (bool) preg_match('/permission denied|repository not found|not appear to be a git repository/i', $output) => 'GitHub did not accept the key for '.$repository.'. Check that it is added under the repository\'s Settings → Deploy keys, then try again.',
                default => 'GitHub could not be asked from the server: '.trim(Str::limit($output, 300)),
            });
        }

        return self::parseBranches($output);
    }

    /**
     * The branches and default branch in `git ls-remote --symref` output.
     *
     * @return array{branches: list<string>, default_branch: string|null}
     */
    public static function parseBranches(string $output): array
    {
        $branches = [];
        $default = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('#^ref: refs/heads/(\S+)\s+HEAD$#', $line, $match)) {
                $default = $match[1];
            } elseif (preg_match('#^[0-9a-f]{40}\s+refs/heads/(\S+)$#', $line, $match)) {
                $branches[] = $match[1];
            }
        }

        sort($branches);

        return ['branches' => $branches, 'default_branch' => $default ?? ($branches[0] ?? null)];
    }

    /**
     * The ssh command git uses: only this key, and only GitHub's real host keys.
     */
    public static function sshCommand(string $keyPath, string $knownHostsPath): string
    {
        return "ssh -i {$keyPath} -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile={$knownHostsPath}";
    }

    private static function cacheKey(string $id): string
    {
        return "deploy-key:{$id}";
    }
}
