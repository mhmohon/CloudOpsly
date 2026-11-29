<?php

namespace App\Tasks;

/**
 * Collects streamed output and picks out `::step::` and `::warn::` marker lines,
 * which can arrive split across chunks. Markers come back in the order printed,
 * since a warning belongs to the step running at that moment.
 *
 * Progress lines that a command redraws in place (git ends them with a carriage
 * return) are kept as one line showing the latest state, as a terminal would.
 */
final class OutputCollector
{
    public string $output = '';

    private string $partialLine = '';

    /** A carriage return was the last thing seen, so the next text decides what it meant. */
    private bool $returned = false;

    /**
     * @return list<array{0: 'step'|'warn', 1: string}> markers completed in this chunk
     */
    public function push(string $chunk): array
    {
        $this->append($chunk);

        $lines = explode("\n", $this->partialLine.$chunk);
        $this->partialLine = array_pop($lines);

        return $this->markersIn($lines);
    }

    /**
     * @return list<array{0: 'step'|'warn', 1: string}> markers on the final line, which had no trailing newline
     */
    public function finish(): array
    {
        $lines = [$this->partialLine];
        $this->partialLine = '';

        return $this->markersIn($lines);
    }

    /**
     * Add to the output. Text after a carriage return replaces the line it is on,
     * unless a newline follows directly (a Windows-style line ending).
     */
    private function append(string $chunk): void
    {
        foreach (explode("\r", $chunk) as $index => $part) {
            $this->returned = $this->returned || $index > 0;

            if ($part === '') {
                continue;
            }

            if ($this->returned && $part[0] !== "\n") {
                $lineStart = strrpos($this->output, "\n");
                $this->output = $lineStart === false ? '' : substr($this->output, 0, $lineStart + 1);
            }

            $this->returned = false;
            $this->output .= $part;
        }
    }

    /**
     * @param  list<string>  $lines
     * @return list<array{0: 'step'|'warn', 1: string}>
     */
    private function markersIn(array $lines): array
    {
        $markers = [];

        foreach ($lines as $line) {
            // A marker may follow redrawn progress on the same line.
            $redrawn = strrpos(rtrim($line, "\r"), "\r");
            $line = $redrawn === false ? $line : substr($line, $redrawn + 1);

            if (str_starts_with($line, '::step:: ')) {
                $markers[] = ['step', trim(substr($line, 9))];
            } elseif (str_starts_with($line, '::warn::')) {
                $markers[] = ['warn', trim(substr($line, 8))];
            }
        }

        return $markers;
    }
}
