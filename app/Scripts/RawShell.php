<?php

namespace App\Scripts;

use Illuminate\Contracts\Support\Htmlable;
use Stringable;

/**
 * Text placed into a script as-is. Only for content the panel generated itself.
 */
final readonly class RawShell implements Htmlable, Stringable
{
    public function __construct(public string $value) {}

    public function toHtml(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
