<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class SchemaChanges
{
    public const TYPES = ['INT', 'BIGINT', 'DECIMAL(10,2)', 'VARCHAR(255)', 'TEXT', 'DATE', 'DATETIME', 'BOOLEAN', 'JSON'];

    public static function supports(string $version, ?string $engine): bool
    {
        $maria = stripos($version, 'MariaDB') !== false;
        if ($maria && str_starts_with($version, '5.5.5-')) $version = substr($version, 6);
        return preg_match('/^\d+\.\d+\.\d+/', $version, $match) === 1
            && version_compare($match[0], $maria ? '10.5.2' : '8.0.0', '>=')
            && TableRows::supportsEngine($engine);
    }

    public static function revision(string $ddl): string
    {
        // Row inserts may advance AUTO_INCREMENT without changing the schema.
        $options = strrpos($ddl, "\n) ENGINE=");
        if ($options !== false) {
            $ddl = substr($ddl, 0, $options) . preg_replace('/^(\n\) ENGINE=\w+) AUTO_INCREMENT=\d+\b/', '$1', substr($ddl, $options));
        }
        return hash('sha256', $ddl);
    }

    private static function name(mixed $name): string
    {
        if (!is_string($name) || trim($name) !== $name || !preg_match('/^[^\x00-\x1f\x7f]{1,64}$/uD', $name)) {
            throw new RuntimeException('Enter a valid column or index name (1–64 characters).', 400);
        }
        return $name;
    }

    private static function existing(array $names, mixed $name): string
    {
        $name = self::name($name);
        if (!in_array($name, $names, true)) throw new RuntimeException('A staged column or index no longer exists. Refresh Structure.', 400);
        return $name;
    }

    public static function plan(array $structure, array $input): string
    {
        $revision = $input['revision'] ?? null;
        if (!isset($structure['revision'])) throw new RuntimeException('Schema editing is unavailable for this table or server version.', 400);
        if ($revision !== $structure['revision']) throw new RuntimeException('Table structure changed. Refresh Structure and review the batch again.', 409);
        $encoded = $input['changes'] ?? null;
        $changes = is_string($encoded) && strlen($encoded) <= 32000 ? json_decode($encoded, true, 5) : null;
        if (!is_array($changes) || !array_is_list($changes) || !$changes || count($changes) > 32) {
            throw new RuntimeException('Stage between 1 and 32 schema changes.', 400);
        }

        $original = array_column($structure['columns'], 'name');
        $existingIndexes = array_column($structure['indexes'], 'name');
        $columns = $original;
        $indexes = $existingIndexes;
        $touchedColumns = $touchedIndexes = $droppedColumns = $droppedIndexes = [];
        $indexChanges = $columnChanges = $newIndexes = [];
        foreach ($changes as $change) {
            $kind = $change['kind'] ?? null;
            if (!in_array($kind, ['addColumn', 'renameColumn', 'dropColumn', 'addIndex', 'renameIndex', 'dropIndex'], true)) {
                throw new RuntimeException('Invalid schema change.', 400);
            }
            $name = self::name($change['name'] ?? null);
            $quoted = MySqlBrowser::quote($name);
            if ($kind === 'addColumn') {
                self::available($name, [...$original, ...$columns]);
                $type = $change['type'] ?? null;
                if (!in_array($type, self::TYPES, true)) throw new RuntimeException('Choose a supported column type.', 400);
                $columns[] = $name;
                $columnChanges[] = "ADD COLUMN $quoted $type NULL";
            } elseif ($kind === 'renameColumn' || $kind === 'dropColumn') {
                self::existing($original, $name);
                self::once($touchedColumns, $name);
                $position = array_search($name, $columns, true);
                if ($kind === 'dropColumn') {
                    unset($columns[$position]);
                    $droppedColumns[] = $name;
                    $columnChanges[] = "DROP COLUMN $quoted";
                } else {
                    $target = self::name($change['target'] ?? null);
                    self::available($target, [...$original, ...$columns]);
                    $columns[$position] = $target;
                    $columnChanges[] = "RENAME COLUMN $quoted TO " . MySqlBrowser::quote($target);
                }
            } elseif ($kind === 'addIndex') {
                $newIndexes[] = $change;
            } else {
                self::existing($existingIndexes, $name);
                self::once($touchedIndexes, $name);
                $position = array_search($name, $indexes, true);
                if ($kind === 'dropIndex') {
                    unset($indexes[$position]);
                    $droppedIndexes[] = $name;
                    $indexChanges[] = $name === 'PRIMARY' ? 'DROP PRIMARY KEY' : "DROP INDEX $quoted";
                } else {
                    if ($name === 'PRIMARY') throw new RuntimeException('The primary key cannot be renamed.', 400);
                    $target = self::name($change['target'] ?? null);
                    self::available($target, [...$existingIndexes, ...$indexes, 'PRIMARY']);
                    $indexes[$position] = $target;
                    $indexChanges[] = "RENAME INDEX $quoted TO " . MySqlBrowser::quote($target);
                }
            }
        }

        if (!$columns) throw new RuntimeException('Keep at least one column in the table.', 400);
        foreach ($structure['indexes'] as $index) {
            if (array_intersect($droppedColumns, array_column($index['columns'], 'name'))
                && !in_array($index['name'], $droppedIndexes, true)) {
                throw new RuntimeException('Stage a drop for index “' . $index['name'] . '” before dropping its column.', 400);
            }
        }

        $additions = [];
        foreach ($newIndexes as $change) {
            $name = self::name($change['name']);
            $type = $change['type'] ?? null;
            if (!in_array($type, ['index', 'unique', 'primary'], true)) throw new RuntimeException('Choose an index type.', 400);
            if ($type === 'primary' && $name !== 'PRIMARY') throw new RuntimeException('The primary index must be named PRIMARY.', 400);
            self::available($name, $type === 'primary' ? $indexes : [...$indexes, 'PRIMARY']);
            $parts = $change['columns'] ?? null;
            if (!is_array($parts) || !array_is_list($parts) || !$parts || count($parts) > 16) {
                throw new RuntimeException('Choose 1–16 index columns.', 400);
            }
            $ordered = [];
            foreach ($parts as $part) {
                $part = self::existing($columns, $part);
                if (isset($ordered[$part])) throw new RuntimeException('An index cannot list the same column twice.', 400);
                $ordered[$part] = MySqlBrowser::quote($part);
            }
            $indexes[] = $name;
            $clause = match ($type) {
                'primary' => 'ADD PRIMARY KEY',
                'unique' => 'ADD UNIQUE INDEX ' . MySqlBrowser::quote($name),
                'index' => 'ADD INDEX ' . MySqlBrowser::quote($name),
            };
            $additions[] = $clause . ' (' . implode(', ', $ordered) . ')';
        }

        $qualified = MySqlBrowser::quote($structure['schema']) . '.' . MySqlBrowser::quote($structure['table']);
        return "ALTER TABLE $qualified\n    " . implode(",\n    ", [...$indexChanges, ...$columnChanges, ...$additions]) . ';';
    }

    private static function once(array &$touched, string $name): void
    {
        if (isset($touched[$name])) throw new RuntimeException('Stage only one change for each existing column or index.', 400);
        $touched[$name] = true;
    }

    private static function available(string $name, array $names): void
    {
        foreach ($names as $other) {
            if (strcasecmp($other, $name) === 0) throw new RuntimeException('A column or index with that name already exists.', 400);
        }
    }

    public static function lock(PDO $pdo, string $schema, string $table): void
    {
        $name = 'fm-schema-' . substr(hash('sha256', $schema . "\0" . $table), 0, 48);
        $query = $pdo->prepare('SELECT GET_LOCK(?, 5)');
        $query->execute([$name]);
        if ((int) $query->fetchColumn() !== 1) throw new RuntimeException('Another schema operation is in progress. Try again.', 409);
    }
}
