<?php

namespace App\Http\Controllers;

use App\Enums\SiteStatus;
use App\GitHub\AppSetup;
use App\GitHub\GitHubException;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\Site;
use App\Sites\Deployer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives GitHub's push and installation events. Nothing is trusted before the
 * signature matches the App's webhook secret.
 */
class GitHubWebhookController extends Controller
{
    public function __invoke(Request $request, Deployer $deployer, AppSetup $setup): JsonResponse
    {
        $app = GithubApp::current();
        $signature = (string) $request->header('X-Hub-Signature-256');

        if ($app === null || $app->webhook_secret === '' || ! self::validSignature($request->getContent(), $signature, $app->webhook_secret)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $event = (string) $request->header('X-GitHub-Event');
        $payload = self::payload($request);

        return match ($event) {
            'ping' => response()->json(['message' => 'pong']),
            'push' => $this->push($payload, $deployer),
            'installation', 'installation_repositories' => $this->installation($app, $setup),
            default => response()->json(['message' => "Ignored {$event}."]),
        };
    }

    public static function validSignature(string $payload, string $header, string $secret): bool
    {
        return str_starts_with($header, 'sha256=')
            && hash_equals('sha256='.hash_hmac('sha256', $payload, $secret), $header);
    }

    /**
     * The event body, whether GitHub sent it as JSON or as a form field named payload.
     *
     * @return array<string, mixed>
     */
    private static function payload(Request $request): array
    {
        $decoded = json_decode($request->getContent(), true);

        if (! is_array($decoded)) {
            $decoded = json_decode((string) $request->input('payload'), true);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function push(array $payload, Deployer $deployer): JsonResponse
    {
        $ref = (string) data_get($payload, 'ref');

        if (data_get($payload, 'deleted') === true || ! str_starts_with($ref, 'refs/heads/')) {
            return response()->json(['message' => 'Not a branch push.', 'deployments' => 0]);
        }

        $branch = substr($ref, strlen('refs/heads/'));
        $repository = (string) data_get($payload, 'repository.full_name');

        $sites = Site::query()
            ->whereRaw('lower(repository) = ?', [strtolower($repository)])
            ->where('branch', $branch)
            ->where('auto_deploy', true)
            ->where('status', SiteStatus::Active)
            ->get();

        $commit = [
            'sha' => (string) data_get($payload, 'after'),
            'message' => strtok((string) data_get($payload, 'head_commit.message'), "\n") ?: '',
            'author' => (string) data_get($payload, 'head_commit.author.name'),
        ];

        foreach ($sites as $site) {
            $deployer->deploy($site, Deployment::TRIGGER_PUSH, null, $commit);
        }

        return response()->json(['message' => "Deploying {$sites->count()} site(s).", 'deployments' => $sites->count()], 202);
    }

    private function installation(GithubApp $app, AppSetup $setup): JsonResponse
    {
        try {
            $setup->syncInstallations($app);
        } catch (GitHubException $e) {
            Log::warning('Could not sync GitHub installations after a webhook.', ['exception' => $e]);
        }

        return response()->json(['message' => 'Installations synced.']);
    }
}
