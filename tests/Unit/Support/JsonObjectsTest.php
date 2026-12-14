<?php

declare(strict_types=1);

use Croon\Support\JsonObjects;

it('keeps every JSON value exactly through decoding, storing, and opening', function (string $json): void {
    $held = JsonObjects::decode($json, 64);
    $stored = json_decode(json_encode($held, JSON_THROW_ON_ERROR), true);

    expect($stored)->toBe($held)
        ->and(json_encode(JsonObjects::open($stored)))->toBe($json)
        ->and(JsonObjects::hold(JsonObjects::open($held)))->toBe($held);
})->with([
    '{}',
    '[]',
    '{"a":{},"b":[]}',
    '[{},[],{"0":"a"}]',
    '{"0":"a","1":"b"}',
    '{"1":"b","0":"a"}',
    '{"5":{"0":{}}}',
    '{"0":1,"name":2}',
    '{"$object":[]}',
    '{"$object":[["0","a"]]}',
    '{"":{}}',
    '"text"',
    '1.5',
]);

it('gives plain arrays as decoding to arrays does', function (string $json): void {
    expect(JsonObjects::plain(JsonObjects::decode($json, 64)))->toBe(json_decode($json, true));
})->with(['{}', '{"a":{"0":{}}}', '{"1":"b","0":"a"}', '{"$object":[["0","a"]]}', "{\"\\u0000a\":{}}"]);

it('leaves stored values that only look like a held object alone', function (mixed $value): void {
    expect(JsonObjects::open($value))->toBe($value)
        ->and(JsonObjects::plain($value))->toBe($value);
})->with([
    [['$object' => 'text']],
    [['$object' => [['a']]]],
    [['$object' => [[1, 'a']]]],
    [['$object' => [], 'other' => 1]],
]);
