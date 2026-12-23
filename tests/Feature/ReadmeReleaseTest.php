<?php

declare(strict_types=1);

it('names the current release line', function (): void {
    $changelog = (string) file_get_contents(dirname(__DIR__, 2).'/CHANGELOG.md');
    preg_match('/^## \[(\d+\.\d+\.\d+(?:-rc\.\d+)?)\]/m', $changelog, $matches);
    $readme = (string) file_get_contents(dirname(__DIR__, 2).'/README.md');

    expect($matches[1] ?? null)->not->toBeNull()
        ->and($readme)->toContain('https://img.shields.io/packagist/v/qiick/laravel-settings?include_prereleases')
        ->and($readme)->toContain('composer require qiick/laravel-settings:^1.0@rc')
        ->and($readme)->not->toContain($matches[1]);
});
