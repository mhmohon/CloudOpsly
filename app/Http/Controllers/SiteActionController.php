<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Enums\SiteType;
use App\Http\Requests\StoreSiteRequest;
use App\Jobs\CheckAutoDeploy;
use App\Models\Daemon;
use App\Models\Deployment;
use App\Models\Site;
use App\Sites\AutoDeployCheck;
use App\Sites\Deployer;
use App\Sites\Dns;
use App\Sites\SiteCreator;
use App\Sites\SiteManager;
use App\Sites\SiteNaming;
use App\Ssh\SshException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

class SiteActionController extends Controller
{
    public function deploy(Request $request, Site $site, Deployer $deployer): RedirectResponse
    {
        $this->ensureActive($site);
        abort_if($site->repository === null, 409, 'This site has no repository to deploy.');

        $deployer->deploy($site, Deployment::TRIGGER_MANUAL, $request->user());

        return back();
    }

    public function rollback(Request $request, Site $site, Deployment $deployment, Deployer $deployer): RedirectResponse
    {
        abort_unless($deployment->site_id === $site->id, 404);
        $this->ensureActive($site);

        try {
            $deployer->rollback($deployment, $request->user());
        } catch (InvalidArgumentException $e) {
            abort(409, $e->getMessage());
        }

        return back();
    }

    public function retrySetup(Request $request, Site $site, SiteCreator $creator): RedirectResponse
    {
        abort_unless($site->status === SiteStatus::Failed, 409, 'Only a site whose setup failed can be set up again.');

        $creator->setup($site, $request->user(), resume: true);

        return back();
    }

    public function issueSsl(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureActive($site);
        $manager->issueSsl($site, $request->user());

        return back();
    }

