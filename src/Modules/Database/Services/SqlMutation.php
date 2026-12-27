<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class SqlMutation
{
    private const ROW_LIMIT = 250;

    public static function preview(PDO $pdo, string $table, array $statement): array
    {
        $plan = self::plan($pdo, $table, $statement);
        $snapshot = ['revision'=>$plan['revision'], 'rows'=>$plan['versions']];
        $result = [
            'table'=>$statement['table'], 'action'=>$statement['action'], 'count'=>count($plan['rows']),
            'columns'=>$plan['columns'], 'rows'=>$plan['rows'], 'snapshot'=>$snapshot,
        ];
        if ($statement['action'] === 'UPDATE') {
            $changes = [];
            foreach ($plan['columns'] as $index => $column) {
                $value = $statement['assignments'][$column['name']] ?? null;
                if ($value) $changes[$index] = self::displayValue($value);
            }
            $result['proposedRows'] = array_map(static fn(array $row) => array_replace($row, $changes), $plan['rows']);
        }
        return $result;
    }

    public static function prepare(PDO $pdo, string $table, array $statement, array $snapshot): array
    {
        $plan = self::plan($pdo, $table, $statement, $snapshot);
        if ($snapshot['rows'] !== $plan['versions']) self::stale();
        return ['sql'=>$plan['sql'], 'params'=>$plan['params'], 'count'=>count($plan['rows']), 'table'=>$statement['table']];
    }

    public static function execute(PDO $pdo, array $plan): array
    {
        $count = $plan['count'];
        if ($count > 0) {
            $query = $pdo->prepare($plan['sql']);
            $query->execute($plan['params']);
            if ($query->rowCount() !== $count) self::stale();
        }
        return ['applied'=>true, 'count'=>$count, 'table'=>$plan['table']];
    }

    private static function plan(PDO $pdo, string $table, array $statement, ?array $snapshot = null): array
    {
        $definition = (string) $pdo->query('SHOW CREATE TABLE ' . $table)->fetchColumn(1);
        $revision = SchemaChanges::revision($definition);
        if ($snapshot !== null && $snapshot['revision'] !== $revision) self::stale();
        $fields = $pdo->query('SHOW FULL COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
        if (!$fields || count($fields) > 128) throw new RuntimeException('SQL previews require access to at most 128 columns.', 400);

        $columns = $identifiers = $projection = $comparable = $writable = [];
        foreach ($fields as $field) {
            [$name, $label, $type, $identifier, $binary, $generated] = MySqlBrowser::columnMetadata($field);
            $columns[$name] = ['name'=>$name, 'label'=>$label, 'type'=>$type, 'sortable'=>false];
            $identifiers[$name] = $identifier;
            if (!$binary && $type !== 'json') $comparable[$name] = true;
            if (!$binary && !$generated) $writable[$name] = true;
            $projection[] = MySqlBrowser::previewColumn($identifier, $binary, $field['Collation'] !== null || $type === 'json');
        }

        $action = $statement['action'];
        $versions = $params = [];
        if ($action === 'INSERT') {
            $names = $statement['columns'];
            self::checkColumns($names, $writable);
            if (count($statement['rows']) > self::ROW_LIMIT) self::overLimit();
            $rows = $groups = [];
            foreach ($statement['rows'] as $input) {
                $values = [];
                foreach ($input as $value) $values[] = self::bind($value, $params);
                $groups[] = '(' . implode(', ', $values) . ')';
                $provided = array_combine($names, $input);
                $rows[] = array_map(static fn(string $name) => self::displayValue($provided[$name] ?? ['default', null]), array_keys($columns));
            }
            $sql = "INSERT INTO $table (" . implode(', ', array_map(MySqlBrowser::quote(...), $names)) . ') VALUES ' . implode(', ', $groups);
            return ['columns'=>array_values($columns)] + compact('revision', 'rows', 'versions', 'sql', 'params');
        }

        $primary = TableRows::identityColumns(MySqlBrowser::primaryColumns($pdo, $table), array_values($columns));
        if (!$primary) throw new RuntimeException('UPDATE and DELETE previews require a supported primary key.', 400);
        $assignments = $statement['assignments'];
        self::checkColumns(array_keys($assignments), $writable);
        if ($snapshot === null) {
            [$conditions, $values] = MySqlBrowser::queryConditions($statement['conditions'], $columns, $comparable);
            $where = implode(' AND ', $conditions);
        } else {
            [$where, $values] = self::targets($primary, $snapshot['rows']);
        }
        $version = TableRows::versionExpression($identifiers);
        $keys = array_map(static fn(string $name) => 'CAST(' . MySqlBrowser::quote($name) . ' AS CHAR)', $primary);
        $order = implode(', ', array_map(MySqlBrowser::quote(...), $primary));
        $display = $snapshot === null ? $projection : [];
        $query = $pdo->prepare('SELECT ' . implode(', ', [...$display, $version, ...$keys]) . " FROM $table WHERE $where ORDER BY $order"
            . ' LIMIT ' . (self::ROW_LIMIT + 1) . ($snapshot !== null ? ' FOR UPDATE' : ''));
        $query->execute($values);
        $rows = $query->fetchAll(PDO::FETCH_NUM);
        if (count($rows) > self::ROW_LIMIT) self::overLimit();
        foreach ($rows as &$row) {
            $identity = array_splice($row, count($display));
            $rowVersion = array_shift($identity);
            $id = TableRows::encodeIdentity($identity);
            if ($id === null) throw new RuntimeException('A matched row has an unsupported primary key value.', 400);
            $versions[] = [$id, $rowVersion];
        }
        unset($row);

        // Apply to the exact reviewed keys, including when a new row now matches the original WHERE.
        [$targets, $keys] = self::targets($primary, $versions);
        if ($action === 'UPDATE') {
            $set = [];
            foreach ($assignments as $name => $value) $set[] = $identifiers[$name] . ' = ' . self::bind($value, $params);
            $sql = "UPDATE $table SET " . implode(', ', $set) . " WHERE $targets";
        } else {
            $sql = "DELETE FROM $table WHERE $targets";
        }
        $params = [...$params, ...$keys];
        return ['columns'=>array_values($columns)] + compact('revision', 'rows', 'versions', 'sql', 'params');
    }

    private static function targets(array $primary, array $versions): array
    {
        $clauses = $values = [];
        foreach ($versions as [$id]) {
            [$where, $params] = TableRows::identityWhere($primary, $id);
            $clauses[] = "($where)";
            foreach ($params as $value) $values[] = $value;
        }
        return [$clauses ? implode(' OR ', $clauses) : '0 = 1', $values];
    }

    private static function checkColumns(array $names, array $writable): void
    {
        foreach ($names as $name) {
            if (!isset($writable[$name])) throw new RuntimeException('A target column is missing or cannot be written from SQL.', 400);
        }
    }

    private static function bind(array $value, array &$params): string
    {
        if ($value[0] === 'default') return 'DEFAULT';
        if ($value[0] === 'null') return 'NULL';
        $params[] = $value[1];
        return '?';
    }

    private static function displayValue(array $value): ?string
    {
        return $value[0] === 'default' ? 'DEFAULT' : $value[1];
    }

    private static function overLimit(): never
    {
        throw new RuntimeException('Review up to 250 affected rows per write statement. Use a narrower WHERE or split the INSERT.', 413);
    }

    private static function stale(): never
    {
        throw new RuntimeException('The table or reviewed rows changed. Run the statement again to review the current rows.', 409);
    }
}
