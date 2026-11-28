<?php

namespace App\Tasks;

/**
 * Collects streamed output and picks out `::step::` marker lines,
 * which can arrive split across chunks.
 */
final class OutputCollector
{
    public string $output = '';

    private string $partialLine = '';

    /**
     * @return list<string> step names announced in this chunk
     */
    public function push(string $chunk): array
    {
        $this->output .= $chunk;

        $lines = explode("\n", $this->partialLine.$chunk);
        $this->partialLine = array_pop($lines);

        return $this->stepsIn($lines);
    }

    /**
     * @return list<string> step names on the final line, which had no trailing newline
     */
    public function finish(): array
    {
        $lines = [$this->partialLine];
        $this->partialLine = '';

        return $this->stepsIn($lines);
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function stepsIn(array $lines): array
    {
        $steps = [];

        foreach ($lines as $line) {
            if (str_starts_with($line, '::step:: ')) {
                $steps[] = trim(substr($line, 9));
            }
        }

        return $steps;
    }
}