    /**
     * Rewrite the site's Nginx config from the panel's current template, which turns on
     * whatever the template gained since the site was set up, such as compression.
     */
    public function updateNginx(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureActive($site);
        abort_unless($site->server->status === ServerStatus::Active, 409, 'The server is not ready.');

        // A second click while one is waiting or running would only do the same work again.
        if (! $this->updatingNginx($site)) {
            $manager->updateNginx($site, $request->user());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Updating Nginx for {$site->domain}."]);

        return back();
    }

    /**
     * Turn compression of the site's text files on or off, and update Nginx to match.
     */
    public function compression(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        return $this->switchNginxSetting($request, $site, $manager, 'compression', 'compression');
    }

    /**
     * Turn keeping the site's built files in browsers on or off, and update Nginx to match.
     */
    public function browserCache(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        return $this->switchNginxSetting($request, $site, $manager, 'browser_cache', 'browser caching');
    }

    /**
     * What a domain's DNS records say, checked before the site moves to it.
     */
    public function dnsCheck(Request $request, Site $site, Dns $dns): JsonResponse
    {
        $domain = strtolower(trim((string) $request->query('domain')));

        if (preg_match(SiteNaming::DOMAIN_PATTERN, $domain) !== 1) {
            return response()->json(['message' => 'Enter a lower-case domain such as shop.example.com, without http://.'], 422);
        }

        return response()->json([
            'domain' => $domain,
            'server_ip' => $site->server->ip_address,
            'taken' => $domain !== $site->domain && SiteNaming::domainTaken($domain, except: $site),
            ...$dns->inspect($domain, $site->server->ip_address),
        ]);
    }

    public function changeDomain(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureActive($site);

        $domain = strtolower(trim((string) $request->input('domain')));
        $request->merge(['domain' => $domain]);

        $request->validate([
            'domain' => [
                'required', 'string', 'regex:'.SiteNaming::DOMAIN_PATTERN, Rule::notIn([$site->domain]),
                function (string $attribute, string $value, \Closure $fail) use ($site) {
                    if (SiteNaming::domainTaken($value, except: $site)) {
                        $fail('Another site already uses this domain.');
                    }
                },
            ],
        ], [
            'domain.regex' => 'Enter a lower-case domain such as shop.example.com, without http://.',
            'domain.not_in' => 'The site already uses this domain.',
        ]);

        $manager->changeDomain($site, $domain, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Moving the site to {$domain}. SSL is issued as soon as its DNS points to the server."]);

        return back();
    }

    public function updateSettings(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureEditable($site);

        $input = $request->validate([
            'branch' => [Rule::requiredIf($site->repository !== null), 'nullable', 'string', 'regex:'.StoreSiteRequest::BRANCH_PATTERN],
            'auto_deploy' => ['boolean'],
            'wait_for_checks' => ['boolean'],
            'deploy_script' => ['nullable', 'string', 'max:10000'],
            'aliases' => ['array', 'max:10'],
            'aliases.*' => ['string', 'distinct', 'regex:'.SiteNaming::DOMAIN_PATTERN, Rule::notIn([$site->domain]), Rule::unique('sites', 'domain')],
            'php_version' => [Rule::requiredIf($site->type->usesPhp()), 'nullable', Rule::in($site->server->phpVersions())],
            'node_version' => ['nullable', 'string', Rule::in($site->server->nodeVersions())],
            'web_directory' => ['nullable', 'string', 'max:100', 'regex:/^(?!.*\.\.)[A-Za-z0-9._\/-]*$/'],
            'spa_fallback' => ['boolean'],
            'redirect_aliases' => ['boolean'],
        ]);

        $site->fill([
            'branch' => $input['branch'] ?? $site->branch,
            'auto_deploy' => $request->boolean('auto_deploy') && $site->repository !== null && $site->github_installation_id !== null,
            'wait_for_checks' => $request->boolean('wait_for_checks') && $site->repository !== null && $site->github_installation_id !== null,
            'deploy_script' => $input['deploy_script'] ?? '',
            'aliases' => $input['aliases'] ?? [],
            'web_directory' => trim($input['web_directory'] ?? '', '/'),
            'spa_fallback' => $request->boolean('spa_fallback'),
            'redirect_aliases' => $request->boolean('redirect_aliases'),
        ]);

        // A new PHP version needs a new pool, which a fresh setup run creates.
        $phpChanged = $site->type->usesPhp() && ($input['php_version'] ?? null) !== $site->php_version;
        if ($phpChanged) {
            $site->php_version = $input['php_version'];
        }

        // A new Node.js version is linked into the site and its service by a fresh setup run too.
        $nodeChanged = $site->type === SiteType::Node && ($input['node_version'] ?? null) !== null
            && $input['node_version'] !== ($site->node_version ?? $site->server->defaultNodeVersion());
        if ($nodeChanged) {
            $site->node_version = $input['node_version'];
        }

        $nginxChanged = $site->isDirty(['aliases', 'web_directory', 'spa_fallback', 'redirect_aliases']);
        // New aliases on a site with HTTPS need the certificate reissued, or they answer with the wrong one.
        $aliasesChanged = $site->isDirty('aliases');
        $site->save();

        if ($site->auto_deploy && $site->wasChanged(['auto_deploy', 'branch'])) {
            CheckAutoDeploy::dispatch($site->id);
        }

        if ($site->status === SiteStatus::Failed) {
            // Nothing is live yet: the next setup run builds everything from the saved settings.
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. Try the setup again to use the new settings.']);
        } elseif ($phpChanged || $nodeChanged) {
            app(SiteCreator::class)->setup($site, $request->user());
            $runtime = $phpChanged ? "PHP {$site->php_version}" : "Node.js {$site->node_version}";
            Inertia::flash('toast', ['type' => 'success', 'message' => "Switching to {$runtime}. The site is set up again and redeployed."]);
        } elseif ($aliasesChanged && $site->ssl_status === 'issued') {
            $manager->updateAliases($site, $request->user());
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. Nginx is being updated and the certificate reissued for the new domains.']);
        } elseif ($nginxChanged) {
            $manager->updateNginx($site, $request->user());
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. Nginx is being updated.']);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved. Changes apply from the next deploy.']);
        }

        return back();
    }

