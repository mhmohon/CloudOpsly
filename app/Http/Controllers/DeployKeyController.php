<?php

namespace App\Http\Controllers;

use App\Enums\ServerStatus;
use App\Http\Requests\StoreSiteRequest;
use App\Models\Server;
use App\Models\User;
use App\Sites\DeployKey;
use App\Sites\DeployKeyRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Used by the new-site form for a private repository the GitHub App cannot read: makes a
 * deploy key to add on GitHub, then checks from the server that GitHub accepts it.
 */
class DeployKeyController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'repository' => ['required', 'string', 'regex:'.StoreSiteRequest::REPOSITORY_PATTERN],
        ]);

        /** @var User $user */
        $user = $request->user();
        $key = DeployKey::issue($user, $input['repository']);

        return response()->json([
            ...$key,
            'add_url' => DeployKey::addUrl($input['repository']),
        ]);
    }

    public function check(Request $request, string $key, DeployKey $deployKeys): JsonResponse
    {
        $input = $request->validate([
            'repository' => ['required', 'string', 'regex:'.StoreSiteRequest::REPOSITORY_PATTERN],
            'server_id' => ['required', 'integer'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $pending = DeployKey::pending($key, $user, $input['repository']);

        if ($pending === null) {
            return response()->json(['message' => 'The deploy key has expired. Make a new one.'], 410);
        }

        // Only a ready server in the person's own workspace.
        $server = Server::query()->whereKey($input['server_id'])->where('status', ServerStatus::Active)->first();

        if ($server === null) {
            return response()->json(['message' => 'Choose a server that has finished setting up.'], 422);
        }

        try {
            $result = $deployKeys->branches($server, $pending['private'], $input['repository']);
        } catch (DeployKeyRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($result['branches'] === []) {
            return response()->json(['message' => 'GitHub accepted the key, but the repository has no branches yet. Push some code first.'], 422);
        }

        return response()->json($result);
    }
}
