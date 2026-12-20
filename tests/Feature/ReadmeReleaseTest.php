<?php

declare(strict_types=1);

it('names the current release line', function (): void {
    $changelog = (string) file_get_contents(dirname(__DIR__, 2).'/CHANGELOG.md');
    preg_match('/^## \[(\d+\.\d+\.\d+(?:-rc\.\d+)?)\]/m', $changelog, $matches);
    $readme = (string) file_get_contents(dirname(__DIR__, 2).'/README.md');

    expect($matches[1] ?? null)->toBe('1.0.0-rc.3')
        ->and($readme)->toContain($matches[1]);
});
