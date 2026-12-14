<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Illuminate\Database\Schema\Builder;

/**
 * Compares the writer's live settings tables with the current migration contract.
 *
 * @internal
 *
 * @phpstan-type IndexContract array<'primary'|'unique'|'index', list<list<string>>>
 * @phpstan-type Column array{type: string, type_name: string, collation: string|null, nullable: bool, default: mixed, generation: array{type: string, expression: string|null}|null}
 * @phpstan-type TableContract array{missing: string, nullability: array<string, bool>, attributes: array<string, array<'generation'|'type_name'|'default'|'collation', string|null>>, minimumWidths: array<string, int>, indexes: IndexContract}
 */
final class SettingsSchemaService
{
    /** @return list<string> */
    public function problems(Builder $schema, string $scopeIdColumn): array
    {
        $connection = $schema->getConnection();

        /** @var array<string, TableContract> $contracts */
        $contracts = require __DIR__.'/../../database/schema/settings.php';
        $problems = [];

        foreach ($contracts as $table => $contract) {
            $columns = array_column($schema->getColumns($table), null, 'name');

            if ($columns === []) {
                return [...$problems, $contract['missing']];
            }

            $problems = [
                ...$problems,
                ...$this->columnProblems($table, $columns, $contract),
                ...$this->indexProblems($schema, $table, $contract['indexes']),
            ];
        }

        return $problems;
    }

    /**
     * @param  array<string, Column>  $columns
     * @param  TableContract  $contract
     * @return list<string>
     */
    private function columnProblems(string $table, array $columns, array $contract): array
    {
        $problems = [];

        foreach ($contract['nullability'] as $name => $isNullable) {
            if (! isset($columns[$name])) {
                $problems[] = "Column [{$table}.{$name}] is missing.";
            } elseif ($columns[$name]['nullable'] !== $isNullable) {
                $nullability = $isNullable ? 'allow NULL' : 'be NOT NULL';
                $problems[] = "Column [{$table}.{$name}] must {$nullability}.";
            }
        }

        foreach (array_intersect_key($contract['attributes'], $columns) as $name => $attributes) {
            $column = $columns[$name];
            $column['generation'] = $column['generation']['type'] ?? null;

            foreach ($attributes as $attribute => $expected) {
                if ($column[$attribute] !== $expected) {
                    $description = $expected === null ? 'no database default' : "{$attribute} [{$expected}]";
                    $problems[] = "Column [{$table}.{$name}] must have {$description}.";
                }
            }
        }

        foreach (array_intersect_key($contract['minimumWidths'], $columns) as $name => $minimum) {
            // SQLite's unqualified varchar has no width limit.
            preg_match('/\((\d+)\)/', $columns[$name]['type'], $width);

            if (($width[1] ?? PHP_INT_MAX) < $minimum) {
                $problems[] = "Column [{$table}.{$name}] must hold at least {$minimum} characters.";
            }
        }

        return $problems;
    }

    /**
     * @param  IndexContract  $expected
     * @return list<string>
     */
    private function indexProblems(Builder $schema, string $table, array $expected): array
    {
        $indexes = $schema->getIndexes($table);
        $problems = [];

        foreach ($expected as $kind => $columnSets) {
            foreach ($columnSets as $columns) {
                $isPresent = array_any($indexes, static fn (array $index): bool => $index['columns'] === $columns && ($kind === 'index' || $index[$kind]));

                if (! $isPresent) {
                    $label = $kind === 'index' ? 'index' : "{$kind} index";
                    $problems[] = "Missing {$label} on [{$table}.".implode(', ', $columns).'].';
                }
            }
        }

        return $problems;
    }
}
