<?php

namespace App\Agents;

use InvalidArgumentException;

/**
 * The AI agents the panel can install with one click, and the model providers each can use.
 *
 * Every agent comes from npm and runs on a Node.js of its own under ROOT, so installing,
 * removing or switching the sites' Node.js versions never touches it.
 */
final class AgentCatalog
{
    public const KINDS = ['openclaw', 'claude-code', 'codex'];

    public const PROVIDERS = ['anthropic', 'openai'];

    /** Node.js, npm's global packages and nothing else of the agents' live here. */
    public const ROOT = '/opt/panel/agents';

    /** OpenClaw needs Node.js 24.16 or newer; nodejs.org's newest 24 release is used. */
    public const NODE_MAJOR = '24';

    /** OpenClaw's gateway listens on the loopback address only; reach it through SSH. */
    public const OPENCLAW_PORT = 18789;

    /** Keys from Anthropic and OpenAI: letters, digits and a few separators, never spaces or quotes. */
    public const API_KEY_PATTERN = '/^[A-Za-z0-9_\-.:]{20,400}$/';

    /**
     * @var array<string, array{label: string, package: string, bin: string, providers: list<string>, description: string}>
     */
    private const AGENTS = [
        'openclaw' => [
            'label' => 'OpenClaw',
            'package' => 'openclaw',
            'bin' => 'openclaw',
            'providers' => ['anthropic', 'openai'],
            'description' => 'An open-source personal assistant. Runs all the time as a gateway with its own web chat, and can be reached from chat apps.',
        ],
        'claude-code' => [
            'label' => 'Claude Code',
            'package' => '@anthropic-ai/claude-code',
            'bin' => 'claude',
            'providers' => ['anthropic'],
            'description' => "Anthropic's coding agent. Reads and edits files and runs commands on the server.",
        ],
        'codex' => [
            'label' => 'Codex CLI',
            'package' => '@openai/codex',
            'bin' => 'codex',
            'providers' => ['openai'],
            'description' => "OpenAI's coding agent. Reads and edits files and runs commands on the server.",
        ],
    ];

    /**
     * @return array{label: string, package: string, bin: string, providers: list<string>, description: string}
     */
    public static function get(string $kind): array
    {
        return self::AGENTS[$kind] ?? throw new InvalidArgumentException("Unknown agent [{$kind}].");
    }

    public static function label(string $kind): string
    {
        return self::get($kind)['label'];
    }

    /** The Linux user an agent runs as, one per agent so each has its own files, keys and sudo rule. */
    public static function user(string $kind): string
    {
        return match ($kind) {
            'openclaw' => 'agent-openclaw',
            'claude-code' => 'agent-claude',
            'codex' => 'agent-codex',
            default => throw new InvalidArgumentException("Unknown agent [{$kind}]."),
        };
    }

    public static function providerLabel(string $provider): string
    {
        return match ($provider) {
            'anthropic' => 'Anthropic',
            'openai' => 'OpenAI',
            default => throw new InvalidArgumentException("Unknown provider [{$provider}]."),
        };
    }

    /**
     * The environment variables that carry the key, as the agent reads it.
     *
     * @return list<string>
     */
    public static function keyVariables(string $kind, string $provider): array
    {
        return match (true) {
            $kind === 'codex' => ['CODEX_API_KEY', 'OPENAI_API_KEY'],
            $provider === 'anthropic' => ['ANTHROPIC_API_KEY'],
            default => ['OPENAI_API_KEY'],
        };
    }

    /**
     * Every agent with what the install form needs, for the page.
     *
     * @return list<array{kind: string, label: string, description: string, providers: list<array{value: string, label: string}>}>
     */
    public static function forPage(): array
    {
        return array_map(fn (string $kind) => [
            'kind' => $kind,
            'label' => self::AGENTS[$kind]['label'],
            'description' => self::AGENTS[$kind]['description'],
            'providers' => array_map(
                fn (string $provider) => ['value' => $provider, 'label' => self::providerLabel($provider)],
                self::AGENTS[$kind]['providers'],
            ),
        ], self::KINDS);
    }
}
