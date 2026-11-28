<?php

namespace App\Scripts;

use Illuminate\Contracts\Support\Htmlable;
use Stringable;

/**
 * A value that prints as one shell-quoted word, in both {{ }} and {!! !!}.
 */
final readonly class ShellArg implements Htmlable, Stringable
{
    public function __construct(public string $value) {}

    public function toHtml(): string
    {
        return escapeshellarg($this->value);
    }

    public function __toString(): string
    {
        return $this->toHtml();
    }
}
