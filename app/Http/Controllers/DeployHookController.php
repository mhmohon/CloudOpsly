<?php

namespace App\Http\Controllers;

use App\Enums\SiteStatus;
use App\Models\Deployment;
use App\Models\Site;
use App\Sites\Deployer;
use Illuminate\Http\JsonResponse;

/**
 * The secret URL a CI job calls to deploy a site, usually after its tests pass:
 *
 *     curl -X POST https://panel.example.com/hooks/deploy/12/<token>
 *
 * It deploys the newest commit on the site's branch, without waiting for checks:
 * calling it is the signal that the checks are done.
 */
class DeployHookController extends Controller
{
    public function __invoke(int $site, string $token, Deployer $deployer): JsonResponse
    {
        $model = Site::query()->find($site);

        // The same answer for a wrong site and a wrong token, so neither can be guessed one at a time.
        if ($model === null || $model->deploy_hook_token === null || ! hash_equals($model->deploy_hook_token, $token)) {
            return response()->json(['message' => 'Unknown deploy hook.'], 404);
        }

        if ($model->status !== SiteStatus::Active || $model->repository === null) {
            return response()->json(['message' => 'The site is not ready to deploy.'], 409);
        }

        $deployment = $deployer->deploy($model, Deployment::TRIGGER_HOOK);

        return response()->json([
            'message' => "Deploying {$model->domain}.",
            'deployment' => $deployment->id,
        ], 202);
    }
}
