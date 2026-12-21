<?php

declare(strict_types=1);

use Qiick\Settings\Support\JsonText;

it('copies object members and array elements as stored JSON text', function (): void {
    $document = '{"settings":[{"value":{"count":9223372036854775809},"note":"keep, braces {} and \\"quotes\\""}],"version":2}';

    expect(JsonText::objectMember($document, 'version'))->toBe('2')
        ->and(JsonText::arrayElements(JsonText::objectMember($document, 'settings') ?? ''))->toHaveCount(1)
        ->and(JsonText::objectMember(JsonText::arrayElements(JsonText::objectMember($document, 'settings') ?? '')[0], 'value'))->toBe('{"count":9223372036854775809}')
        ->and(JsonText::objectMember($document, 'missing'))->toBeNull()
        ->and(JsonText::arrayElements('[]'))->toBe([])
        ->and(JsonText::objectMember('{}', 'value'))->toBeNull();
});

it('copies members through whitespace, nested values and JSON numbers', function (): void {
    $document = " {\n\t\"skip\": [true, false, null, -2.5E+1, {\"empty\": {}}, []], \"value\": 1.0e-2} ";

    expect(JsonText::objectMember($document, 'value'))->toBe('1.0e-2')
        ->and(JsonText::objectMember($document, 'skip'))->toBe('[true, false, null, -2.5E+1, {"empty": {}}, []]')
        ->and(JsonText::arrayElements(' [ 1, {"a": 2} ] '))->toBe(['1', '{"a": 2}'])
        ->and(JsonText::arrayElements('[ ]'))->toBe([])
        ->and(JsonText::objectMember('{ }', 'value'))->toBeNull()
        ->and(JsonText::objectMember('{"value" : { }}', 'value'))->toBe('{ }')
        ->and(JsonText::objectMember('{"value": [ ]}', 'value'))->toBe('[ ]')
        ->and(JsonText::objectMember('{"value": 1 }', 'value'))->toBe('1')
        ->and(JsonText::objectMember('{"value": {"a": 1, "b": 2 }}', 'value'))->toBe('{"a": 1, "b": 2 }')
        ->and(JsonText::objectMember('{"value": {"a" : 1}}', 'value'))->toBe('{"a" : 1}')
        ->and(JsonText::objectMember('{"value": [1 ]}', 'value'))->toBe('[1 ]')
        ->and(JsonText::objectMember('{"value":'.str_repeat('[', 511).'1'.str_repeat(']', 511).'}', 'value'))->toBe(str_repeat('[', 511).'1'.str_repeat(']', 511))
        ->and(JsonText::objectMember('{"value":'.jsonTextNestedObjects(511).'}', 'value'))->toBe(jsonTextNestedObjects(511))
        ->and(JsonText::arrayElements(str_repeat('[', 512).'1'.str_repeat(']', 512)))->toHaveCount(1)
        ->and(JsonText::objectMember(jsonTextNestedObjects(512), 'missing'))->toBeNull();
});

it('rejects nested JSON one level past the parser limit', function (callable $parse): void {
    expect($parse)->toThrow(InvalidArgumentException::class);
})->with([
    'array elements past the limit' => [fn () => JsonText::arrayElements(str_repeat('[', 513).'1'.str_repeat(']', 513))],
    'nested objects past the limit' => [fn () => JsonText::objectMember(jsonTextNestedObjects(513), 'missing')],
    'nested object value past the limit' => [fn () => JsonText::objectMember('{"value":'.jsonTextNestedObjects(512).'}', 'value')],
]);

function jsonTextNestedObjects(int $depth): string
{
    $json = '1';

    for ($level = 0; $level < $depth; $level++) {
        $json = '{"a":'.$json.'}';
    }

    return $json;
}

it('rejects JSON text the archive parser cannot copy', function (callable $parse): void {
    expect($parse)->toThrow(InvalidArgumentException::class);
})->with([
    'object is an array' => [fn () => JsonText::objectMember('[]', 'value')],
    'array is an object' => [fn () => JsonText::arrayElements('{}')],
    'unterminated string' => [fn () => JsonText::objectMember('{"value":"oops}', 'value')],
    'trailing comma in object' => [fn () => JsonText::objectMember('{"value":1,}', 'value')],
    'trailing comma in array' => [fn () => JsonText::arrayElements('[1,]')],
    'trailing junk after object' => [fn () => JsonText::objectMember('{"value":1}{}', 'value')],
    'trailing junk after empty object' => [fn () => JsonText::objectMember('{}[]', 'value')],
    'trailing junk after empty array' => [fn () => JsonText::arrayElements('[]{}')],
    'trailing junk after array' => [fn () => JsonText::arrayElements('[1]{}')],
    'nested past the limit' => [fn () => JsonText::objectMember('{"value":'.str_repeat('[', 512).'1'.str_repeat(']', 512).'}', 'value')],
    'invalid literal' => [fn () => JsonText::objectMember('{"value":tru}', 'value')],
    'invalid number' => [fn () => JsonText::objectMember('{"value":-}', 'value')],
    'fraction without digits' => [fn () => JsonText::objectMember('{"value":1.}', 'value')],
    'exponent without digits' => [fn () => JsonText::objectMember('{"value":1e}', 'value')],
    'escape at end of string' => [fn () => JsonText::objectMember('{"value":"\\', 'value')],
]);
