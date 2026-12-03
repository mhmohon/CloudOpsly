<?php

namespace App\Http\Controllers;

use App\GitHub\AppSetup;
use App\GitHub\GitHubClient;
use App\GitHub\GitHubException;
use App\Models\GithubApp;
use App\Models\GithubInstallation;
use App\Models\Setting;
use App\Models\Site;
use App\Models\Workspace;
use App\Sites\RepositoryInspector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class GitHubController extends Controller
{
    public function show(Request $request): Response
    {
        $app = GithubApp::current();

        return Inertia::render('settings/github', [
            'publicUrl' => Setting::publicUrl(),
            // The public URL is the whole panel's, so only the primary workspace's admins change it.
            'canEditPublicUrl' => $request->user()?->isPanelAdmin() === true,
            'appUrl' => rtrim((string) config('app.url'), '/'),
            'app' => $app?->only('name', 'slug', 'owner_login', 'html_url'),
            'installUrl' => $app !== null ? AppSetup::installUrl($app) : null,
            'installations' => GithubInstallation::query()->orderBy('account_login')->get()
                ->map(fn (GithubInstallation $i) => $i->only('id', 'account_login', 'account_type', 'avatar_url', 'repository_selection')),
            'webhookUrl' => (Setting::publicUrl() ?? rtrim((string) config('app.url'), '/')).'/webhooks/github',
            // Whether GitHub can reach the panel, and whether the app was given a webhook.
            'reachable' => AppSetup::reachable(Setting::publicUrl() ?? (string) config('app.url')),
            'hasWebhook' => $app !== null && $app->webhook_secret !== '',
            // Apps made before deploy results and CI checks were added lack their permissions.
            'missingPermissions' => array_values(array_unique(GithubInstallation::query()->get()
                ->flatMap(fn (GithubInstallation $i) => AppSetup::missingPermissions($i))->all())),
            'permissionsUrl' => $app !== null ? AppSetup::permissionsUrl($app) : null,
        ]);
    }

    public function updatePublicUrl(Request $request, GitHubClient $github): RedirectResponse
    {
        $url = $request->validate([
            'public_url' => ['nullable', 'url:https', 'max:255'],
        ], ['public_url.url' => 'Use a full https:// address, such as https://panel.example.com.'])['public_url'];

        Setting::put(Setting::PUBLIC_URL, $url === null ? null : rtrim($url, '/'));

        $message = 'Public URL saved.';

        // Every workspace's app sends its webhooks to the panel's public URL.
        foreach (GithubApp::query()->withoutGlobalScope('workspace')->when(GithubApp::current(), fn ($query, GithubApp $mine) => $query->whereKeyNot($mine->id))->get() as $other) {
            if ($url !== null && $other->webhook_secret !== '') {
                try {
                    $github->updateWebhookUrl($other, rtrim($url, '/').'/webhooks/github', null);
                } catch (GitHubException $e) {
                    Log::warning('Could not update a GitHub App\'s webhook address.', ['app' => $other->slug, 'exception' => $e]);
                }
            }
        }

        $app = GithubApp::current();

        if ($app !== null && $url !== null) {
            // An app made while the panel was on localhost has no webhook, and so no secret yet.
            $newSecret = $app->webhook_secret === '' ? Str::random(40) : null;

            try {
                $github->updateWebhookUrl($app, rtrim($url, '/').'/webhooks/github', $newSecret);

                if ($newSecret !== null) {
                    $app->update(['webhook_secret' => $newSecret]);
                    $message = 'Public URL saved. One step left on GitHub: in the app\'s settings, tick Active under Webhook and Push under Subscribe to events.';
                } else {
                    $message = 'Public URL saved, and GitHub now sends push events there.';
                }
            } catch (GitHubException $e) {
                Inertia::flash('toast', ['type' => 'error', 'message' => 'Saved, but GitHub\'s webhook address could not be updated: '.$e->getMessage()]);

                return back();
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    /**
     * A page that posts the App manifest to GitHub as soon as it loads.
     */
    public function register(Request $request, AppSetup $setup): Response
    {
        $organization = $request->validate([
            'organization' => ['nullable', 'string', 'max:39', 'regex:/^[A-Za-z0-9-]+$/'],
        ])['organization'] ?? null;

        $state = Str::random(40);
        $request->session()->put('github_manifest_state', $state);

        return Inertia::render('settings/github-register', [
            'action' => AppSetup::registrationUrl($organization, $state),
            'manifest' => json_encode($setup->manifest()),
        ]);
    }

    public function callback(Request $request, AppSetup $setup): RedirectResponse
    {
        $expected = $request->session()->pull('github_manifest_state');

        if (! is_string($expected) || ! hash_equals($expected, (string) $request->query('state'))) {
            Inertia::flash('toast', ['type' => 'error', 'message' => 'That GitHub response did not match a request from this panel. Start again.']);

            return to_route('github.show');
        }

        try {
            $app = $setup->complete((string) $request->query('code'));
        } catch (GitHubException $e) {
            Log::warning('GitHub App manifest conversion failed: '.$e->getMessage());
            $reason = str_contains($e->getMessage(), 'could not find')
                ? 'GitHub\'s confirmation expired or was already used.'
                : $e->getMessage();
            Inertia::flash('toast', ['type' => 'error', 'message' => "GitHub created the app but the panel could not collect its keys. {$reason} Delete the half-made app under GitHub → Settings → Developer settings → GitHub Apps, then click Create GitHub App again."]);

            return to_route('github.show');
        }

        // Next: choose which repositories the App can see.
        return redirect()->away(AppSetup::installUrl($app));
    }

    /**
     * GitHub sends the browser here after the App is installed or its repositories change.
     */
    /**
     * Connect an App that was created by hand on GitHub instead of through the manifest flow.
     */
    public function import(Request $request, GitHubClient $github, AppSetup $setup): RedirectResponse
    {
        abort_if(GithubApp::current() !== null, 409, 'A GitHub App is already connected.');

        $input = $request->validate([
            'client_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'private_key' => ['required', 'file', 'max:16'],
            'webhook_secret' => ['required', 'string', 'min:16', 'max:255'],
        ], [
            'client_id.regex' => 'Copy the Client ID from the app\'s General page, such as Iv23liAbCdEf.',
            'private_key.required' => 'Choose the .pem file GitHub downloaded when you generated a private key.',
            'webhook_secret.min' => 'Use the same long secret you entered on GitHub (at least 16 characters).',
        ]);

        $pem = (string) $request->file('private_key')?->get();

        if (openssl_pkey_get_private($pem) === false) {
            return back()->withErrors(['private_key' => 'That file is not a private key. Use the .pem file from "Generate a private key".']);
        }

        try {
            $about = $github->describeApp(trim($input['client_id']), $pem);
        } catch (GitHubException $e) {
            return back()->withErrors(['client_id' => 'GitHub did not accept this Client ID and private key together: '.$e->getMessage()]);
        }

        $app = GithubApp::create([
            'app_id' => $about['id'],
            'slug' => $about['slug'],
            'name' => $about['name'],
            'client_id' => trim($input['client_id']),
            'client_secret' => '',
            'private_key' => $pem,
            'webhook_secret' => $input['webhook_secret'],
            'owner_login' => $about['owner_login'],
            'html_url' => $about['html_url'],
        ]);

        try {
            $count = $setup->syncInstallations($app);
            Inertia::flash('toast', ['type' => 'success', 'message' => "Connected {$app->name}".($count > 0 ? " and {$count} account".($count === 1 ? '' : 's') : '. Now install it on your account').'.']);
        } catch (GitHubException) {
            Inertia::flash('toast', ['type' => 'success', 'message' => "Connected {$app->name}. Now install it on your account."]);
        }

        return to_route('github.show');
    }

    public function installed(AppSetup $setup): RedirectResponse
    {
        return $this->sync($setup);
    }

    public function sync(AppSetup $setup): RedirectResponse
    {
        $app = GithubApp::current();

        if ($app === null) {
            return to_route('github.show');
        }

        try {
            $count = $setup->syncInstallations($app);
            Inertia::flash('toast', ['type' => 'success', 'message' => "Connected to {$count} GitHub account".($count === 1 ? '' : 's').'.']);
        } catch (GitHubException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        }

        return to_route('github.show');
    }

    public function disconnect(): RedirectResponse
    {
        abort_if(Site::query()->whereNotNull('github_installation_id')->exists(), 409, 'Sites still deploy through this GitHub App.');

        GithubInstallation::query()->delete();
        GithubApp::query()->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'The panel forgot the GitHub App. Delete it on GitHub as well if you no longer need it.']);

        return to_route('github.show');
    }

    /* JSON endpoints used by the new-site form ---------------------------- */

    public function repositories(GitHubClient $github): JsonResponse
    {
        $repositories = Cache::remember(GitHubClient::repositoriesCacheKey(Workspace::requireCurrentId()), 300, function () use ($github) {
            $all = [];

            foreach (GithubInstallation::all() as $installation) {
                foreach ($github->repositories($installation) as $repo) {
                    $all[] = [...$repo, 'installation_id' => $installation->id, 'account' => $installation->account_login];
                }
            }

            usort($all, fn ($a, $b) => strcmp((string) $b['pushed_at'], (string) $a['pushed_at']));

            return $all;
        });

        return response()->json(['repositories' => $repositories]);
    }

    public function inspect(Request $request, RepositoryInspector $inspector, GitHubClient $github): JsonResponse
    {
        $input = $request->validate([
            'repository' => ['required', 'string', 'regex:/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/'],
            'installation_id' => ['nullable', 'integer', Rule::exists('github_installations', 'id')->where('workspace_id', Workspace::requireCurrentId())],
            'branch' => ['nullable', 'string', 'max:255'],
        ]);

        $installation = isset($input['installation_id']) ? GithubInstallation::query()->whereKey((int) $input['installation_id'])->first() : null;

        // Picking the same repository again within a few minutes costs no GitHub requests.
        $cacheKey = 'github:inspect:'.sha1(implode('|', [strtolower($input['repository']), $input['branch'] ?? '', $installation->id ?? 'public']));

        try {
            [$result, $branches] = Cache::remember($cacheKey, 600, fn () => [
                $inspector->inspect($input['repository'], $input['branch'] ?? null, $installation),
                $github->branches($input['repository'], $installation),
            ]);
        } catch (GitHubException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($result['private'] && $installation === null) {
            return response()->json(['message' => 'This repository is private. Give the GitHub App access to it, then pick it from the list.'], 422);
        }

        return response()->json([
            ...$result,
            'type' => $result['type']?->value,
            'database' => $result['database']?->value,
            'branches' => $branches,
        ]);
    }
}
