<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use PDOException;
use RuntimeException;

/** SQL-standard quoting, transactional DDL and shared catalog contract for PostgreSQL and SQLite. */
abstract class RelationalBrowser implements DatabaseAdapter
{
    protected PDO $pdo;
    protected string $schema;
    protected string $driver;

    abstract protected function connect(array $profile, bool $write, int $timeout): PDO;
    abstract protected function tables(int $limit): array;
    abstract protected function structure(string $name): array;
    abstract protected function objects(string $operation, array $input): array;

    protected function fetch(string $sql, array $params = []): array
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    protected static function quote(string $id): string
    {
        return TableData::identifier($id);
    }

    protected function qualified(string $table): string
    {
        return self::quote($this->schema) . '.' . self::quote($table);
    }

    public static function browse(#[\SensitiveParameter] array $profile, string $operation, array $input = []): array
    {
        $browser = new static();
        $browser->driver = $profile['driver'];
        $browser->schema = $profile['namespace'] ?? 'main';
        $editor = str_starts_with($operation, 'query') || in_array($operation,['exportData','reviewData','applyData'],true);
        $write = in_array($operation, ['queryApply','queryApplyBatch','rowWrite','schemaApply','designApply','applyData','accessApply','maintainApply','createObject'], true)
            || ($operation === 'objectChange' && !in_array($input['action'] ?? null, ['editDefinition','previewDefinition'], true));
        if ($browser->driver==='sqlite' && $operation==='createObject' && in_array($input['task'] ?? '',['column','constraint'],true)) $write = false;
        try {
            $input['budget'] = $operation==='query'
                ? QueryControl::budget($profile['querySeconds'] ?? null, $input['seconds'] ?? null)
                : ($editor ? self::SQL_TIMEOUT : 5);
            if ($editor && function_exists('set_time_limit')) set_time_limit($input['budget'] + 30);
            // Signaling a running scan must not wait on the workspace file lock held by that scan.
            if ($operation==='cancelQuery' && $browser->driver==='sqlite') {
                $reply = QueryControl::cancel(null,$input);
                if (!empty($profile['nativeReads']) && $reply['requested']) $reply['message'] = 'Stop requested at the next SQLite VM checkpoint.';
                elseif (!empty($profile['isolatedReads']) && $reply['requested']) $reply['message'] = 'Stop requested for the SQLite reader. Exports stop at scan checkpoints.';
                return $reply;
            }
            $input['sqliteProgress'] = $profile['sqliteProgress'] ?? null;
            if ($browser->driver==='sqlite' && $operation==='query' && !$input['sqliteProgress'] && isset($profile['phpCli']) && !is_resource($input['stream'] ?? null)) {
                return SqliteReader::run($profile,$input);
            }
            $pdo = $browser->pdo = $browser->connect($profile, $write, $input['budget']);
            if ($operation==='maintainApply') return DatabaseInspector::dispatch($pdo,$profile,$operation,$input,$browser->structure(...));
            if ($operation==='cancelQuery') return QueryControl::cancel($pdo,$input);
            $pdo->exec($write && $browser->driver === 'sqlite' ? 'BEGIN IMMEDIATE' : 'BEGIN');
            try {
                if ($browser->driver === 'pgsql') {
                    // Import locks each destination before reading its current schema and rows.
                    $isolation = $operation==='applyData' ? 'READ COMMITTED' : 'REPEATABLE READ';
                    $pdo->exec('SET TRANSACTION ISOLATION LEVEL ' . $isolation . ($write ? '' : ' READ ONLY'));
                    // Application triggers often refer to other tables in this schema by name.
                    if ($editor || in_array($operation, ['rowForm','rowWrite','rows'], true)) {
                        $pdo->exec('SET LOCAL search_path = pg_catalog, ' . self::quote($browser->schema));
                    }
                }
                $result = $browser->dispatch($operation, $input, $profile);
                $pdo->exec($write ? 'COMMIT' : 'ROLLBACK');
                return $result;
            } catch (\Throwable $error) {
                try { $pdo->exec('ROLLBACK'); } catch (PDOException) { /* Engine already aborted. */ }
                throw $error;
            }
        } catch (PDOException $error) {
            $state = $error->errorInfo[0] ?? '';
            $code = $profile['driver'] === 'sqlite' ? (int) ($error->errorInfo[1] ?? 0) : 0;
            [$message, $status] = match (true) {
                $state === '42501', $code === 8 => ['Insufficient database permissions for this action.', 403],
                $state==='57014', $code===9 => ['The query was cancelled or timed out.',409],
                in_array($state, ['40001','40P01','55P03'], true), in_array($code,[5,6],true) => ['The database is busy or the statement timed out. Refresh and try again.', 409],
                str_starts_with($state, '23'), $code === 19 => ['A database constraint prevents this change. Check keys and required values.', 409],
                str_starts_with($state, '22') => ['Check the types and lengths of the supplied values.', 400],
                $write => ['The database rejected this change. Check the definition, permissions and dependencies.', 409],
                default => ['Cannot access the database. Check the connection settings, schema and permissions.', 503],
            };
            throw new RuntimeException($message, $status);
        }
    }

    private function dispatch(string $operation, array $input, #[\SensitiveParameter] array $profile): array
    {
        if ($operation==='planObject' || $operation==='createObject') {
            return ObjectPlan::dispatch($this->pdo,$this->driver,$this->schema,$input,$this->structure(...),$operation==='createObject',$profile);
        }
        if (in_array($operation,DatabaseInspector::OPS,true)) return DatabaseInspector::dispatch($this->pdo,$profile,$operation,$input,$this->structure(...));
        if ($operation==='activity') return DatabaseActivity::snapshot($this->pdo,$this->driver,$this->schema);
        if (in_array($operation,['access','accessPreview','accessApply'],true)) {
            return DatabaseAccess::dispatch($this->pdo,$profile,$operation,$input,$this->structure(...));
        }
        if ($operation === 'test') return ['tested'=>true];
        if ($operation === 'tables') {
            $tables = $this->tables(10001);
            if (count($tables) > 10000) throw new RuntimeException('This schema contains more than 10,000 tables.', 413);
            return compact('tables');
        }
        if ($operation === 'schema') return $this->diagram();
        if (in_array($operation,['designOptions','designPreview','designApply'],true)) {
            return TableDesigner::design($this->pdo,$this->driver,$this->schema,$this->structure(...),
                $input,$operation,$input['scope']);
        }
        if (in_array($operation,['exportData','reviewData','applyData'],true)) {
            return DataTransfer::run($this->pdo,$this->driver,function ($name) use ($operation) {
                if ($operation==='applyData' && $this->driver==='pgsql') {
                    $this->pdo->exec('LOCK TABLE ' . $this->qualified($name) . ' IN SHARE ROW EXCLUSIVE MODE');
                }
                $structure = $this->structure($name);
                return [$this->data($structure),$structure];
            },$operation,$input,$this->schema);
        }
        if (in_array($operation, ['objects','objectDetail','objectChange'], true)) return $this->objects($operation, $input);
        if (str_starts_with($operation, 'query')) return $this->editor($operation, $input);
        $name = $input['table'] ?? null;
        if (!DatabaseConnections::validIdentifier($name)) throw new RuntimeException('Invalid table.', 400);
        $structure = $this->structure($name);
        if ($operation === 'structure') return $structure;
        if ($operation === 'schemaPreview' || $operation === 'schemaApply') {
            if ($operation === 'schemaApply' && $this->driver === 'pgsql') {
                $this->pdo->exec('LOCK TABLE ' . $this->qualified($name) . ' IN ACCESS EXCLUSIVE MODE');
                $structure = $this->structure($name);
            }
            $commands = SchemaChanges::commands($structure, $input, $this->driver);
            $sql = implode(";\n", $commands) . ';';
            $token = hash('sha256', serialize([$profile['driver'], $profile['host'] ?? '', $profile['port'] ?? '',
                $profile['user'] ?? '', $profile['schema'], $profile['path'] ?? '', $structure['revision'], $sql]));
            if ($operation === 'schemaPreview') return compact('sql','token');
            if (($input['preview'] ?? null) !== $token) throw new RuntimeException('Preview the current batch before applying it.', 409);
            foreach ($commands as $command) $this->pdo->prepare($command)->execute();
            return ['applied'=>true];
        }
        $data = $this->data($structure);
        return match ($operation) {
            'rows' => $data->rows($this->pdo, $input),
            'rowBlob' => TableRows::blob($this->pdo,$data,$input),
            'rowForm','rowWrite' => TableRows::action($this->pdo, $data, $input, $operation === 'rowWrite'),
            default => throw new RuntimeException('Unsupported database action.', 400),
        };
    }

    private function data(array $structure): TableData
    {
        $columns = $primary = [];
        foreach ($structure['columns'] as $field) {
            $name = $field['name'];
            $type = $field['type'];
            $binary = in_array($type, ['blob','bytea'], true);
            $text = in_array($type, ['text','character','varchar','char','json','jsonb','citext','clob'], true);
            $columns[$name] = $field + compact('binary','text') + [
                'hasDefault'=>$field['default'] !== null || $field['nullable'] || $field['auto']];
            if ($field['primary']) $primary[$field['primary']] = $name;
        }
        ksort($primary);
        return new TableData($this->driver, $this->qualified($structure['table']), $columns, array_values($primary),
            true, true, $structure['revision']);
    }

    private function editor(string $operation, array $input): array
    {
        $plans = $catalog = [];
        $entries = $operation === 'queryApplyBatch' ? $input['writes'] : [$input];
        foreach ($entries as $entry) {
            $statement = SelectQuery::parse($entry['sql'] ?? null, $operation !== 'query', $this->driver);
            if ($statement['schema'] !== null && $statement['schema'] !== $this->schema) {
                throw new RuntimeException('Use a table in the selected schema.', 400);
            }
            if ($operation === 'query') {
                return ReadQuery::run($this->pdo, $statement, fn($name) => $this->data($this->structure($name)),
                    ($input['explain'] ?? '') === '1',$input);
            }
            $table = $statement['table'];
            $data = $catalog[$table] ??= $this->data($this->structure($table));
            if ($operation === 'queryPreview') return SqlMutation::preview($this->pdo, $data, $statement);
            $plans[] = SqlMutation::prepare($this->pdo, $data, $statement, $entry['snapshot']);
        }
        $results = [];
        foreach ($plans as $plan) $results[] = SqlMutation::execute($this->pdo, $plan);
        return $operation === 'queryApply' ? $results[0] : compact('results');
    }

    protected function diagram(): array
    {
        $list = $this->tables(121);
        $truncated = count($list) > 120;
        $tables = $relationships = $visible = [];
        $remaining = 6000;
        $links = 3000;
        foreach (array_slice($list, 0, 120) as $name) {
            $structure = $this->structure($name);
            $columns = [];
            foreach ($structure['columns'] as $field) {
                if (--$remaining < 0) { $truncated = true; break; }
                $visible[$name][$field['name']] = true;
                $columns[] = ['name'=>$field['name'], 'type'=>$field['label'], 'primary'=>(bool) $field['primary'], 'nullable'=>$field['nullable']];
            }
            $tables[] = compact('name','columns');
            foreach ($structure['foreignKeys'] as $fk) {
                if ($fk['schema'] !== $this->schema) continue;
                if (($links -= count($fk['columns'])) < 0) { $truncated = true; break; }
                $relationships[] = ['name'=>$fk['name'], 'from'=>$name, 'to'=>$fk['table'], 'columns'=>$fk['columns']];
            }
            if ($remaining < 0) break;
        }
        $relationships = array_values(array_filter($relationships, static function ($link) use ($visible) {
            foreach ($link['columns'] as [$from,$to]) {
                if (!isset($visible[$link['from']][$from], $visible[$link['to']][$to])) return false;
            }
            return true;
        }));
        return ['schema'=>$this->schema] + compact('tables','relationships','truncated');
    }
}
