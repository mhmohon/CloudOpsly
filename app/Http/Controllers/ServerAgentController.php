<?php

namespace App\Http\Controllers;

use App\Agents\AgentCatalog;
use App\Agents\AgentManager;
use App\Models\AiAgent;
use App\Models\Server;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * AI agents on a server: installing and removing them, and talking to them.
 *
 * Everything here is for owners and admins. An agent can read and change whatever its
 * user can, and with sudo the whole server, so a prompt is as powerful as a root login.
 */
class ServerAgentController extends Controller
{
    public function store(Request $request, Server $server, AgentManager $agents): RedirectResponse
    {
        $input = $request->validate([
            'kind' => ['required', 'string', Rule::in(AgentCatalog::KINDS)],
            'provider' => ['required', 'string', Rule::in(AgentCatalog::PROVIDERS)],
            'api_key' => ['required', 'string', 'regex:'.AgentCatalog::API_KEY_PATTERN],
            'sudo' => ['boolean'],
        ], [
            'api_key.regex' => "That doesn't look like an API key. Paste the whole key, without spaces or quotes.",
        ]);

        if (($refusal = $agents->installRefusal($server, $input['kind'], $input['provider'])) !== null) {
            throw ValidationException::withMessages(['kind' => $refusal]);
        }

        $agent = $agents->install($server, $input['kind'], $input['provider'], $input['api_key'], (bool) ($input['sudo'] ?? false), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Installing {$agent->label()} on {$server->name}. It takes a minute or two."]);

        return back();
    }

    public function destroy(Request $request, Server $server, AiAgent $agent, AgentManager $agents): RedirectResponse
    {
        abort_unless($agent->server_id === $server->id, 404);

        if (($refusal = $agents->removeRefusal($agent)) !== null) {
            throw ValidationException::withMessages(['agent' => $refusal]);
        }

        $agents->remove($agent, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => "Removing {$agent->label()} from {$server->name}."]);

        return back();
    }

    public function prompt(Request $request, Server $server, AiAgent $agent, AgentManager $agents): RedirectResponse
    {
        abort_unless($agent->server_id === $server->id, 404);

        $prompt = trim((string) $request->validate([
            'prompt' => ['required', 'string', 'max:'.AgentManager::MAX_PROMPT],
        ])['prompt']);

        if ($prompt === '') {
            throw ValidationException::withMessages(['prompt' => 'Type a message first.']);
        }

        if (($refusal = $agents->promptRefusal($agent)) !== null) {
            throw ValidationException::withMessages(['prompt' => $refusal]);
        }

        $agents->prompt($agent, $prompt, $request->user());

        return back();
    }

    public function newConversation(Server $server, AiAgent $agent, AgentManager $agents): RedirectResponse
    {
        abort_unless($agent->server_id === $server->id, 404);

        if (($refusal = $agents->promptRefusal($agent)) !== null) {
            throw ValidationException::withMessages(['prompt' => $refusal]);
        }

        $agents->newConversation($agent);

        return back();
    }

    /**
     * OpenClaw's gateway secret, which its web chat asks for.
     */
    public function token(Server $server, AiAgent $agent): JsonResponse
    {
        abort_unless($agent->server_id === $server->id && $agent->gateway_token !== null, 404);

        return response()->json(['token' => $agent->gateway_token]);
    }
}
