<?php

declare(strict_types=1);

/*
 * The shared NamingArchitectureTest only checks suffixes inside role
 * sub-namespaces, so a public class in the root namespace could take any name.
 * Here every `@api` class ends with a role suffix, is an Eloquent model, or is
 * listed below and in ADR 0008. `@internal` classes are outside the frozen API.
 */

const UNSUFFIXED_CLASS_RECORD = 'docs/adr/0008-public-names-kept-for-1-0.md';

/** The role suffixes of the fleet table, plus the framework's own. */
const ROLE_SUFFIXES = [
    'Action', 'Builder', 'Command', 'Contract', 'Controller', 'Data', 'Enum', 'Event', 'Exception', 'Job', 'Listener',
    'Middleware', 'Notification', 'Observer', 'Policy', 'Request', 'Resource', 'Response', 'Rule', 'Service',
    'ServiceProvider', 'Trait',
];

/** Public classes that keep a contract-fixed or domain name instead of a role suffix (short names). */
const UNSUFFIXED_PUBLIC_CLASSES = [
    'ArraySettingsSchema', 'Definition', 'ErasureReport', 'ScopeRef', 'ScopeRegistry', 'Secret', 'SettingsEraser',
    'SettingsExporter', 'SettingsReadCache',
];

it('gives every public class a role suffix or a recorded exception', function (): void {
    $sourceDirectory = dirname(__DIR__, 2).'/src';
    $unsuffixed = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDirectory, FilesystemIterator::SKIP_DOTS)) as $sourceFile) {
        $shortName = $sourceFile->getBasename('.php');
        $isPublic = preg_match('/@api\b/', (string) file_get_contents($sourceFile->getPathname())) === 1;

        if ($isPublic && ! str_contains($sourceFile->getPathname(), '/src/Models/') && preg_match('/('.implode('|', ROLE_SUFFIXES).')$/', $shortName) !== 1) {
            $unsuffixed[] = $shortName;
        }
    }

    sort($unsuffixed);
    $allowed = UNSUFFIXED_PUBLIC_CLASSES;
    sort($allowed);

    // Both ways: a new unsuffixed public class fails, and so does a stale entry.
    expect($unsuffixed)->toBe($allowed, 'Give the class a role suffix, or record the exception in '.UNSUFFIXED_CLASS_RECORD.' and this test.');
});

it('records the same unsuffixed public classes in ADR 0008', function (): void {
    $record = (string) file_get_contents(dirname(__DIR__, 2).'/'.UNSUFFIXED_CLASS_RECORD);
    $documented = [];

    // The decision table: one row per exception, class names in backticks in the first cell.
    preg_match_all('/^\| ((?:`[A-Za-z\\\\]+`(?:, )?)+) \|/m', $record, $rows);

    foreach ($rows[1] as $cell) {
        preg_match_all('/`([A-Za-z\\\\]+)`/', $cell, $names);
        array_push($documented, ...array_map(static fn (string $name): string => basename(str_replace('\\', '/', $name)), $names[1]));
    }

    sort($documented);
    $allowed = UNSUFFIXED_PUBLIC_CLASSES;
    sort($allowed);

    expect($documented)->toBe($allowed);
});
