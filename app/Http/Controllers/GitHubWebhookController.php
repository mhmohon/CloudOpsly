<?php

namespace App\Http\Controllers;

use App\Enums\DeploymentStatus;
use App\Enums\SiteStatus;
use App\GitHub\AppSetup;
use App\GitHub\GitHubException;
use App\Jobs\EvaluateChecks;
use App\Models\Deployment;
use App\Models\GithubApp;
use App\Models\Site;
use App\Monitoring\Alerts;
use App\Monitoring\MissedPushes;
use App\Sites\AutoDeployCheck;
use App\Sites\Deployer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives GitHub's push, CI and installation events for every workspace's App. Nothing is
 * trusted before the signature matches one App's webhook secret, and that App's workspace
 * is the only one an event can touch.
 */
class GitHubWebhookController extends Controller
{
    public function __invoke(Request $request, Deployer $deployer, AppSetup $setup, Alerts $alerts): JsonResponse
    {
        $app = self::signedBy($request->getContent(), (string) $request->header('X-Hub-Signature-256'));

        if ($app === null) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $event = (string) $request->header('X-GitHub-Event');
        $payload = self::payload($request);

        return match ($event) {
            'ping' => response()->json(['message' => 'pong']),
            'push' => $this->push($app, $payload, $deployer, $alerts),
            'installation', 'installation_repositories' => $this->installation($app, $setup),
            'check_suite', 'status' => $this->checks($app, $event, $payload),
            default => response()->json(['message' => "Ignored {$event}."]),
        };
    }

    /**
     * The App whose webhook secret signed this body, if any.
     */
    public static function signedBy(string $payload, string $signature): ?GithubApp
    {
        return GithubApp::query()->withoutGlobalScope('workspace')->where('webhook_secret', '!=', '')->get()
            ->first(fn (GithubApp $app) => $app->webhook_secret !== '' && self::validSignature($payload, $signature, $app->webhook_secret));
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
    private function push(GithubApp $app, array $payload, Deployer $deployer, Alerts $alerts): JsonResponse
    {
        $ref = (string) data_get($payload, 'ref');

        if (data_get($payload, 'deleted') === true || ! str_starts_with($ref, 'refs/heads/')) {
            return response()->json(['message' => 'Not a branch push.', 'deployments' => 0]);
        }

        $branch = substr($ref, strlen('refs/heads/'));
        $repository = (string) data_get($payload, 'repository.full_name');

        $sites = Site::query()
            ->whereHas('server', fn ($query) => $query->inWorkspace((int) $app->workspace_id))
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
            $deployer->push($site, $commit);

            // The push got here, which is all the auto-deploy alerts were about.
            $alerts->resolve(AutoDeployCheck::alertKey($site));
            $alerts->resolve(MissedPushes::alertKey($site));
        }

        return response()->json(['message' => "Deploying {$sites->count()} site(s).", 'deployments' => $sites->count()], 202);
    }

    /**
     * CI finished something on a commit: look again at any deploy waiting for that commit's checks.
     *
     * @param  array<string, mixed>  $payload
     */
    private function checks(GithubApp $app, string $event, array $payload): JsonResponse
    {
        if ($event === 'check_suite' && data_get($payload, 'action') !== 'completed') {
            return response()->json(['message' => 'Ignored an unfinished check suite.']);
        }

        $sha = (string) ($event === 'status' ? data_get($payload, 'sha') : data_get($payload, 'check_suite.head_sha'));
        $repository = strtolower((string) data_get($payload, 'repository.full_name'));

        $waiting = Deployment::query()
            ->where('status', DeploymentStatus::Waiting)
            ->where('commit_sha', $sha)
            ->whereHas('site', fn ($query) => $query->whereRaw('lower(repository) = ?', [$repository])
                ->whereHas('server', fn ($query) => $query->inWorkspace((int) $app->workspace_id)))
            ->pluck('id');

        $waiting->each(fn (int $id) => EvaluateChecks::dispatch($id));

        return response()->json(['message' => "Checking {$waiting->count()} waiting deploy(s)."]);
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
