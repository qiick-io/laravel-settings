<?php

declare(strict_types=1);

use Qiick\Settings\Database\SettingsArchiveReader;

function settingsArchiveReader(string $document): SettingsArchiveReader
{
    $stream = fopen('php://memory', 'r+b');
    fwrite($stream, $document);

    return new SettingsArchiveReader($stream);
}

it('copies each row as stored JSON text', function (): void {
    $rows = ['{"value":{"count":9223372036854775809},"note":"keep, braces {} and \\"quotes\\" \\\\"}', ' {"a" : [1 , { }], "b": 1.0e-2 }', '[ ]', '"text]"', '1', 'null'];
    $reader = settingsArchiveReader('{"other": {"nested": [1]}, "settings": ['.implode(',', $rows)." ] ,\n\t\"version\" : 2 }\r\n");

    // Both passes over the file return the same result.
    foreach ([1, 2] as $pass) {
        expect($reader->version())->toBe(2)
            ->and(iterator_to_array($reader->rows(), preserve_keys: false))->toBe(array_map(ltrim(...), $rows));
    }
});

it('reads an empty archive with and without whitespace', function (string $document): void {
    expect(settingsArchiveReader($document)->version())->toBe(2)
        ->and(iterator_to_array(settingsArchiveReader($document)->rows()))->toBe([]);
})->with(['{"version":2,"settings":[]}', " { \"version\" : 2 , \"settings\" : [ ] } \n", "\u{FEFF}{\"settings\":[],\"version\":2}"]);

it('returns the version as it is written', function (string $json, mixed $version): void {
    expect(settingsArchiveReader('{"version":'.$json.',"settings":[]}')->version())->toBe($version);
})->with([['2', 2], ['2.0', 2.0], ['"2"', '2'], ['null', null], ['[2]', [2]]]);

it('reads tokens that cross a buffer boundary', function (): void {
    $rows = ['{"a":"\\"\\\\","b":[true,-12.5]}', '-12.5', '"\\\\"'];
    $tail = implode(' , ', $rows);

    // Moves every character of the rows over the 65,536-byte boundary.
    for ($length = 65536 - strlen($tail) - 40; $length <= 65536; $length++) {
        $padding = '"'.str_repeat('p', $length - 16).'"';
        $reader = settingsArchiveReader('{"settings":['.$padding.','.$tail.'],"version":2}');

        if ($reader->version() !== 2 || iterator_to_array($reader->rows(), preserve_keys: false) !== [$padding, ...$rows]) {
            test()->fail("The rows differ with a padding of {$length} characters.");
        }
    }

    expect($length)->toBe(65537);
});

it('rejects a document that is not a valid envelope', function (string $document): void {
    expect(fn () => settingsArchiveReader($document)->version())
        ->toThrow(InvalidArgumentException::class, 'The settings archive is not valid JSON.');
})->with([
    'empty file' => [''],
    'only whitespace' => [" \n"],
    'array document' => ['[]'],
    'empty object' => ['{}'],
    'truncated object' => ['{"version":2,"settings":[]'],
    'truncated array' => ['{"version":2,"settings":[{"a":1}'],
    'truncated row' => ['{"version":2,"settings":[{"a":1'],
    'truncated string' => ['{"version":2,"settings":["a'],
    'truncated escape' => ['{"version":2,"settings":["a\\'],
    'missing value' => ['{"version":,"settings":[]}'],
    'missing colon' => ['{"version" 2,"settings":[]}'],
    'missing settings' => ['{"version":2}'],
    'rows are not an array' => ['{"version":2,"settings":{}}'],
    'trailing comma in object' => ['{"version":2,"settings":[],}'],
    'trailing comma in array' => ['{"version":2,"settings":[1,]}'],
    'leading comma in array' => ['{"version":2,"settings":[,1]}'],
    'missing comma in array' => ['{"version":2,"settings":[1 2]}'],
    'trailing junk' => ['{"version":2,"settings":[]}{}'],
    'name is not a string' => ['{2:2,"settings":[]}'],
    'invalid name' => ["{\"\xFF\":2,\"settings\":[]}"],
    'invalid other member' => ['{"version":2,"settings":[],"other":tru}'],
    'mismatched brackets in another member' => ['{"version":2,"settings":[],"other":{"a":1]}'],
    'repeated rows' => ['{"version":2,"settings":[],"settings":[]}'],
    'repeated version' => ['{"version":1,"version":2,"settings":[]}'],
]);
