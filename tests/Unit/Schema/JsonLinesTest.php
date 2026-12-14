<?php

declare(strict_types=1);

use Croon\Schema\JsonLines;

const JSON_LINES_SAMPLE = <<<'JSON'
    {
        "apiKey": "news",
        "label": "Quotes \" and [brackets] {braces}",
        "fields": [
            {
                "id": "f_a",
                "settings": {"models": ["m_a", "m_b"]}
            },
            {
                "id": "f_b",
                "type": "text"
            }
        ],
        "escaped": 1,
        "layout": [
            "f_a",
            {"items": ["f_b"]}
        ]
    }
    JSON;

it('finds the line of a JSON path', function (string $path, int $line): void {
    expect(JsonLines::of(JSON_LINES_SAMPLE, $path))->toBe($line);
})->with([
    'the document' => ['', 1],
    'a key' => ['apiKey', 2],
    'an array' => ['fields', 4],
    'an item of an array' => ['fields.1', 9],
    'a key inside an item' => ['fields.1.type', 11],
    'past a value with quotes and brackets' => ['layout.0', 16],
    'nested on one line' => ['fields.0.settings.models.1', 7],
    'deep in the last item' => ['layout.1.items.0', 17],
    'an escaped key' => ['escaped', 14],
]);

it('gives the line of the deepest value a missing path reaches', function (): void {
    expect(JsonLines::of(JSON_LINES_SAMPLE, 'fields.1.missing'))->toBe(9)
        ->and(JsonLines::of(JSON_LINES_SAMPLE, 'fields.7'))->toBe(4)
        ->and(JsonLines::of(JSON_LINES_SAMPLE, 'apiKey.0'))->toBe(2);
});

it('has no line for an empty text', function (): void {
    expect(JsonLines::of('  ', 'apiKey'))->toBeNull();
});
