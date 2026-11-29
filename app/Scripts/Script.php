<?php

namespace App\Scripts;

use InvalidArgumentException;

/**
 * A rendered Bash script, ready to run on a server.
 *
 * Templates live in resources/views/scripts. Every string or number passed in
 * is shell-escaped before the template sees it, so `{{ $domain }}` is always
 * a single safe shell word. Wrap a value in Script::raw() only for text that
 * the panel itself wrote, never for user input.
 */
final readonly class Script
{
    private function __construct(public string $contents) {}

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    public static function render(string $view, array $data = []): self
    {
        $contents = view($view, array_map(self::escape(...), $data))->render();

        return new self(str_replace("\r\n", "\n", $contents));
    }

    public static function raw(string $value): RawShell
    {
        return new RawShell($value);
    }

    /**
     * The step names this script will announce, in order.
     *
     * Read from `step "..."` and `if step "..."; then` lines, so they must be literal strings.
     *
     * @return list<string>
     */
    public function plannedSteps(): array
    {
        preg_match_all('/^\s*(?:if\s+)?step\s+(["\'])(.+?)\1\s*(?:;\s*then)?\s*$/m', $this->contents, $matches);

        return array_values(array_unique($matches[2]));
    }

    private static function escape(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_bool($value), $value instanceof RawShell, $value instanceof ShellArg => $value,
            is_string($value), is_int($value), is_float($value) => new ShellArg((string) $value),
            is_array($value) => array_map(self::escape(...), $value),
            default => throw new InvalidArgumentException(
                'Script values must be strings, numbers, booleans, arrays or Script::raw(); got '.get_debug_type($value).'.'
            ),
        };
    }
}
