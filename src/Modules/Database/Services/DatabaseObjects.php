<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class DatabaseObjects
{
    public const INTERVAL_UNITS = ['SECOND', 'MINUTE', 'HOUR', 'DAY', 'WEEK', 'MONTH', 'QUARTER', 'YEAR'];
    private const CATALOG = [
        'trigger'=>['TRIGGERS', 'TRIGGER_SCHEMA', 'TRIGGER_NAME', "ACTION_STATEMENT AS definition, EVENT_OBJECT_TABLE AS table_name,
            ACTION_TIMING AS timing, EVENT_MANIPULATION AS operation, DEFINER AS definer", ''],
        'event'=>['EVENTS', 'EVENT_SCHEMA', 'EVENT_NAME', "EVENT_DEFINITION AS definition, STATUS AS status,
            EXECUTE_AT AS execute_at, INTERVAL_VALUE AS interval_value, INTERVAL_FIELD AS interval_field,
            STARTS AS starts_at, ENDS AS ends_at, TIME_ZONE AS time_zone, LAST_EXECUTED AS last_run, DEFINER AS definer", ''],
        'procedure'=>['ROUTINES', 'ROUTINE_SCHEMA', 'ROUTINE_NAME', "ROUTINE_DEFINITION AS definition,
            SECURITY_TYPE AS security_type, DEFINER AS definer", " AND ROUTINE_TYPE = 'PROCEDURE'"],
    ];

    public static function catalog(PDO $pdo, string $schema): array
    {
        $objects = [];
        foreach (self::CATALOG as $kind => [$source, $scope, $name, , $filter]) {
            $statement = $pdo->prepare("SELECT $name FROM INFORMATION_SCHEMA.$source WHERE BINARY $scope = BINARY ?$filter ORDER BY $name");
            $statement->execute([$schema]);
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $value) $objects[] = ['kind'=>$kind, 'name'=>$value];
        }
        return ['objects'=>$objects];
    }

    public static function detail(PDO $pdo, string $schema, string $kind, string $name): array
    {
        [$source, $scope, $id, $fields, $filter] = self::CATALOG[$kind] ?? throw new RuntimeException('Choose a trigger, event or procedure.', 400);
        $query = $pdo->prepare("SELECT $fields FROM INFORMATION_SCHEMA.$source WHERE BINARY $scope = BINARY ? AND BINARY $id = BINARY ?$filter");
        $query->execute([$schema, $name]);
        $object = $query->fetch(PDO::FETCH_ASSOC);
        if (!$object) throw new RuntimeException('This database object is unavailable or hidden by the account’s permissions.', 404);
        $object += compact('kind', 'name');
        if ($kind === 'procedure') {
            $params = $pdo->prepare("SELECT PARAMETER_MODE AS mode, PARAMETER_NAME AS name, DTD_IDENTIFIER AS type
                FROM INFORMATION_SCHEMA.PARAMETERS WHERE BINARY SPECIFIC_SCHEMA = BINARY ? AND BINARY SPECIFIC_NAME = BINARY ?
                AND ROUTINE_TYPE = 'PROCEDURE' ORDER BY ORDINAL_POSITION");
            $params->execute([$schema, $name]);
            $object['params'] = $params->fetchAll(PDO::FETCH_ASSOC);
            $cursorPattern = <<<'REGEX'
~(?:'(?:''|\\.|[^'\\])*'|"(?:""|\\.|[^"\\])*"|`(?:``|[^`])*`|/\*.*?\*/|--\s[^\n]*|\#[^\n]*)(*SKIP)(*F)|\bDECLARE\s+(`(?:``|[^`])+`|[a-z_][a-z_0-9$]*)\s+CURSOR\b~is
REGEX;
            preg_match_all($cursorPattern, (string) $object['definition'], $matches);
            $object['cursors'] = array_values(array_unique(array_map(static fn(string $cursor) => $cursor[0] === '`'
                ? str_replace('``', '`', substr($cursor, 1, -1)) : $cursor, $matches[1] ?? [])));
        }
        $stable = $object;
        unset($stable['last_run']);
        $object['revision'] = hash('sha256', serialize($stable));
        $object['ownsEvent'] = $kind === 'event' && $pdo->query('SELECT CURRENT_USER()')->fetchColumn() === $object['definer'];
        return $object;
    }

    public static function change(PDO $pdo, string $schema, string $kind, string $name, array $input): array
    {
        $action = $input['action'] ?? null;
        if (in_array($action, ['applyDefinition', 'enable', 'disable', 'schedule', 'drop'], true)) {
            SchemaChanges::lock($pdo, $schema, "\0objects");
        }
        if (in_array($action, ['editDefinition', 'previewDefinition', 'applyDefinition'], true)) {
            return ObjectDefinition::edit($pdo, $schema, $kind, $name, $action, $input);
        }
        $object = self::detail($pdo, $schema, $kind, $name);
        if (($input['revision'] ?? null) !== $object['revision']) {
            throw new RuntimeException('The database object changed. Reopen its details before continuing.', 409);
        }
        $qualified = MySqlBrowser::quote($schema) . '.' . MySqlBrowser::quote($name);
        if ($action === 'run' && $kind === 'procedure') return self::run($pdo, $qualified, $object['params'], $input['arguments'] ?? null);
        if ($action === 'drop') {
            $pdo->exec('DROP ' . strtoupper($kind) . ' ' . $qualified);
            return ['removed'=>true];
        }
        if ($kind === 'event' && in_array($action, ['enable', 'disable', 'schedule'], true)) {
            if (!$object['ownsEvent']) throw new RuntimeException('Use the event’s definer account to change it.', 403);
            if ($action === 'schedule') {
                $schedule = self::eventSchedule($input);
                $timeZone = $pdo->prepare('SET SESSION time_zone = ?');
                $timeZone->execute([$object['time_zone']]);
                $pdo->exec("ALTER EVENT $qualified ON SCHEDULE $schedule");
            } else {
                $pdo->exec("ALTER EVENT $qualified " . strtoupper($action));
            }
            return ['updated'=>true];
        }
        throw new RuntimeException('Choose a supported action for this object.', 400);
    }

    private static function eventSchedule(array $input): string
    {
        if (($input['repeat'] ?? null) === 'once') return 'AT ' . self::dateLiteral($input['executeAt'] ?? null);
        $unit = $input['unit'] ?? null;
        $interval = filter_var($input['interval'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>999999]]);
        if (($input['repeat'] ?? null) !== 'every' || !in_array($unit, self::INTERVAL_UNITS, true) || $interval === false) {
            throw new RuntimeException('Choose a positive repeat interval and unit.', 400);
        }
        $starts = $input['startsAt'] ?? '';
        $ends = $input['endsAt'] ?? '';
        return "EVERY $interval $unit" . ($starts === '' ? '' : ' STARTS ' . self::dateLiteral($starts))
            . ($ends === '' ? '' : ' ENDS ' . self::dateLiteral($ends));
    }

    private static function dateLiteral(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/D', $value)) {
            throw new RuntimeException('Enter a valid event date and time.', 400);
        }
        $format = strlen($value) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
        if (!$date || $date->format($format) !== $value) throw new RuntimeException('Enter a valid event date and time.', 400);
        return "'" . $date->format('Y-m-d H:i:s') . "'";
    }

    private static function run(PDO $pdo, string $qualified, array $params, mixed $encoded): array
    {
        $values = is_string($encoded) && strlen($encoded) <= 65536 ? json_decode($encoded, true, 4) : null;
        if (!is_array($values) || !array_is_list($values) || count($values) !== count($params)
            || array_filter($values, static fn(mixed $value) => $value !== null && !is_string($value))
            || array_filter($params, static fn(array $param) => $param['mode'] !== 'IN')) {
            throw new RuntimeException('Enter a string or NULL for each IN parameter. OUT and INOUT parameters require a SQL client.', 400);
        }
        $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
        $call = $pdo->prepare("CALL $qualified(" . implode(', ', array_fill(0, count($values), '?')) . ')');
        $call->execute($values);
        $results = [];
        try {
            do {
                $columns = $rows = [];
                $count = $call->columnCount();
                if (!$count || count($results) >= 10) continue;
                for ($index = 0; $index < $count; $index++) {
                    $columns[] = ['name'=>$call->getColumnMeta($index)['name'] ?? 'Column ' . ($index + 1), 'label'=>'', 'sortable'=>false];
                }
                while (count($rows) < 100 && ($row = $call->fetch(PDO::FETCH_NUM)) !== false) {
                    $rows[] = array_map(static function (?string $value): ?string {
                        if ($value === null) return null;
                        if (preg_match('//u', $value) !== 1) return '[' . strlen($value) . ' bytes]';
                        return preg_match('/^.{1024}(?=.)/us', $value, $match) ? $match[0] . '…' : $value;
                    }, $row);
                }
                $results[] = ['columns'=>$columns, 'rows'=>$rows, 'hasMore'=>count($rows) === 100 && $call->fetch(PDO::FETCH_NUM) !== false];
            } while ($call->nextRowset());
        } finally {
            $call->closeCursor();
        }
        return ['executed'=>true, 'results'=>$results];
    }
}
