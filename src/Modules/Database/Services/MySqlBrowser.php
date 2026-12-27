<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Configuration\Config;
use PDO;
use PDOException;
use RuntimeException;

/** Browse and edit tables in one configured schema. */
final class MySqlBrowser
{
    private const PAGE_SIZE = 25;
    private const MAX_OFFSET = 100000;
    public const SQL_TIMEOUT = 1800;
    public const BINARY = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit',
        'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection'];
    private const TEXT = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'enum', 'set', 'json'];

    public static function requireDriver(): void
    {
        if (!class_exists(PDO::class) || !in_array('mysql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('Enable the pdo_mysql PHP extension to browse databases.', 503);
        }
    }

    public static function environmentProfiles(): array
    {
        $setting = Config::get('FILEMAGICIAN_DATABASES');
        if ($setting === false || trim($setting) === '') return [];
        $profiles = json_decode($setting, true, 16);
        if (!is_array($profiles) || !array_is_list($profiles) || count($profiles) > 32) self::invalidConfig();
        $connections = [];
        foreach ($profiles as $index => $profile) {
            if (!is_array($profile)) self::invalidConfig();
            try {
                $connections['env-' . $index] = self::profile($profile, true);
            } catch (RuntimeException) {
                self::invalidConfig();
            }
        }
        return $connections;
    }

    public static function profile(#[\SensitiveParameter] array $input, bool $environment = false): array
    {
        $name = $input['name'] ?? null;
        $schema = $input['schema'] ?? null;
        $user = $input['user'] ?? null;
        $password = $input['password'] ?? null;
        $host = $input['host'] ?? 'localhost';
        $rawPort = $input['port'] ?? 3306;
        $port = filter_var($rawPort, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1, 'max_range'=>65535]]);
        $ca = $environment ? ($input['sslCa'] ?? null) : null;
        if (!self::validIdentifier($name) || trim($name) === '' || strlen($name) > 120 || !self::validIdentifier($schema)
            || !self::validIdentifier($user) || trim($user) === '' || !is_string($password) || str_contains($password, "\0")
            || (!$environment && (strlen($password) > 1024 || preg_match('//u', $password) !== 1))
            || !is_string($host) || !preg_match('/^[a-z0-9][a-z0-9.-]{0,252}$/iD', $host)
            || (!is_string($rawPort) && !is_int($rawPort)) || $port === false
            || ($ca !== null && (!is_string($ca) || !str_starts_with($ca, '/')))) {
            throw new RuntimeException('Enter a valid connection name, database, host, port, username and password.', 400);
        }
        if (in_array(strtolower($schema), ['mysql', 'sys', 'information_schema', 'performance_schema'], true)) {
            throw new RuntimeException('Choose an application database.', 400);
        }
        $name = trim($name);
        return compact('name', 'schema', 'user', 'password', 'host', 'port', 'ca');
    }

    public static function browse(#[\SensitiveParameter] array $profile, string $operation, array $input = []): array
    {
        $mutation = $operation === 'queryPreview' || $operation === 'queryApply';
        $apply = in_array($operation, ['queryApply', 'queryApplyBatch'], true);
        $sqlEditor = $operation === 'query' || $mutation || $apply;
        $statement = $operation === 'query' || $mutation ? self::editorStatement($profile['schema'], $input['sql'] ?? null, $mutation) : null;
        try {
            $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
                PDO::ATTR_STRINGIFY_FETCHES=>true, PDO::ATTR_TIMEOUT=>4, \Pdo\Mysql::ATTR_LOCAL_INFILE=>false,
                \Pdo\Mysql::ATTR_MULTI_STATEMENTS=>false];
            if ($operation === 'rowWrite' || $apply) $options[\Pdo\Mysql::ATTR_FOUND_ROWS] = true;
            if ($sqlEditor && function_exists('set_time_limit')) set_time_limit(self::SQL_TIMEOUT + 30);
            $readTimeout = (int) ini_get('mysqlnd.net_read_timeout');
            if ($sqlEditor && $readTimeout > 0 && $readTimeout < self::SQL_TIMEOUT + 10) {
                ini_set('mysqlnd.net_read_timeout', (string) (self::SQL_TIMEOUT + 10));
            }
            $ca = $profile['ca'];
            if ($ca === null && !in_array(strtolower($profile['host']), ['localhost', '127.0.0.1'], true)) {
                $locations = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
                foreach (['ini_cafile', 'default_cert_file'] as $setting) {
                    $candidate = $locations[$setting] ?? '';
                    if ($candidate !== '' && is_file($candidate) && is_readable($candidate)) { $ca = $candidate; break; }
                }
                if ($ca === null) throw new RuntimeException('The PHP host needs a trusted CA bundle to connect to a remote database.', 503);
            }
            if ($ca !== null) {
                if (!defined(\Pdo\Mysql::class . '::ATTR_SSL_VERIFY_SERVER_CERT')) {
                    throw new RuntimeException('This PDO MySQL build cannot verify the remote database certificate.', 503);
                }
                $options[\Pdo\Mysql::ATTR_SSL_CA] = $ca;
                $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
            // PDO treats localhost as a Unix socket and ignores the port in that mode.
            $host = strtolower($profile['host']) === 'localhost' && $profile['port'] !== 3306
                ? '127.0.0.1' : $profile['host'];
            $pdo = new PDO('mysql:host=' . $host . ';port=' . $profile['port'] . ';charset=utf8mb4',
                $profile['user'], $profile['password'], $options);
            if ($ca !== null && !$pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1)) {
                throw new RuntimeException('The database did not negotiate TLS.', 503);
            }
            $timeout = $sqlEditor ? self::SQL_TIMEOUT : 5;
            if (stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB') !== false) {
                $pdo->exec('SET SESSION max_statement_time = ' . $timeout);
            } else {
                $pdo->exec('SET SESSION max_execution_time = ' . ($timeout * 1000));
            }
            if (in_array($operation, ['objectDetail', 'objectChange'], true)) {
                $kind = $input['kind'] ?? null;
                $name = $input['name'] ?? null;
                if (!is_string($kind) || !self::validIdentifier($name)) throw new RuntimeException('Invalid database object.', 400);
                return $operation === 'objectDetail' ? DatabaseObjects::detail($pdo, $profile['schema'], $kind, $name)
                    : DatabaseObjects::change($pdo, $profile['schema'], $kind, $name, $input);
            }
            if ($operation === 'rowWrite' || $operation === 'schemaApply' || $apply) {
                $pdo->exec("SET SESSION sql_mode = IF(FIND_IN_SET('STRICT_ALL_TABLES', @@sql_mode), @@sql_mode,
                    CONCAT_WS(',', NULLIF(@@sql_mode, ''), 'STRICT_ALL_TABLES'))");
                if ($operation === 'schemaApply') {
                    $pdo->exec('SET SESSION lock_wait_timeout = 8, foreign_key_checks = 1');
                    return self::changeStructure($pdo, $profile, $input, true);
                }
                if ($apply) {
                    $pdo->exec('SET SESSION lock_wait_timeout = 8, innodb_lock_wait_timeout = 8, foreign_key_checks = 1');
                    $schema = $profile['schema'];
                    $writes = $operation === 'queryApply' ? [[$statement, $input['snapshot']]] : array_map(
                        static fn(array $item) => [self::editorStatement($schema, $item['sql'], true), $item['snapshot']], $input['writes']);
                    $results = self::sqlTransaction($pdo, $schema, $writes);
                    return $operation === 'queryApply' ? $results[0] : ['results'=>$results];
                }
                return self::rowAction($pdo, $profile['schema'], $input, true);
            }
            $pdo->exec('START TRANSACTION READ ONLY');
            try {
                $schema = $profile['schema'];
                return match ($operation) {
                    'test' => self::testSchema($pdo, $schema),
                    'tables' => self::tables($pdo, $schema),
                    'schema' => self::schemaDiagram($pdo, $schema),
                    'structure' => self::structure($pdo, $schema, $input['table'] ?? null),
                    'schemaPreview' => self::changeStructure($pdo, $profile, $input, false),
                    'rowForm' => self::rowAction($pdo, $schema, $input, false),
                    'rows' => self::rows($pdo, $schema, $input),
                    'query' => self::rows($pdo, $schema, ['table'=>$statement['table']], $statement),
                    'queryPreview' => self::sqlMutation($pdo, $schema, $statement),
                    'objects' => DatabaseObjects::catalog($pdo, $schema),
                };
            } finally {
                $pdo->exec('ROLLBACK');
            }
        } catch (PDOException $error) {
            $code = (int) ($error->errorInfo[1] ?? 0);
            if ($operation === 'objectChange') {
                if (in_array($code, [1044, 1142, 1227, 1305, 1370, 1419], true)) {
                    throw new RuntimeException('This database account lacks permission for that object action.', 403);
                }
                if (($input['action'] ?? null) === 'schedule') {
                    throw new RuntimeException('The database rejected the event schedule. Check the dates, time zone and supported range.', 409);
                }
                if (($input['action'] ?? null) === 'applyDefinition') {
                    throw new RuntimeException($code === 1064 ? 'The database rejected the SQL syntax. Edit the proposed body and review it again.'
                        : 'The database could not replace the definition. Refresh the object before retrying.', 409);
                }
                throw new RuntimeException('The database could not complete the object action. Check the object and its dependencies.', 409);
            }
            if ($operation === 'schemaApply') {
                [$message, $status] = match ($code) {
                    1044, 1142, 1143, 1227 => ['This database account lacks permission to alter the table.', 403],
                    1062 => ['Existing rows violate the proposed unique index or primary key.', 409],
                    1205, 1213 => ['The table is busy. Review the changes before retrying.', 409],
                    1025, 1215, 1451, 1452, 150, 1553, 1828, 1829, 1832, 1833, 1846, 3780 =>
                        ['A table dependency or foreign-key constraint prevents this change.', 409],
                    1064, 1071, 1072, 1075, 1089, 1101, 1138, 1167, 1170, 1171 =>
                        ['The database rejected this column or index definition. Review the batch.', 400],
                    default => ['The database could not apply the changes. Refresh Structure before retrying.', 503],
                };
                throw new RuntimeException($message, $status);
            }
            if ($operation === 'rowWrite' || $apply) {
                $message = match ($code) {
                    1048, 1364 => 'Enter values for all required fields.',
                    1062 => 'A row with that primary or unique key already exists.',
                    1142, 1143 => 'This database account lacks permission for this row action.',
                    1264, 1265, 1292, 1366, 1406, 3140, 3819, 4025 => 'A value does not match its column type, length or constraint.',
                    1451, 1452 => 'A foreign-key constraint prevents this change.',
                    1205, 1213 => 'The table is busy. Try again.',
                    default => null
                };
                if ($message !== null) throw new RuntimeException($message, match ($code) {
                    1142, 1143 => 403, 1062, 1205, 1213, 1451, 1452 => 409, default => 400
                });
            }
            if (in_array($code, [1969, 3024], true)) throw new RuntimeException('The database query timed out. Try a narrower filter.', 503);
            if (in_array($code, [1142, 1143], true)) throw new RuntimeException('This account cannot read the table. Check its SELECT permissions.', 403);
            if ($code === 1146) throw new RuntimeException('The table no longer exists. Refresh the database sidebar.', 404);
            throw new RuntimeException('The database request failed. Check the connection settings and account privileges.', 503);
        }
    }

    private static function testSchema(PDO $pdo, string $schema): array
    {
        $query = $pdo->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE ' . self::catalogName('SCHEMA_NAME'));
        $query->execute([$schema, $schema]);
        if ($query->fetchColumn() === false) {
            throw new RuntimeException('The database is missing or this account cannot access it.', 404);
        }
        return ['tested'=>true];
    }

    private static function tables(PDO $pdo, string $schema): array
    {
        return ['tables'=>array_column(self::baseTables($pdo, $schema), 'TABLE_NAME')];
    }

    private static function catalogName(string $column): string
    {
        return "(BINARY $column = BINARY ? OR (@@lower_case_table_names <> 0 AND BINARY LOWER($column) = BINARY LOWER(?)))";
    }

    private static function baseTables(PDO $pdo, string $schema, ?string $table = null, ?int $limit = null): array
    {
        $sql = "SELECT TABLE_SCHEMA, TABLE_NAME, ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_TYPE = 'BASE TABLE' AND "
            . self::catalogName('TABLE_SCHEMA');
        $values = [$schema, $schema];
        if ($table !== null) {
            $sql .= ' AND ' . self::catalogName('TABLE_NAME');
            array_push($values, $table, $table);
        }
        $query = $pdo->prepare($sql . ' ORDER BY TABLE_NAME' . ($limit === null ? '' : ' LIMIT ' . $limit));
        $query->execute($values);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function schemaDiagram(PDO $pdo, string $schema): array
    {
        $tableLimit = 120;
        $columnLimit = 6000;
        $foreignColumnLimit = 3000;
        $catalog = self::baseTables($pdo, $schema, limit:$tableLimit + 1);
        $truncated = count($catalog) > $tableLimit;
        $relationships = $tables = [];
        if (!$catalog) return compact('schema', 'tables', 'relationships', 'truncated');
        $schema = $catalog[0]['TABLE_SCHEMA'];
        $fold = (int) $pdo->query('SELECT @@lower_case_table_names')->fetchColumn() !== 0;
        $keyFor = static function (string $name) use ($fold): string {
            if (!$fold) return $name;
            return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
        };
        foreach (array_slice($catalog, 0, $tableLimit) as $item) {
            $name = $item['TABLE_NAME'];
            $tables[$keyFor($name)] = ['name'=>$name, 'columns'=>[]];
        }
        $names = array_map(static fn(array $table) => $table['name'], array_values($tables));
        $placeholders = implode(', ', array_fill(0, count($names), '?'));
        $condition = self::catalogName('TABLE_SCHEMA') . " AND TABLE_NAME IN ($placeholders)";
        $query = $pdo->prepare("SELECT TABLE_NAME, COLUMN_NAME, LEFT(COLUMN_TYPE, 160) AS type, COLUMN_KEY, IS_NULLABLE
            FROM INFORMATION_SCHEMA.COLUMNS WHERE $condition ORDER BY TABLE_NAME, ORDINAL_POSITION LIMIT " . ($columnLimit + 1));
        $query->execute([$schema, $schema, ...$names]);
        $columns = $query->fetchAll(PDO::FETCH_ASSOC);
        $truncated = $truncated || count($columns) > $columnLimit;
        foreach (array_slice($columns, 0, $columnLimit) as $column) {
            $key = $keyFor($column['TABLE_NAME']);
            if (!isset($tables[$key])) continue;
            $tables[$key]['columns'][$column['COLUMN_NAME']] = ['name'=>$column['COLUMN_NAME'], 'type'=>$column['type'],
                'primary'=>$column['COLUMN_KEY'] === 'PRI', 'nullable'=>$column['IS_NULLABLE'] === 'YES'];
        }
        $reference = self::catalogName('REFERENCED_TABLE_SCHEMA');
        $query = $pdo->prepare("SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE $condition AND $reference
            ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION LIMIT " . ($foreignColumnLimit + 1));
        $query->execute([$schema, $schema, ...$names, $schema, $schema]);
        $keys = $query->fetchAll(PDO::FETCH_ASSOC);
        $truncated = $truncated || count($keys) > $foreignColumnLimit;
        foreach (array_slice($keys, 0, $foreignColumnLimit) as $key) {
            $from = $keyFor($key['TABLE_NAME']);
            $to = $keyFor($key['REFERENCED_TABLE_NAME']);
            $column = $key['COLUMN_NAME'];
            $target = $key['REFERENCED_COLUMN_NAME'];
            if (!isset($tables[$from]['columns'][$column], $tables[$to]['columns'][$target])) continue;
            $name = $key['CONSTRAINT_NAME'];
            $id = $from . "\0" . $name;
            $relationships[$id] ??= ['name'=>$name, 'from'=>$tables[$from]['name'], 'to'=>$tables[$to]['name'], 'columns'=>[]];
            $relationships[$id]['columns'][] = [$column, $target];
        }
        foreach ($tables as &$table) $table['columns'] = array_values($table['columns']);
        unset($table);
        $tables = array_values($tables);
        $relationships = array_values($relationships);
        return compact('schema', 'tables', 'relationships', 'truncated');
    }

    private static function resolveTable(PDO $pdo, string $schema, string $table): array
    {
        $matches = self::baseTables($pdo, $schema, $table);
        if (count($matches) !== 1) throw new RuntimeException('This base table is no longer listed. Refresh the database sidebar.', 404);
        return [$matches[0]['TABLE_SCHEMA'], $matches[0]['TABLE_NAME'], $matches[0]['ENGINE']];
    }

    private static function rowAction(PDO $pdo, string $schema, array $input, bool $write): array
    {
        $table = $input['table'] ?? null;
        if (!self::validIdentifier($table)) throw new RuntimeException('Invalid table.', 400);
        [$schema, $table, $engine] = self::resolveTable($pdo, $schema, $table);
        $qualified = self::quote($schema) . '.' . self::quote($table);
        if (!$write || !array_key_exists('batch', $input)) return TableRows::action($pdo, $qualified, $engine, $input, $write);
        $pdo->beginTransaction();
        try {
            // Hold a metadata lock while checking the engine and applying the batch.
            $pdo->query("SELECT 1 FROM $qualified LIMIT 0")->closeCursor();
            [, , $engine] = self::resolveTable($pdo, $schema, $table);
            $result = TableRows::action($pdo, $qualified, $engine, $input, true);
            $pdo->commit();
            return $result;
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    private static function editorStatement(string $schema, mixed $sql, bool $mutation): array
    {
        $statement = SelectQuery::parse($sql, $mutation);
        if ($statement['schema'] !== null && $statement['schema'] !== $schema) {
            throw new RuntimeException('Use a table in the connection’s database.', 400);
        }
        return $statement;
    }

    private static function mutationTable(PDO $pdo, string $schema, string $table): string
    {
        if (!self::validIdentifier($table)) throw new RuntimeException('Invalid table.', 400);
        [$schema, $table, $engine] = self::resolveTable($pdo, $schema, $table);
        if (!TableRows::supportsBatch($engine)) throw new RuntimeException('SQL change previews require an InnoDB table.', 400);
        return self::quote($schema) . '.' . self::quote($table);
    }

    private static function sqlMutation(PDO $pdo, string $schema, array $statement): array
    {
        return SqlMutation::preview($pdo, self::mutationTable($pdo, $schema, $statement['table']), $statement);
    }

    private static function sqlTransaction(PDO $pdo, string $schema, array $writes): array
    {
        $pdo->beginTransaction();
        try {
            $tables = [];
            foreach ($writes as [$statement]) $tables[$statement['table']] = null;
            ksort($tables, SORT_STRING);
            foreach ($tables as $name => &$qualified) {
                $qualified = self::mutationTable($pdo, $schema, (string) $name);
                $pdo->query("SELECT 1 FROM $qualified LIMIT 0")->closeCursor();
                self::mutationTable($pdo, $schema, (string) $name);
            }
            unset($qualified);
            $plans = [];
            // Check every preview against the initial state before executing any write.
            foreach ($writes as [$statement, $snapshot]) {
                $plans[] = SqlMutation::prepare($pdo, $tables[$statement['table']], $statement, $snapshot);
            }
            $results = [];
            foreach ($plans as $plan) $results[] = SqlMutation::execute($pdo, $plan);
            $pdo->commit();
            return $results;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
                foreach ($pdo->query('SHOW WARNINGS') as $warning) {
                    if ((int) $warning['Code'] === 1196) {
                        throw new RuntimeException('InnoDB changes rolled back. The database reported changes to nontransactional tables that could not be rolled back.', 409);
                    }
                }
            }
            throw $error;
        }
    }

    public static function primaryColumns(PDO $pdo, string $qualified): array
    {
        $primary = [];
        foreach ($pdo->query("SHOW INDEX FROM $qualified WHERE Key_name = 'PRIMARY'") as $key) {
            $primary[(int) $key['Seq_in_index']] = $key['Column_name'];
        }
        ksort($primary, SORT_NUMERIC);
        return array_values($primary);
    }

    private static function structure(PDO $pdo, string $schema, mixed $table): array
    {
        if (!self::validIdentifier($table)) throw new RuntimeException('Invalid table.', 400);
        [$schema, $table, $engine] = self::resolveTable($pdo, $schema, $table);
        $qualified = self::quote($schema) . '.' . self::quote($table);
        $fields = $pdo->query('SHOW FULL COLUMNS FROM ' . $qualified)->fetchAll(PDO::FETCH_ASSOC);
        if (!$fields) throw new RuntimeException('This account cannot read the table columns. Check its SELECT permissions.', 403);
        $columns = array_map(static fn(array $field): array => ['name'=>$field['Field'], 'label'=>$field['Type'],
            'nullable'=>$field['Null'] === 'YES', 'key'=>$field['Key'], 'default'=>$field['Default'],
            'extra'=>$field['Extra'], 'collation'=>$field['Collation'], 'comment'=>$field['Comment']], $fields);

        $indexes = $indexParts = [];
        foreach ($pdo->query('SHOW INDEX FROM ' . $qualified) as $entry) {
            $name = $entry['Key_name'];
            $indexes[$name] ??= ['name'=>$name, 'unique'=>(int) $entry['Non_unique'] === 0, 'type'=>$entry['Index_type']];
            $indexParts[$name][(int) $entry['Seq_in_index']] = ['name'=>$entry['Column_name'] ?? $entry['Expression'] ?? 'Expression',
                'prefix'=>$entry['Sub_part'], 'descending'=>$entry['Collation'] === 'D'];
        }
        foreach ($indexes as $name => &$index) {
            ksort($indexParts[$name], SORT_NUMERIC);
            $index['columns'] = array_values($indexParts[$name]);
        }
        unset($index);

        $query = $pdo->prepare('SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_SCHEMA, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
            FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE ' . self::catalogName('TABLE_SCHEMA') . ' AND '
            . self::catalogName('TABLE_NAME') . ' AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION');
        $query->execute([$schema, $schema, $table, $table]);
        $foreignKeys = [];
        foreach ($query as $entry) {
            $name = $entry['CONSTRAINT_NAME'];
            $foreignKeys[$name] ??= ['name'=>$name, 'schema'=>$entry['REFERENCED_TABLE_SCHEMA'], 'table'=>$entry['REFERENCED_TABLE_NAME'], 'columns'=>[]];
            $foreignKeys[$name]['columns'][] = [$entry['COLUMN_NAME'], $entry['REFERENCED_COLUMN_NAME']];
        }
        $ddl = null;
        // External storage engines can include remote connection strings in their table definitions.
        if (in_array(strtoupper((string) $engine), ['INNODB', 'MYISAM', 'ARIA', 'MEMORY', 'ARCHIVE', 'CSV', 'BLACKHOLE'], true)) {
            $definition = (string) $pdo->query('SHOW CREATE TABLE ' . $qualified)->fetchColumn(1);
            if (strlen($definition) <= 262144 && !preg_match('/\bCONNECTION\s*=/i', $definition)) $ddl = $definition;
        }
        $editable = $ddl !== null && SchemaChanges::supports((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $engine);
        return ['schema'=>$schema, 'table'=>$table, 'columns'=>$columns, 'indexes'=>array_values($indexes),
            'foreignKeys'=>array_values($foreignKeys), 'ddl'=>$ddl, 'revision'=>$editable ? SchemaChanges::revision($ddl) : null,
            'columnTypes'=>$editable ? SchemaChanges::TYPES : []];
    }

    private static function changeStructure(PDO $pdo, #[\SensitiveParameter] array $profile, array $input, bool $apply): array
    {
        $table = $input['table'] ?? null;
        if (!self::validIdentifier($table)) throw new RuntimeException('Invalid table.', 400);
        [$schema, $table] = self::resolveTable($pdo, $profile['schema'], $table);
        if ($apply) SchemaChanges::lock($pdo, $schema, $table);
        // The non-persistent connection releases the named lock on return or failure.
        $structure = self::structure($pdo, $schema, $table);
        $sql = SchemaChanges::plan($structure, $input);
        $token = hash('sha256', json_encode([$profile['host'], $profile['port'], $profile['user'], $structure['revision'], $sql], JSON_THROW_ON_ERROR));
        if (!$apply) return ['sql'=>$sql, 'token'=>$token];
        if (($input['preview'] ?? null) !== $token) throw new RuntimeException('Preview the current batch before applying it.', 409);
        $pdo->exec($sql);
        return ['applied'=>true];
    }

    private static function rows(PDO $pdo, string $schema, array $input, ?array $statement = null): array
    {
        $table = $input['table'] ?? null;
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,
            'max_range'=>intdiv(self::MAX_OFFSET, self::PAGE_SIZE) + 1]]);
        $direction = $input['direction'] ?? 'asc';
        if (!self::validIdentifier($table) || $page === false || !in_array($direction, ['asc', 'desc'], true)) {
            throw new RuntimeException('Invalid table, page or sort direction.', 400);
        }
        [$schema, $table, $engine] = self::resolveTable($pdo, $schema, $table);
        $qualified = self::quote($schema) . '.' . self::quote($table);
        // Resolve the same catalog entry as the sidebar, then let the server open it for column metadata.
        $columns = $pdo->query('SHOW FULL COLUMNS FROM ' . $qualified)->fetchAll(PDO::FETCH_ASSOC);
        if (!$columns) throw new RuntimeException('This account cannot read the table columns. Check its SELECT permissions.', 403);
        if (count($columns) > 128) throw new RuntimeException('The preview supports tables with up to 128 columns.', 413);
        $primary = $statement === null ? self::primaryColumns($pdo, $qualified) : [];

        $select = $orderable = $operators = $textColumns = $columnMap = $display = [];
        foreach ($columns as $metadata) {
            [$name, $label, $type, $identifier, $binary, $generated, $auto] = self::columnMetadata($metadata, 160);
            // Preserve the type label within a UTF-8 character boundary.
            if (preg_match('//u', $label) !== 1) $label = $type;
            $column = compact('name', 'type', 'label');
            $column['nullable'] = $metadata['Null'] === 'YES';
            $column['key'] = $metadata['Key'];
            $column['editable'] = !$binary && !$auto && !$generated;
            $text = $metadata['Collation'] !== null || in_array($type, self::TEXT, true);
            $select[$name] = self::previewColumn($identifier, $binary, $text);
            $column['sortable'] = !$binary && $column['type'] !== 'json';
            $column['operators'] = $binary || $column['type'] === 'json' ? ['null', 'not-null']
                : ($text ? ['equals', 'contains', 'null', 'not-null'] : ['equals', 'null', 'not-null']);
            $operators[$name] = $column['operators'];
            $textColumns[$name] = $text;
            if ($column['sortable']) $orderable[$name] = $identifier;
            $columnMap[$name] = $column;
            $display[] = $column;
        }
        if ($statement !== null) {
            return self::queryRows($pdo, $schema, $table, $statement, $columnMap, $select, $orderable);
        }
        $order = [];
        $sort = $input['sort'] ?? null;
        if ($sort !== null) {
            if (!is_string($sort) || !isset($orderable[$sort])) throw new RuntimeException('Column cannot be sorted.', 400);
            $order[] = $orderable[$sort] . ' ' . strtoupper($direction);
        }
        $keys = array_values(array_intersect($primary, array_keys($select)));
        foreach ($keys ?: array_keys($orderable) as $name) {
            if ($sort !== (string) $name) $order[] = self::quote((string) $name) . ' ASC';
        }
        [$where, $values] = self::filters($input['filters'] ?? '[]', $operators, $textColumns);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $insertable = TableRows::supportsEngine($engine);
        $identity = $insertable ? TableRows::identityColumns($primary, $display) : [];
        $projection = [...$select, ...array_map(static fn(string $name) => 'CAST(' . self::quote($name) . ' AS CHAR)', $identity)];
        $rows = $pdo->prepare('SELECT ' . implode(', ', $projection) . ' FROM ' . $qualified
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ($order ? ' ORDER BY ' . implode(', ', $order) : '')
            . ' LIMIT ' . (self::PAGE_SIZE + 1) . ' OFFSET ' . $offset);
        $rows->execute($values);
        $result = $rows->fetchAll(PDO::FETCH_NUM);
        $more = count($result) > self::PAGE_SIZE;
        $result = array_slice($result, 0, self::PAGE_SIZE);
        $rowIds = [];
        if ($identity) {
            foreach ($result as &$row) $rowIds[] = TableRows::encodeIdentity(array_splice($row, count($display)));
            unset($row);
        }
        return ['columns'=>$display, 'rows'=>$result, 'rowIds'=>$rowIds, 'insertable'=>$insertable, 'batchEditable'=>TableRows::supportsBatch($engine), 'page'=>$page, 'offset'=>$offset,
            'hasNext'=>$more && $offset < self::MAX_OFFSET, 'limitReached'=>$more && $offset >= self::MAX_OFFSET];
    }

    private static function queryRows(PDO $pdo, string $schema, string $table, array $statement, array $columns,
        array $preview, array $orderable): array
    {
        $names = $statement['columns'] ?: array_keys($columns);
        $display = $select = $order = [];
        foreach ($names as $name) {
            if (!isset($columns[$name])) throw new RuntimeException('A selected column does not exist.', 400);
            $display[] = ['name'=>$columns[$name]['name'], 'label'=>$columns[$name]['label'], 'sortable'=>false];
            $select[] = $preview[$name];
        }
        [$conditions, $values] = self::queryConditions($statement['conditions'], $columns, $orderable);
        foreach ($statement['order'] as [$name, $direction]) {
            if (!isset($orderable[$name])) throw new RuntimeException('A column in ORDER BY cannot be sorted.', 400);
            $order[] = $orderable[$name] . ' ' . $direction;
        }
        $limit = $statement['limit'];
        $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . self::quote($schema) . '.' . self::quote($table)
            . ($conditions ? ' WHERE ' . implode(' AND ', $conditions) : '')
            . ($order ? ' ORDER BY ' . implode(', ', $order) : '') . ' LIMIT ' . ($limit + 1);
        $query = $pdo->prepare($sql);
        $query->execute($values);
        $rows = $query->fetchAll(PDO::FETCH_NUM);
        return ['columns'=>$display, 'rows'=>array_slice($rows, 0, $limit), 'hasMore'=>count($rows) > $limit];
    }

    /** @return array{string, string, string, string, bool, bool, bool} Name, label, type, quoted name, binary, generated, auto-increment. */
    public static function columnMetadata(array $field, ?int $labelLimit = null): array
    {
        $name = $field['Field'];
        $label = $labelLimit === null ? $field['Type'] : substr($field['Type'], 0, $labelLimit);
        $type = strtolower(substr($label, 0, strcspn($label, '( ')));
        $extra = strtolower($field['Extra']);
        return [$name, $label, $type, self::quote($name), in_array($type, self::BINARY, true),
            preg_match('/\b(virtual|stored|persistent) generated\b/', $extra) === 1, str_contains($extra, 'auto_increment')];
    }

    public static function previewColumn(string $identifier, bool $binary, bool $text): string
    {
        if ($binary) return "CONCAT('[', OCTET_LENGTH($identifier), ' bytes]')";
        return $text ? "IF(CHAR_LENGTH($identifier) > 256, CONCAT(LEFT($identifier, 256), '…'), $identifier)" : $identifier;
    }

    public static function queryConditions(array $conditions, array $columns, array $comparable): array
    {
        $where = $values = [];
        foreach ($conditions as [$name, $operator, $value, $scale]) {
            if (!isset($columns[$name]) || ($value !== null && !isset($comparable[$name]))) {
                throw new RuntimeException('A column in WHERE cannot be used with that comparison.', 400);
            }
            $operand = $scale === null ? '?' : "CAST(? AS DECIMAL(65, $scale))";
            $where[] = self::quote($name) . ' ' . $operator . ($value === null ? '' : ' ' . $operand);
            if ($value !== null) $values[] = $value;
        }
        return [$where, $values];
    }

    private static function filters(mixed $encoded, array $allowed, array $textColumns): array
    {
        $filters = is_string($encoded) && strlen($encoded) <= 24000 ? json_decode($encoded, true, 8) : null;
        if (!is_array($filters) || !array_is_list($filters) || count($filters) > 5) throw new RuntimeException('Invalid column filters.', 400);
        $conditions = $values = [];
        foreach ($filters as $filter) {
            $name = $filter['column'] ?? null;
            $operator = $filter['operator'] ?? null;
            $value = $filter['value'] ?? '';
            if (!is_string($name) || !isset($allowed[$name]) || !in_array($operator, $allowed[$name], true)
                || !is_string($value) || strlen($value) > 1024) throw new RuntimeException('Invalid column filter.', 400);
            $identifier = self::quote($name);
            // Compare scalar values in their displayed form, including integers larger than JS or SQL floating-point precision.
            $operand = $operator === 'equals' && !$textColumns[$name] ? "CAST($identifier AS CHAR)" : $identifier;
            $conditions[] = $operand . match ($operator) {
                'null' => ' IS NULL', 'not-null' => ' IS NOT NULL', 'contains' => " LIKE ? ESCAPE '!'", 'equals' => ' = ?',
            };
            if ($operator === 'contains') $values[] = '%' . strtr($value, ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%';
            if ($operator === 'equals') $values[] = $value;
        }
        return [$conditions, $values];
    }

    private static function validIdentifier(mixed $value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 256 && preg_match('/^[^\x00-\x1f\x7f]+$/uD', $value) === 1;
    }

    public static function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    private static function invalidConfig(): never
    {
        throw new RuntimeException('Check the server’s FILEMAGICIAN_DATABASES configuration.', 503);
    }
}
