<?php

namespace App\GitHub;

use App\Models\GithubApp;
use App\Models\GithubInstallation;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * Talks to the GitHub REST API as the panel's GitHub App.
 *
 * Repositories reached without an installation are read anonymously, which
 * works for public repositories only.
 */
class GitHubClient
{
    public const API = 'https://api.github.com';

    /** Installation tokens last an hour; reuse one for at most this long. */
    private const TOKEN_TTL_SECONDS = 50 * 60;

    /**
     * Exchange the one-time code from the manifest flow for the new App's credentials.
     *
     * @return array<string, mixed>
     */
    public function convertManifest(string $code): array
    {
        // Laravel sends "[]" for a body-less JSON post, which GitHub rejects: send an empty object.
        return $this->json($this->http()->withBody('{}', 'application/json')->post(self::API.'/app-manifests/'.rawurlencode($code).'/conversions'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function appInstallations(GithubApp $app): array
    {
        return $this->paginate($this->asApp($app), '/app/installations');
    }

    /**
     * Who an App is, asked as that App: proves the Client ID and private key belong together.
     *
     * @return array{id: int, slug: string, name: string, owner_login: string, html_url: string}
     */
    public function describeApp(string $clientId, string $privateKey): array
    {
        $app = new GithubApp(['client_id' => $clientId, 'private_key' => $privateKey]);
        $body = $this->json($this->http()->withToken(self::appJwt($app))->get(self::API.'/app'));

        return [
            'id' => (int) $body['id'],
            'slug' => (string) $body['slug'],
            'name' => (string) $body['name'],
            'owner_login' => (string) ($body['owner']['login'] ?? ''),
            'html_url' => (string) $body['html_url'],
        ];
    }

    public function updateWebhookUrl(GithubApp $app, string $url, ?string $secret = null): void
    {
        $this->json($this->asApp($app)->patch(self::API.'/app/hook/config', array_filter([
            'url' => $url,
            'content_type' => 'json',
            'secret' => $secret,
        ], fn ($value) => $value !== null)));
    }

    /**
     * Where the App's webhook sends events.
     */
    public function webhookUrl(GithubApp $app): string
    {
        return (string) ($this->json($this->asApp($app)->get(self::API.'/app/hook/config'))['url'] ?? '');
    }

    /**
     * The events the App is subscribed to, such as push.
     *
     * @return list<string>
     */
    public function appEvents(GithubApp $app): array
    {
        return array_values(array_map('strval', (array) ($this->json($this->asApp($app)->get(self::API.'/app'))['events'] ?? [])));
    }

    /**
     * The App's newest webhook deliveries, newest first.
     *
     * @return list<array{event: string, status: string, status_code: int, delivered_at: string}>
     */
    public function webhookDeliveries(GithubApp $app, int $count = 10): array
    {
        $deliveries = $this->json($this->asApp($app)->get(self::API.'/app/hook/deliveries', ['per_page' => $count]));

        return array_values(array_map(fn (array $delivery) => [
            'event' => (string) ($delivery['event'] ?? ''),
            'status' => (string) ($delivery['status'] ?? ''),
            'status_code' => (int) ($delivery['status_code'] ?? 0),
            'delivered_at' => (string) ($delivery['delivered_at'] ?? ''),
        ], array_filter($deliveries, 'is_array')));
    }

    /**
     * A one-hour token for cloning and reading this installation's repositories.
     */
    public function installationToken(GithubInstallation $installation): string
    {
        $key = 'github:installation-token:'.$installation->installation_id;
        $cached = Cache::get($key);

        if (is_string($cached)) {
            return Crypt::decryptString($cached);
        }

        $app = GithubApp::forWorkspace((int) $installation->workspace_id) ?? throw new GitHubException('The GitHub App has not been set up.');

        $token = (string) ($this->json(
            $this->asApp($app)->withBody('{}', 'application/json')->post(self::API."/app/installations/{$installation->installation_id}/access_tokens")
        )['token'] ?? '');

        if ($token === '') {
            throw new GitHubException('GitHub did not return an installation token.');
        }

        Cache::put($key, Crypt::encryptString($token), self::TOKEN_TTL_SECONDS);

        return $token;
    }

    /**
     * Where a workspace's list of repositories is cached for the new-site form.
     */
    public static function repositoriesCacheKey(int $workspaceId): string
    {
        return "github:repositories:{$workspaceId}";
    }

    public static function forgetRepositories(int $workspaceId): void
    {
        Cache::forget(self::repositoriesCacheKey($workspaceId));
    }

    public static function forgetInstallationToken(int $installationId): void
    {
        Cache::forget('github:installation-token:'.$installationId);
    }

    /**
     * The commit's check runs, from GitHub Actions and other CI apps.
     *
     * @return list<array{name: string, status: string, conclusion: string|null, app: string}>
     */
    public function checkRuns(string $fullName, string $sha, ?GithubInstallation $installation): array
    {
        $runs = [];

        foreach (range(1, 10) as $page) {
            $body = $this->json($this->request($installation)->get(self::API.'/repos/'.$fullName.'/commits/'.$sha.'/check-runs', [
                'per_page' => 100,
                'page' => $page,
            ]));

            foreach ($body['check_runs'] ?? [] as $run) {
                $runs[] = [
                    'name' => (string) ($run['name'] ?? ''),
                    'status' => (string) ($run['status'] ?? ''),
                    'conclusion' => isset($run['conclusion']) ? (string) $run['conclusion'] : null,
                    'app' => (string) ($run['app']['slug'] ?? ''),
                ];
            }

            if (count($body['check_runs'] ?? []) < 100) {
                break;
            }
        }

        return $runs;
    }

    /**
     * The newest commit status for each context, from CI services that report statuses instead of check runs.
     *
     * @return list<array{context: string, state: string}>
     */
    public function commitStatuses(string $fullName, string $sha, ?GithubInstallation $installation): array
    {
        $body = $this->json($this->request($installation)->get(self::API.'/repos/'.$fullName.'/commits/'.$sha.'/status', ['per_page' => 100]));

        return array_values(array_map(fn (array $status) => [
            'context' => (string) ($status['context'] ?? ''),
            'state' => (string) ($status['state'] ?? ''),
        ], array_filter($body['statuses'] ?? [], 'is_array')));
    }

    /**
     * Set a commit status: the tick or cross GitHub shows beside a commit.
     */
    public function createCommitStatus(string $fullName, string $sha, GithubInstallation $installation, string $state, string $context, string $description, ?string $targetUrl): void
    {
        $this->json($this->asInstallation($installation)->post(self::API.'/repos/'.$fullName.'/statuses/'.$sha, array_filter([
            'state' => $state,
            'context' => $context,
            'description' => mb_substr($description, 0, 140),
            'target_url' => $targetUrl,
        ], fn ($value) => $value !== null)));
    }

    /**
     * Record a deployment of a commit to an environment. Returns GitHub's id for it.
     */
    public function createDeployment(string $fullName, string $sha, GithubInstallation $installation, string $environment, string $description): int
    {
        $body = $this->json($this->asInstallation($installation)->post(self::API.'/repos/'.$fullName.'/deployments', [
            'ref' => $sha,
            'environment' => $environment,
            'description' => mb_substr($description, 0, 140),
            // The panel checks CI itself when the site asks for it; GitHub must not refuse or merge.
            'auto_merge' => false,
            'required_contexts' => [],
            'production_environment' => true,
        ]));

        return (int) ($body['id'] ?? 0);
    }

    public function createDeploymentStatus(string $fullName, int $deploymentId, GithubInstallation $installation, string $state, string $description, ?string $logUrl, ?string $environmentUrl): void
    {
        $this->json($this->asInstallation($installation)->post(self::API.'/repos/'.$fullName.'/deployments/'.$deploymentId.'/statuses', array_filter([
            'state' => $state,
            'description' => mb_substr($description, 0, 140),
            'log_url' => $logUrl,
            'environment_url' => $environmentUrl,
            'auto_inactive' => true,
        ], fn ($value) => $value !== null)));
    }

    /**
     * @return list<array{full_name: string, private: bool, default_branch: string, pushed_at: string|null}>
     */
    public function repositories(GithubInstallation $installation): array
    {
        $repositories = [];

        foreach (range(1, 20) as $page) {
            $body = $this->json($this->asInstallation($installation)->get(self::API.'/installation/repositories', [
                'per_page' => 100,
                'page' => $page,
            ]));

            foreach ($body['repositories'] ?? [] as $repo) {
                $repositories[] = [
                    'full_name' => (string) $repo['full_name'],
                    'private' => (bool) $repo['private'],
                    'default_branch' => (string) $repo['default_branch'],
                    'pushed_at' => $repo['pushed_at'] ?? null,
                    'language' => $repo['language'] ?? null,
                    'description' => $repo['description'] ?? null,
                ];
            }

            if (count($body['repositories'] ?? []) < 100) {
                break;
            }
        }

        return $repositories;
    }

    /**
     * @return array{full_name: string, private: bool, default_branch: string}
     */
    public function repository(string $fullName, ?GithubInstallation $installation): array
    {
        $response = $this->request($installation)->get(self::API.'/repos/'.$fullName);

        // Without the App, GitHub answers "not found" for private repositories too.
        if ($response->status() === 404) {
            throw new GitHubException($installation === null
                ? "GitHub has no public repository called {$fullName}. If it is private, connect the GitHub App in Settings → GitHub and give it access, then pick it from your repositories."
                : "The GitHub App cannot see {$fullName}. Give it access to this repository on GitHub, then press Sync in Settings → GitHub.");
        }

        $repo = $this->json($response);

        return [
            'full_name' => (string) $repo['full_name'],
            'private' => (bool) $repo['private'],
            'default_branch' => (string) $repo['default_branch'],
        ];
    }

    /**
     * @return list<string>
     */
    public function branches(string $fullName, ?GithubInstallation $installation): array
    {
        return array_map(
            fn (array $branch) => (string) $branch['name'],
            $this->paginate($this->request($installation), '/repos/'.$fullName.'/branches'),
        );
    }

    /**
     * File and folder names at the root of a branch.
     *
     * @return list<string>
     */
    public function rootFiles(string $fullName, string $ref, ?GithubInstallation $installation): array
    {
        $items = $this->json($this->request($installation)->get(self::API.'/repos/'.$fullName.'/contents', ['ref' => $ref]));

        return array_values(array_map(fn (array $item) => (string) $item['name'], array_filter($items, 'is_array')));
    }

    /**
     * A file's contents, or null when it does not exist.
     */
    public function file(string $fullName, string $path, string $ref, ?GithubInstallation $installation): ?string
    {
        // Public files come from GitHub's raw file server, which does not count against the hourly API limit.
        if ($installation === null) {
            $raw = Http::withHeaders(['User-Agent' => 'cloud-panel'])->timeout(20)
                ->get('https://raw.githubusercontent.com/'.$fullName.'/'.str_replace('%2F', '/', rawurlencode($ref)).'/'.$path);

            if ($raw->status() === 404) {
                return null;
            }

            if ($raw->failed()) {
                throw new GitHubException("GitHub could not send {$path}: HTTP {$raw->status()}.");
            }

            return $raw->body();
        }

        $response = $this->request($installation)
            ->withHeaders(['Accept' => 'application/vnd.github.raw+json'])
            ->get(self::API.'/repos/'.$fullName.'/contents/'.$path, ['ref' => $ref]);

        if ($response->status() === 404) {
            return null;
        }

        $this->json($response, allowRaw: true);

        return $response->body();
    }

    /**
     * @return array{sha: string, message: string, author: string}
     */
    public function latestCommit(string $fullName, string $branch, ?GithubInstallation $installation): array
    {
        $commit = $this->json($this->request($installation)->get(self::API.'/repos/'.$fullName.'/commits/'.rawurlencode($branch)));

        return [
            'sha' => (string) $commit['sha'],
            'message' => (string) ($commit['commit']['message'] ?? ''),
            'author' => (string) ($commit['commit']['author']['name'] ?? ''),
        ];
    }

    /**
     * A short-lived JWT proving the request comes from the App.
     */
    public static function appJwt(GithubApp $app): string
    {
        $now = time();
        $segments = [
            self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            self::base64Url((string) json_encode([
                'iat' => $now - 60,
                'exp' => $now + 540,
                'iss' => $app->client_id,
            ])),
        ];

        if (! openssl_sign(implode('.', $segments), $signature, $app->private_key, OPENSSL_ALGO_SHA256)) {
            throw new GitHubException('Could not sign a token with the GitHub App\'s private key.');
        }

        $segments[] = self::base64Url($signature);

        return implode('.', $segments);
    }

    private static function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => 'cloud-panel',
            ])
            ->timeout(20);
    }

