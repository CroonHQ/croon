<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Finds the line of a JSON path (`layout.0`, `fields.2.type`) in a JSON
 * text, so an error in a schema file can say where to look: PHP decodes
 * JSON without keeping positions. When the path does not reach a value (a
 * key that is missing), the line is that of the deepest value it reaches.
 * It reads only what leads to the path and assumes valid JSON; the text of
 * a file that does not decode has no lines to give.
 */
final class JsonLines
{
    private int $position = 0;

    private function __construct(private readonly string $json) {}

    public static function of(string $json, string $path): ?int
    {
        $locator = new self($json);
        $locator->skipSpace();

        if ($locator->position >= strlen($json)) {
            return null;
        }

        return $locator->lineOf($path === '' ? [] : explode('.', $path));
    }

    /**
     * @param  list<string>  $segments
     */
    private function lineOf(array $segments): int
    {
        $start = $this->position;
        $line = substr_count($this->json, "\n", 0, $start) + 1;

        if ($segments === []) {
            return $line;
        }

        [$segment] = $segments;
        $rest = array_slice($segments, 1);

        if ($this->json[$start] === '{') {
            ++$this->position;

            while ($this->nextEntry('}')) {
                $key = $this->string();
                $this->skipSpace();
                ++$this->position;
                $this->skipSpace();

                if ($key === $segment) {
                    return $this->lineOf($rest);
                }

                $this->skipValue();
            }
        } elseif ($this->json[$start] === '[') {
            ++$this->position;

            for ($index = 0; $this->nextEntry(']'); ++$index) {
                if ((string) $index === $segment) {
                    return $this->lineOf($rest);
                }

                $this->skipValue();
            }
        }

        return $line;
    }

    /**
     * Moves to the next entry of an object or array, past a comma; false at
     * its end.
     */
    private function nextEntry(string $end): bool
    {
        $this->skipSpace();

        if (($this->json[$this->position] ?? $end) === ',') {
            ++$this->position;
            $this->skipSpace();
        }

        return ($this->json[$this->position] ?? $end) !== $end;
    }

    private function string(): string
    {
        $start = $this->position;
        $this->skipString();
        $decoded = json_decode(substr($this->json, $start, $this->position - $start));

        return is_string($decoded) ? $decoded : '';
    }

    private function skipString(): void
    {
        $length = strlen($this->json);

        for (++$this->position; $this->position < $length; ++$this->position) {
            if ($this->json[$this->position] === '\\') {
                ++$this->position;
            } elseif ($this->json[$this->position] === '"') {
                ++$this->position;

                return;
            }
        }
    }

    private function skipValue(): void
    {
        $length = strlen($this->json);
        $depth = 0;

        while ($this->position < $length) {
            $char = $this->json[$this->position];

            if ($char === '"') {
                $this->skipString();
            } else {
                if ($char === '{' || $char === '[') {
                    ++$depth;
                } elseif ($char === '}' || $char === ']') {
                    if ($depth === 0) {
                        return;
                    }

                    --$depth;
                } elseif ($char === ',' && $depth === 0) {
                    return;
                }

                ++$this->position;
            }

            if ($depth === 0 && in_array($char, ['"', '}', ']'], true)) {
                return;
            }
        }
    }

    private function skipSpace(): void
    {
        $this->position += strspn($this->json, " \t\r\n", $this->position);
    }
}
