<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class TableRows
{
    private const FIELD_LIMIT = 65536;
    private const ID_LIMIT = 512;
    private const APPROXIMATE_KEYS = ['float', 'double', 'real'];

    public static function supportsEngine(?string $engine): bool
    {
        return in_array(strtoupper((string) $engine), ['INNODB', 'MYISAM', 'ARIA'], true);
    }

    public static function supportsBatch(?string $engine): bool
    {
        return strtoupper((string) $engine) === 'INNODB';
    }

    public static function identityColumns(array $primary, array $columns): array
    {
        $types = array_column($columns, 'type', 'name');
        foreach ($primary as $name) {
            if (!isset($types[$name]) || in_array($types[$name], self::APPROXIMATE_KEYS, true)
                || in_array($types[$name], MySqlBrowser::BINARY, true)) return [];
        }
        return $primary;
    }

    public static function encodeIdentity(array $values): ?string
    {
        foreach ($values as $value) {
            if (!self::validId($value)) return null;
        }
        $id = count($values) === 1 ? $values[0] : json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return self::validId($id) ? $id : null;
    }

    private static function validId(mixed $id): bool
    {
        return is_string($id) && strlen($id) <= self::ID_LIMIT && preg_match('/^[^\x00-\x1f\x7f]*$/uD', $id) === 1;
    }

    public static function identityWhere(array $primary, mixed $id): array
    {
        if (!$primary) throw new RuntimeException('Row actions require a supported primary key.', 400);
        $keys = self::validId($id) ? (count($primary) === 1 ? [$id] : json_decode($id, true, 4)) : null;
        if (!is_array($keys) || !array_is_list($keys) || count($keys) !== count($primary)) {
            throw new RuntimeException('Invalid row identifier.', 400);
        }
        $where = $params = [];
        foreach ($primary as $index => $name) {
            $value = $keys[$index];
            if (!self::validId($value)) throw new RuntimeException('Invalid row identifier.', 400);
            $column = MySqlBrowser::quote($name);
            // The indexed predicate narrows the lookup. Compare the exact stored spelling as well.
            $where[] = "$column = ? AND BINARY CAST($column AS CHAR) = BINARY ?";
            array_push($params, $value, $value);
        }
        return [implode(' AND ', $where), $params];
    }

    public static function versionExpression(array $identifiers): string
    {
        $parts = array_map(static fn(string $column) => "COALESCE(SHA2(CAST($column AS BINARY), 256), '-')", $identifiers);
        return "SHA2(CONCAT_WS(':', " . implode(', ', $parts) . '), 256)';
    }

    public static function action(PDO $pdo, string $qualified, ?string $engine, #[\SensitiveParameter] array $input, bool $write): array
    {
        $action = $input['action'] ?? null;
        if (!in_array($action, ['insert', 'edit', 'duplicate', 'delete'], true)) {
            throw new RuntimeException('Unknown row action.', 400);
        }
        if (!self::supportsEngine($engine)) throw new RuntimeException('This table engine does not support row editing here.', 400);
        $fields = $pdo->query('SHOW FULL COLUMNS FROM ' . $qualified)->fetchAll(PDO::FETCH_ASSOC);
        if (!$fields || count($fields) > 128) throw new RuntimeException('Row editing requires access to a table of at most 128 columns.', 400);

        $columns = $identifiers = [];
        foreach ($fields as $field) {
            [$name, $label, $type, $identifier, $binary, $generated, $auto] = MySqlBrowser::columnMetadata($field);
            $nullable = $field['Null'] === 'YES';
            $columns[$name] = compact('name', 'label', 'type', 'auto', 'generated', 'nullable', 'binary')
                + ['hasDefault'=>$field['Default'] !== null || $nullable || $auto];
            $identifiers[$name] = $identifier;
        }
        $primary = self::identityColumns(MySqlBrowser::primaryColumns($pdo, $qualified), $columns);
        // Compare the stored row, including hidden values and NULLs.
        $version = self::versionExpression($identifiers);
        if (array_key_exists('batch', $input)) {
            if (!self::supportsBatch($engine) || !in_array($action, ['edit', 'delete'], true)) {
                throw new RuntimeException('Bulk actions require an InnoDB table.', 400);
            }
            return self::batch($pdo, $qualified, $action, $columns, $identifiers, $primary, $version, $input, $write);
        }
        $where = '';
        $params = [];
        if ($action !== 'insert') [$where, $params] = self::identityWhere($primary, $input['id'] ?? null);

        if (!$write) return self::form($pdo, $qualified, $action, $columns, $identifiers, $primary, $where, $params, $version);
        if ($where !== '') {
            $revision = $input['revision'] ?? null;
            if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
                throw new RuntimeException('Reload the row before saving.', 400);
            }
            $where .= " AND $version = ?";
            $params[] = $revision;
        }

        $changes = $action === 'delete' ? [] : self::changes($input['changes'] ?? '[]', $columns, $action);
        $affected = self::write($pdo, $qualified, $action, $columns, $identifiers, $primary, $where, $params, $changes);
        if ($affected !== 1) throw new RuntimeException('This row changed or was removed. Reopen it and try again.', 409);
        return ['saved'=>true];
    }

    private static function batch(PDO $pdo, string $table, string $action, array $columns, array $identifiers,
        array $primary, string $version, #[\SensitiveParameter] array $input, bool $write): array
    {
        $batch = $input['batch'];
        $staged = ($input['staged'] ?? null) === '1' && $write && $action === 'edit';
        $rows = is_string($batch) && strlen($batch) <= ($staged ? 1048576 : 100000) ? json_decode($batch, true, 6) : null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) < ($staged ? 1 : 2) || count($rows) > ($staged ? 250 : 25)) {
            throw new RuntimeException($staged ? 'Save up to 250 rows and 1 MiB of changes at a time.' : 'Select 2 to 25 rows on the current page.', 400);
        }
        $editable = array_diff_key($columns, array_flip($primary));
        $changes = $write && $action === 'edit' && !$staged ? self::changes($input['changes'] ?? '[]', $editable, 'edit') : [];
        $targets = [];
        $cellCount = 0;
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            [$where, $params] = self::identityWhere($primary, $id);
            if (isset($targets[$id])) throw new RuntimeException('Select each row only once.', 400);
            $revision = $row['revision'] ?? null;
            if ($write && (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision))) {
                throw new RuntimeException('Reopen the bulk action before saving.', 400);
            }
            $rowChanges = $staged ? self::validateChanges($row['changes'] ?? null, $editable, 'edit') : $changes;
            $cellCount += count($rowChanges);
            if ($staged && $cellCount > 1000) throw new RuntimeException('Save up to 1,000 cells at a time.', 400);
            $targets[$id] = [$id, $where, $params, $revision, $rowChanges];
        }
        // Acquire record locks in the same order across concurrent batches.
        ksort($targets, SORT_STRING);
        $revisions = [];
        foreach ($targets as [$id, $where, $params, $revision, $rowChanges]) {
            if (!$write) {
                $query = $pdo->prepare("SELECT $version FROM $table WHERE $where LIMIT 1");
                $query->execute($params);
                $revision = $query->fetchColumn();
                if ($revision === false) throw new RuntimeException('A selected row is no longer available.', 409);
                $revisions[] = ['id'=>$id, 'revision'=>$revision];
                continue;
            }
            if (self::write($pdo, $table, $action, $columns, $identifiers, $primary, "$where AND $version = ?",
                [...$params, $revision], $rowChanges) !== 1) {
                throw new RuntimeException('A selected row changed or was removed. Reopen the bulk action.', 409);
            }
        }
        if ($write) return ['saved'=>true, 'count'=>count($targets)];
        return ['rows'=>$revisions, 'columns'=>array_values($editable)];
    }

    private static function form(PDO $pdo, string $qualified, string $action, array $columns, array $identifiers,
        array $primary, string $where, array $params, string $version): array
    {
        $revision = null;
        $stored = [];
        if ($where !== '') {
            $projection = [$version];
            foreach ($columns as $name => $column) {
                $identifier = $identifiers[$name];
                $projection[] = $column['binary'] || $action === 'delete' ? 'NULL'
                    : "IF(OCTET_LENGTH($identifier) <= " . self::FIELD_LIMIT . ", $identifier, NULL)";
                $projection[] = $action === 'delete' ? 'NULL' : "OCTET_LENGTH($identifier)";
            }
            $query = $pdo->prepare('SELECT ' . implode(', ', $projection) . " FROM $qualified WHERE $where LIMIT 1");
            $query->execute($params);
            $stored = $query->fetch(PDO::FETCH_NUM);
            if ($stored === false) throw new RuntimeException('This row is no longer available.', 404);
            $revision = array_shift($stored);
        }
        $result = [];
        $position = 0;
        foreach ($columns as $column) {
            $value = $stored[$position++] ?? null;
            $length = $stored[$position++] ?? null;
            $isKey = in_array($column['name'], $primary, true);
            $large = $length !== null && (int) $length > self::FIELD_LIMIT;
            $result[] = $column + ['primary'=>$isKey, 'value'=>$value, 'large'=>$large];
        }
        return ['columns'=>$result, 'revision'=>$revision];
    }

    private static function changes(mixed $encoded, array $columns, string $action): array
    {
        $list = is_string($encoded) && strlen($encoded) <= 1048576 ? json_decode($encoded, true, 5) : null;
        return self::validateChanges($list, $columns, $action);
    }

    private static function validateChanges(mixed $list, array $columns, string $action): array
    {
        if (!is_array($list) || !array_is_list($list) || count($list) > count($columns)) {
            throw new RuntimeException('Invalid row values or request is too large.', 400);
        }
        $changes = [];
        foreach ($list as $field) {
            $name = $field['name'] ?? null;
            $mode = $field['mode'] ?? null;
            $value = $field['value'] ?? null;
            if (!is_string($name) || !isset($columns[$name]) || isset($changes[$name])
                || !in_array($mode, ['value', 'null', 'default'], true)) {
                throw new RuntimeException('Invalid column or value mode.', 400);
            }
            $column = $columns[$name];
            if ($column['generated'] || $column['auto'] || ($mode === 'null' && !$column['nullable'])
                || ($mode === 'default' && !$column['hasDefault'])
                || ($mode === 'value' && ($column['binary'] || !is_string($value) || strlen($value) > self::FIELD_LIMIT))) {
                throw new RuntimeException('A value cannot be written to column ' . $name . '.', 400);
            }
            $changes[$name] = [$mode, $value];
        }
        if ($action === 'edit' && !$changes) throw new RuntimeException('Change at least one field before saving.', 400);
        return $changes;
    }

    private static function write(PDO $pdo, string $table, string $action, array $columns, array $identifiers,
        array $primary, string $where, array $conditions, #[\SensitiveParameter] array $changes): int
    {
        $values = $expressions = $names = [];
        foreach ($columns as $name => $column) {
            $id = $identifiers[$name];
            if (isset($changes[$name])) {
                [$mode, $value] = $changes[$name];
                if ($mode === 'default' && $action !== 'edit') continue;
                $expression = match ($mode) { 'default'=>'DEFAULT', 'null'=>'NULL', default=>'?' };
                if ($expression === '?') $values[] = $value;
            } elseif ($action === 'duplicate' && !$column['auto'] && !$column['generated'] && !in_array($column['name'], $primary, true)) {
                $expression = $id;
            } else continue;
            $names[] = $id;
            $expressions[] = $action === 'edit' ? "$id = $expression" : $expression;
        }
        if ($action === 'duplicate' && !$names) {
            foreach ($columns as $name => $column) {
                if (!$column['auto']) continue;
                $names[] = $identifiers[$name];
                $expressions[] = 'NULL';
                break;
            }
            if (!$names) throw new RuntimeException('Enter the key values for the new row.', 400);
        }
        $fields = implode(', ', $names);
        $expression = implode(', ', $expressions);
        $sql = match ($action) {
            'insert' => "INSERT INTO $table ($fields) VALUES ($expression)",
            'duplicate' => "INSERT INTO $table ($fields) SELECT $expression FROM $table WHERE $where LIMIT 1",
            'edit' => "UPDATE $table SET $expression WHERE $where LIMIT 1",
            'delete' => "DELETE FROM $table WHERE $where LIMIT 1"
        };
        $statement = $pdo->prepare($sql);
        $statement->execute([...$values, ...$conditions]);
        return $statement->rowCount();
    }
}