    private function asApp(GithubApp $app): PendingRequest
    {
        return $this->http()->withToken(self::appJwt($app));
    }

    private function asInstallation(GithubInstallation $installation): PendingRequest
    {
        return $this->http()->withToken($this->installationToken($installation));
    }

    private function request(?GithubInstallation $installation): PendingRequest
    {
        return $installation !== null ? $this->asInstallation($installation) : $this->http();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paginate(PendingRequest $request, string $path): array
    {
        $items = [];

        foreach (range(1, 20) as $page) {
            $batch = $this->json($request->get(self::API.$path, ['per_page' => 100, 'page' => $page]));
            $items = [...$items, ...array_values(array_filter($batch, 'is_array'))];

            if (count($batch) < 100) {
                break;
            }
        }

        return $items;
    }

    /**
     * @return array<mixed>
     */
    private function json(Response $response, bool $allowRaw = false): array
    {
        if ($response->failed()) {
            $message = $response->json('message') ?? $response->reason();

            if (in_array($response->status(), [403, 429], true) && $response->header('X-RateLimit-Remaining') === '0') {
                $reset = (int) $response->header('X-RateLimit-Reset');

                throw new GitHubException(
                    'GitHub\'s hourly limit for requests without the GitHub App is used up'
                    .($reset > 0 ? ' until '.now()->setTimestamp($reset)->format('H:i') : '')
                    .'. Connect the GitHub App in Settings → GitHub for a much higher limit.'
                );
            }

            throw new GitHubException(match ($response->status()) {
                401 => 'GitHub rejected the panel\'s credentials: '.$message,
                403 => 'GitHub refused the request: '.$message,
                404 => 'GitHub could not find it. For a private repository, make sure the GitHub App can access it.',
                default => 'GitHub returned an error: '.$message,
            });
        }

        if ($allowRaw) {
            return [];
        }

        $body = $response->json();

        return is_array($body) ? $body : [];
    }
}