    public function environment(Site $site, SiteManager $manager): JsonResponse
    {
        abort_unless($site->type->hasEnvironment(), 404);

        try {
            return response()->json(['contents' => $manager->readEnvironment($site)]);
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function runCommand(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureActive($site);

        $command = trim((string) $request->validate([
            'command' => ['required', 'string', 'max:2000'],
        ])['command']);
        abort_if($command === '', 422, 'Type a command to run.');

        $manager->runCommand($site, $command, $request->user());

        return back();
    }

    public function logs(Request $request, Site $site, SiteManager $manager): JsonResponse
    {
        $this->ensureEditable($site);

        $sources = array_column(SiteManager::logSources($site), 'key');
        $source = (string) $request->query('source', $sources[0]);
        abort_unless(in_array($source, $sources, true), 404);

        try {
            return response()->json($manager->readLog($site, $source));
        } catch (SshException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    public function updateEnvironment(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureEditable($site);
        abort_unless($site->type->hasEnvironment(), 404);

        $contents = $request->validate([
            'contents' => ['present', 'nullable', 'string', 'max:65000'],
            'clear_caches' => ['sometimes', 'boolean'],
            'cache_config' => ['sometimes', 'boolean'],
        ])['contents'] ?? '';
        $manager->writeEnvironment(
            $site,
            $contents,
            $request->user(),
            clearCaches: $request->boolean('clear_caches', true),
            cacheConfig: $request->boolean('cache_config', true),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => $site->status === SiteStatus::Failed
            ? 'Saving the environment. Try the setup again to use it.'
            : 'Saving the environment. Progress is in Recent activity.']);

        return back();
    }

    public function scheduler(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureActive($site);
        abort_unless($site->type === SiteType::Laravel, 404);

        $manager->setScheduler($site, $request->boolean('enabled'), $request->user());

        return back();
    }

    public function storeDaemon(Request $request, Site $site, SiteManager $manager): RedirectResponse
    {
        $this->ensureActive($site);
        abort_unless($site->type->usesReleases(), 404);

        $input = $request->validate([
            'command' => ['required', 'string', 'max:500', 'regex:/^[^\r\n]+$/'],
            'processes' => ['required', 'integer', 'between:1,20'],
        ]);

        $site->daemons()->create([...$input, 'status' => 'installing']);
        $manager->syncDaemons($site->fresh(), $request->user());

        return back();
    }

    public function destroyDaemon(Request $request, Site $site, Daemon $daemon, SiteManager $manager): RedirectResponse
    {
        abort_unless($daemon->site_id === $site->id, 404);
        $this->ensureActive($site);

        $daemon->delete();
        $manager->syncDaemons($site->fresh(), $request->user());

        return back();
    }

    /**
     * Turn on the deploy hook, or replace its URL so the old one stops working.
     */
    public function createDeployHook(Site $site): RedirectResponse
    {
        abort_if($site->repository === null, 409, 'This site has no repository to deploy.');

        $replacing = $site->deploy_hook_token !== null;
        $site->update(['deploy_hook_token' => Str::random(48)]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $replacing
            ? 'New deploy hook URL made. The old one no longer works.'
            : 'Deploy hook URL made.']);

        return back();
    }

    /**
     * Check now whether a push to the site's branch would reach the panel and deploy.
     */
    public function checkAutoDeploy(Site $site, AutoDeployCheck $check): JsonResponse
    {
        abort_if($site->repository === null, 409, 'This site has no repository.');

        return response()->json($check->record($site->load('installation')));
    }

    public function removeDeployHook(Site $site): RedirectResponse
    {
        $site->update(['deploy_hook_token' => null]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Deploy hook turned off.']);

        return back();
    }

    public function wordpressPassword(Site $site): JsonResponse
    {
        abort_unless($site->type === SiteType::WordPress, 404);

        return response()->json(['password' => $site->wordpress_admin_password]);
    }

    private function switchNginxSetting(Request $request, Site $site, SiteManager $manager, string $setting, string $name): RedirectResponse
    {
        $this->ensureActive($site);
        abort_unless($site->server->status === ServerStatus::Active, 409, 'The server is not ready.');
        abort_if($this->updatingNginx($site), 409, 'Wait until the Nginx update has finished.');

        $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = $request->boolean('enabled');

        $site->update([$setting => $enabled]);
        $manager->updateNginx($site, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => ($enabled ? 'Turning on' : 'Turning off')." {$name} for {$site->domain}."]);

        return back();
    }

    private function updatingNginx(Site $site): bool
    {
        $task = SiteManager::latestNginxTasks([$site->id])->first();

        return $task !== null && ! $task->status->isFinished();
    }

    private function ensureActive(Site $site): void
    {
        abort_unless($site->status === SiteStatus::Active, 409, 'Wait until the site has finished setting up.');
    }

    /**
     * Settings and the environment can also be changed after a failed setup,
     * since a wrong value in either is often what stopped it.
     */
    private function ensureEditable(Site $site): void
    {
        abort_unless(
            in_array($site->status, [SiteStatus::Active, SiteStatus::Failed], true),
            409,
            'Wait until the site has finished setting up.',
        );
    }
}
