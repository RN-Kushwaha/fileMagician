<?php
declare(strict_types=1);

use Tests\SiteTest;

final class DatabaseTest extends SiteTest
{
    public function testNewConnectionAcceptsAnEmptyPassword(): void
    {
        $profile = FileMagician\Modules\Database\Services\MySqlBrowser::profile([
            'name'=>'Local database', 'schema'=>'demo', 'user'=>'reader', 'password'=>'',
        ]);
        self::assertSame('', $profile['password']);
    }

    public function testCatalogRequiresSignInAndCsrfAndExposesOnlyPublicFields(): void
    {
        if (!class_exists(PDO::class) || !in_array('mysql', PDO::getAvailableDrivers(), true)) self::markTestSkipped('pdo_mysql unavailable.');
        $site = $this->server(['FM_DATABASES'=>json_encode([[
            'name'=>'Site database', 'schema'=>'site_schema', 'user'=>'private_user', 'password'=>'private_password',
        ]], JSON_THROW_ON_ERROR)]);
        $endpoint = '?route=databaseApi';
        $catalog = ['operation'=>'connections'];
        $site->request('?route=database', status:302);
        self::assertStringContainsString('database', $site->headers['location']);
        $site->request($endpoint, $catalog, 302);
        $site->login($this->password);
        self::assertStringContainsString('id="dbConnectionForm"', $site->request('?route=database'));
        self::assertSame('no-store', $site->headers['cache-control']);
        $site->request($endpoint, status:405);
        $token = $site->csrf;
        $site->csrf = 'invalid';
        $site->request($endpoint, $catalog, 403);
        $site->csrf = $token;
        $body = $site->request($endpoint, $catalog);
        self::assertSame('no-store', $site->headers['cache-control']);
        self::assertSame(['connections'=>[['id'=>'env-0', 'name'=>'Site database', 'schema'=>'site_schema']]], json_decode($body, true));
        $site->request($endpoint, ['operation'=>'tables', 'connection'=>'5'], 404);
        $site->request($endpoint, ['operation'=>'test', 'host'=>'invalid host'], 400);
        foreach (['SHOW TABLES', 'SELECT * FROM records; SELECT * FROM records', 'SELECT COUNT(*) FROM records INTO OUTFILE \'x\''] as $sql) {
            $site->request($endpoint, ['operation'=>'query', 'connection'=>'env-0', 'sql'=>$sql], 400);
        }
        $site->request($endpoint, ['operation'=>'write'], 400);
        foreach (['connection', 'testSaved', 'update', 'delete'] as $operation) {
            $site->request($endpoint, ['operation'=>$operation, 'connection'=>'env-0'], 404);
        }
    }

    public function testListedTableOpensOnACaseInsensitiveServer(): void
    {
        $port = getenv('FM_DATABASE_CASE_TEST_PORT');
        if (!$port) self::markTestSkipped('Requires a disposable server with case-insensitive identifiers.');
        $site = $this->server(['FM_DATABASES'=>json_encode([[
            'name'=>'Fixture', 'schema'=>'hostPulse', 'host'=>'127.0.0.1', 'port'=>(int) $port,
            'user'=>'fixture_reader', 'password'=>'fixture-pass',
        ]], JSON_THROW_ON_ERROR)]);
        $site->login($this->password);
        $api = '?route=databaseApi';
        $fixture = ['connection'=>'env-0'];
        $tables = json_decode($site->request($api, ['operation'=>'tables'] + $fixture), true);
        self::assertSame(['tables'=>['tbl_admin']], $tables);
        foreach ([$tables['tables'][0], 'tbl_Admin'] as $table) {
            $rows = json_decode($site->request($api, ['operation'=>'rows', 'table'=>$table] + $fixture), true);
            self::assertSame([['1', 'first']], $rows['rows']);
            self::assertSame(['id', 'name'], array_column($rows['columns'], 'name'));
            self::assertSame([false, true], array_column($rows['columns'], 'nullable'));
            self::assertSame(['PRI', ''], array_column($rows['columns'], 'key'));
        }
    }

    public function testDiagramReadsForeignKeysAndColumnMetadata(): void
    {
        $ports = getenv('FM_DATABASE_GRAPH_TEST_PORTS');
        if (!$ports) self::markTestSkipped('Requires disposable schema fixtures.');
        foreach (explode(',', $ports) as $port) {
            $site = $this->server(['FM_DATABASES'=>json_encode([[
                'name'=>'ER fixture', 'schema'=>'er_fixture', 'host'=>'127.0.0.1', 'port'=>(int) $port,
                'user'=>'fixture_reader', 'password'=>'fixture-pass',
            ]], JSON_THROW_ON_ERROR)]);
            $site->login($this->password);
            $result = json_decode($site->request('?route=databaseApi', ['operation'=>'schema','connection'=>'env-0']), true);
            self::assertSame(['child', 'parent'], array_column($result['tables'], 'name'));
            self::assertFalse($result['truncated']);
            self::assertSame(['parent_id', 'parent_part'], array_column($result['tables'][0]['columns'], 'name'));
            self::assertSame([true, true], array_column($result['tables'][1]['columns'], 'primary'));
            self::assertSame([['name'=>'child_parent', 'from'=>'child', 'to'=>'parent',
                'columns'=>[['parent_id', 'id'], ['parent_part', 'part']]]], $result['relationships']);
            $api = '?route=databaseApi';
            $structure = ['operation'=>'structure', 'connection'=>'env-0'];
            $parent = json_decode($site->request($api, $structure + ['table'=>'parent']), true);
            self::assertSame(['id', 'part'], array_column($parent['columns'], 'name'));
            self::assertArrayHasKey('default', $parent['columns'][1]);
            self::assertSame('PRIMARY', $parent['indexes'][0]['name']);
            self::assertTrue($parent['indexes'][0]['unique']);
            self::assertSame(['id', 'part'], array_column($parent['indexes'][0]['columns'], 'name'));
            self::assertStringContainsString('CREATE TABLE', $parent['ddl']);
            $child = json_decode($site->request($api, $structure + ['table'=>'child']), true);
            self::assertSame([['name'=>'child_parent', 'schema'=>'er_fixture', 'table'=>'parent',
                'columns'=>[['parent_id', 'id'], ['parent_part', 'part']]]], $child['foreignKeys']);
            $site->request($api, $structure + ['table'=>'missing'], 404);
        }
    }

    public function testSchemaBatchesRequireReviewAndCurrentStructure(): void
    {
        $ports = getenv('FM_DATABASE_SCHEMA_TEST_PORTS');
        if (!$ports) self::markTestSkipped('Requires disposable schema-editing fixtures.');
        foreach (explode(',', $ports) as $port) {
            $profile = ['name'=>'Schema fixture', 'schema'=>'schema_fixture', 'host'=>'127.0.0.1',
                'port'=>(int) $port, 'password'=>'fixture-pass'];
            $site = $this->server(['FM_DATABASES'=>json_encode([
                $profile + ['user'=>'fixture_editor'], $profile + ['user'=>'fixture_reader'],
            ], JSON_THROW_ON_ERROR)]);
            $site->login($this->password);
            $api = '?route=databaseApi';
            $table = ['table'=>'records', 'connection'=>'env-0'];
            $inspect = ['operation'=>'structure'] + $table;
            $structure = json_decode($site->request($api, $inspect), true);
            self::assertNotNull($structure['revision']);
            $batch = ['revision'=>$structure['revision'], 'changes'=>json_encode([
                ['kind'=>'addColumn','name'=>'new_col','type'=>'TEXT'],
                ['kind'=>'renameColumn','name'=>'old_name','target'=>'renamed'],
                ['kind'=>'dropIndex','name'=>'obsolete_idx'],
                ['kind'=>'dropColumn','name'=>'obsolete'],
                ['kind'=>'addIndex','name'=>'renamed_idx','type'=>'unique','columns'=>['renamed','id']],
            ], JSON_THROW_ON_ERROR)] + $table;
            $preview = ['operation'=>'schemaPreview'] + $batch;
            $apply = ['operation'=>'schemaApply'] + $batch;
            $site->request($api, $apply, 409);
            $bad = ['changes'=>'[{"kind":"addColumn","name":"test","type":"TEXT; DROP TABLE records"}]'];
            $site->request($api, $bad + $preview, 400);
            $site->request($api, ['changes'=>'[{"kind":"dropColumn","name":"obsolete"}]'] + $preview, 400);
            $plan = json_decode($site->request($api, $preview), true);
            self::assertStringContainsString('ADD UNIQUE INDEX `renamed_idx` (`renamed`, `id`)', $plan['sql']);
            self::assertSame($structure, json_decode($site->request($api, $inspect), true));
            $reviewed = $apply + ['preview'=>$plan['token']];
            $readonlyPreview = json_decode($site->request($api, ['connection'=>'env-1'] + $preview), true);
            $site->request($api, ['connection'=>'env-1', 'preview'=>$readonlyPreview['token']] + $apply, 403);
            $csrf = $site->csrf;
            $site->csrf = 'invalid';
            $site->request($api, $reviewed, 403);
            $site->csrf = $csrf;
            $site->request($api, $reviewed);
            $site->request($api, $reviewed, 409);
            $after = json_decode($site->request($api, $inspect), true);
            self::assertSame(['id','renamed','new_col'], array_column($after['columns'], 'name'));
            self::assertContains('renamed_idx', array_column($after['indexes'], 'name'));
            self::assertSame([['1','original',null]], json_decode($site->request($api, ['operation'=>'rows'] + $table), true)['rows']);
        }
    }

    public function testRowActionsWithWriteAndReadOnlyAccounts(): void
    {
        $ports = getenv('FM_DATABASE_WRITE_TEST_PORTS');
        if (!$ports) self::markTestSkipped('Requires disposable row fixtures.');
        foreach (explode(',', $ports) as $port) {
            $profile = ['name'=>'Row fixture', 'schema'=>'row_fixture', 'host'=>'127.0.0.1', 'port'=>(int) $port, 'password'=>'fixture-pass'];
            $site = $this->server(['FM_DATABASES'=>json_encode([
                $profile + ['user'=>'fixture_writer'], $profile + ['user'=>'fixture_reader']
            ], JSON_THROW_ON_ERROR)]);
            $site->login($this->password);
            $api = '?route=databaseApi';
            $users = ['connection'=>'env-0', 'table'=>'users'];
            $write = ['operation'=>'rowWrite'] + $users;
            $form = ['operation'=>'rowForm'] + $users;
            $query = ['operation'=>'rows'] + $users;
            $changes = static fn(string $name, ?string $value) => json_encode([['name'=>$name,
                'mode'=>$value === null ? 'null' : 'value', 'value'=>$value]], JSON_THROW_ON_ERROR);
            $insert = ['action'=>'insert', 'changes'=>$changes('name', 'Original')];
            $csrf = $site->csrf;
            $site->csrf = 'invalid';
            $site->request($api, $write + $insert, 403);
            $site->csrf = $csrf;
            $site->request($api, array_replace($write + $insert, ['connection'=>'env-1']), 403);
            $site->request($api, $write + $insert);
            $rows = json_decode($site->request($api, $query), true);
            [$id] = $rows['rowIds'];
            self::assertMatchesRegularExpression('/^[0-9]+$/D', $id);
            self::assertSame([[$id, 'Original', 'default note', '8']], $rows['rows']);
            $join = ['operation'=>'query','connection'=>'env-1',
                'sql'=>"SELECT users.name, no_key.name FROM users LEFT JOIN no_key ON users.name = no_key.name WHERE users.name = 'Original'"];
            $joined = json_decode($site->request($api, $join), true);
            self::assertSame([['Original',null]],$joined['rows']);
            self::assertFalse($joined['previewOnly']);
            self::assertNotEmpty(json_decode($site->request($api, $join + ['explain'=>'1']), true)['steps']);
            $identity = ['id'=>$id];
            $before = json_decode($site->request($api, $form + $identity + ['action'=>'edit']), true);
            self::assertTrue($before['columns'][0]['auto']);
            self::assertTrue($before['columns'][3]['generated']);
            $revision = ['revision'=>$before['revision']];
            $edit = ['action'=>'edit', 'changes'=>$changes('note', null)] + $identity;
            $site->request($api, $write + $edit + $revision);
            $site->request($api, $write + $edit + $revision, 409);
            $after = json_decode($site->request($api, $form + $identity + ['action'=>'duplicate']), true);
            $revision = ['revision'=>$after['revision']];
            $site->request($api, $write + $identity + $revision + ['action'=>'duplicate', 'changes'=>'[]'], 409);
            $site->request($api, $write + $identity + $revision + ['action'=>'duplicate', 'changes'=>$changes('name', 'Copy')]);
            $rows = json_decode($site->request($api, $query), true);
            self::assertCount(2, $rows['rows']);
            self::assertSame(['Copy', null, '4'], array_slice($rows['rows'][1], 1));
            $batchForm = ['action'=>'edit', 'batch'=>json_encode(array_map(static fn($id) => ['id'=>$id], $rows['rowIds']))];
            $batch = json_decode($site->request($api, $form + $batchForm), true)['rows'];
            $stale = $batch;
            $stale[1]['revision'] = str_repeat('0', 64);
            $bulk = ['action'=>'edit', 'changes'=>$changes('note', 'Applied together')];
            $site->request($api, $write + $bulk + ['batch'=>json_encode($stale)], 409);
            self::assertSame($rows['rows'], json_decode($site->request($api, $query), true)['rows']);
            $site->request($api, $write + $bulk + ['batch'=>json_encode($batch)]);
            self::assertSame(['Applied together', 'Applied together'], array_column(json_decode($site->request($api, $query), true)['rows'], 2));
            $batch = json_decode($site->request($api, $form + $batchForm), true)['rows'];
            $batch[0]['changes'] = json_decode($changes('note', 'First edit'), true);
            $batch[1]['changes'] = json_decode($changes('note', 'Second edit'), true);
            $stale = $batch;
            $stale[1]['revision'] = str_repeat('0', 64);
            $staged = ['action'=>'edit', 'staged'=>'1'];
            $site->request($api, $write + $staged + ['batch'=>json_encode($stale)], 409);
            self::assertSame(['Applied together', 'Applied together'], array_column(json_decode($site->request($api, $query), true)['rows'], 2));
            $site->request($api, $write + $staged + ['batch'=>json_encode($batch)]);
            self::assertSame(['First edit', 'Second edit'], array_column(json_decode($site->request($api, $query), true)['rows'], 2));
            $deleteForm = ['action'=>'delete'] + $batchForm;
            $batch = json_decode($site->request($api, $form + $deleteForm), true)['rows'];
            $site->request($api, $write + ['action'=>'delete', 'batch'=>json_encode($batch)]);
            self::assertSame([], json_decode($site->request($api, $query), true)['rows']);

            $preview = ['operation'=>'queryPreview', 'connection'=>'env-0'];
            $apply = ['operation'=>'queryApply', 'connection'=>'env-0'];
            $insertSql = "INSERT INTO users (name, note) VALUES ('SQL; one', DEFAULT), ('SQL two', NULL);";
            $site->request($api, $apply + ['sql'=>$insertSql], 409);
            $plan = json_decode($site->request($api, $preview + ['sql'=>$insertSql]), true);
            self::assertSame(2, $plan['count']);
            self::assertSame(['DEFAULT', null], array_column($plan['rows'], 2));
            self::assertSame([], json_decode($site->request($api, $query), true)['rows']);
            $insertTicket = ['sql'=>$insertSql, 'preview'=>$plan['preview']];
            $site->request($api, array_replace($apply + $insertTicket, ['sql'=>"INSERT INTO users (name) VALUES ('Other');"]), 409);
            $site->request($api, $apply + $insertTicket);
            $site->request($api, $apply + $insertTicket, 409);

            $updateSql = "UPDATE users SET note = 'Reviewed' WHERE name LIKE 'SQL%';";
            $plan = json_decode($site->request($api, $preview + ['sql'=>$updateSql]), true);
            self::assertSame(['default note', null], array_column($plan['rows'], 2));
            self::assertSame(['Reviewed', 'Reviewed'], array_column($plan['proposedRows'], 2));
            $site->request($api, $write + ['action'=>'insert', 'changes'=>$changes('name', 'SQL new')]);
            $site->request($api, $apply + ['sql'=>$updateSql, 'preview'=>$plan['preview']]);
            self::assertSame(['Reviewed', 'Reviewed', 'default note'], array_column(json_decode($site->request($api, $query), true)['rows'], 2));

            $deleteSql = "DELETE FROM users WHERE note = 'Reviewed';";
            $plan = json_decode($site->request($api, $preview + ['sql'=>$deleteSql]), true);
            self::assertSame(2, $plan['count']);
            $otherUpdate = "UPDATE users SET note = NULL WHERE name = 'SQL two';";
            $otherPlan = json_decode($site->request($api, $preview + ['sql'=>$otherUpdate]), true);
            $site->request($api, $apply + ['sql'=>$otherUpdate, 'preview'=>$otherPlan['preview']]);
            $site->request($api, $apply + ['sql'=>$deleteSql, 'preview'=>$plan['preview']], 409);
            self::assertSame(3, count(json_decode($site->request($api, $query), true)['rows']));
            $plan = json_decode($site->request($api, $preview + ['sql'=>$deleteSql]), true);
            $site->request($api, $apply + ['sql'=>$deleteSql, 'preview'=>$plan['preview']]);
            self::assertSame(['SQL two', 'SQL new'], array_column(json_decode($site->request($api, $query), true)['rows'], 1));
            $site->request($api, $preview + ['sql'=>'DELETE FROM users'], 400);
            $site->request($api, $preview + ['sql'=>"UPDATE users SET note = 'x' WHERE id = 1; DELETE FROM users;"], 400);
            $readonly = array_replace($preview, ['connection'=>'env-1']);
            $plan = json_decode($site->request($api, $readonly + ['sql'=>$insertSql]), true);
            $site->request($api, array_replace($apply, ['connection'=>'env-1']) + ['sql'=>$insertSql, 'preview'=>$plan['preview']], 403);

            $transaction = ['operation'=>'queryApplyBatch', 'connection'=>'env-0'];
            $sql = ["UPDATE users SET note = 'Batch edit' WHERE name = 'SQL two';",
                "INSERT INTO users (name) VALUES ('SQL new');"];
            $tickets = static fn(array $queries) => json_encode(array_map(static function (string $sql) use ($site, $api, $preview) {
                $plan = json_decode($site->request($api, $preview + ['sql'=>$sql]), true);
                return ['sql'=>$sql, 'preview'=>$plan['preview']];
            }, $queries), JSON_THROW_ON_ERROR);
            $failed = ['writes'=>$tickets($sql)];
            $site->request($api, $transaction + $failed, 409);
            $afterRollback = json_decode($site->request($api, $query), true)['rows'];
            self::assertSame([null, 'default note'], array_column($afterRollback, 2));
            $site->request($api, $transaction + $failed, 409);
            $sql[1] = "UPDATE users SET note = 'Second edit in transaction' WHERE name = 'SQL two';";
            $applied = json_decode($site->request($api, $transaction + ['writes'=>$tickets($sql)]), true);
            self::assertSame([1, 1], array_column($applied['results'], 'count'));
            self::assertSame(['Second edit in transaction', 'default note'],
                array_column(json_decode($site->request($api, $query), true)['rows'], 2));

            $pairs = ['connection'=>'env-0', 'table'=>'pairs'];
            $pair = json_decode($site->request($api, ['operation'=>'rows'] + $pairs), true);
            self::assertSame(['["North","9007199254740999"]'], $pair['rowIds']);
            $pairForm = ['operation'=>'rowForm', 'action'=>'duplicate', 'id'=>$pair['rowIds'][0]] + $pairs;
            $loaded = json_decode($site->request($api, $pairForm), true);
            self::assertSame('Test', $loaded['columns'][2]['value']);
            $pairWrite = array_replace($pairForm, ['operation'=>'rowWrite']) + ['revision'=>$loaded['revision']];
            $site->request($api, $pairWrite + ['changes'=>json_encode([
                ['name'=>'a','mode'=>'value','value'=>'South'], ['name'=>'b','mode'=>'value','value'=>'9007199254740999']
            ], JSON_THROW_ON_ERROR)]);
            $pairCopy = ['id'=>'["South","9007199254740999"]', 'action'=>'delete'];
            $pairVersion = json_decode($site->request($api, $pairCopy + $pairForm), true)['revision'];
            $site->request($api, $pairCopy + ['revision'=>$pairVersion] + $pairWrite);
            $site->request($api, array_replace($pairForm, ['table'=>'no_key']), 400);
        }
    }

    public function testDatabaseObjects(): void
    {
        $ports = getenv('FM_DATABASE_OBJECT_TEST_PORTS');
        if (!$ports) self::markTestSkipped('Requires disposable database-object fixtures.');
        foreach (explode(',', $ports) as $port) {
            $site = $this->server(['FM_DATABASES'=>json_encode([[
                'name'=>'Object fixture', 'schema'=>'row_fixture', 'host'=>'127.0.0.1',
                'port'=>(int) $port, 'user'=>'fixture_writer', 'password'=>'fixture-pass',
            ]], JSON_THROW_ON_ERROR)]);
            $site->login($this->password);
            $api = '?route=databaseApi';
            $connection = ['connection'=>'env-0'];
            $catalog = json_decode($site->request($api, ['operation'=>'objects'] + $connection), true);
            self::assertSame([
                ['kind'=>'trigger', 'name'=>'audit_fixture'], ['kind'=>'event', 'name'=>'scheduled_fixture'],
                ['kind'=>'procedure', 'name'=>'cursor_fixture'],
            ], $catalog['objects']);
            $detail = static fn(array $object) => json_decode($site->request($api, ['operation'=>'objectDetail'] + $connection + $object), true);
            $change = static fn(array $object, array $fields) => json_decode($site->request($api, ['operation'=>'objectChange']
                + $connection + array_intersect_key($object, array_flip(['kind', 'name', 'revision'])) + $fields), true);
            [$trigger, $event, $procedure] = array_map($detail, $catalog['objects']);
            self::assertSame('no_key', $trigger['table_name']);
            self::assertSame('DISABLED', $event['status']);
            self::assertSame(['fixture_cursor'], $procedure['cursors']);
            $result = $change($procedure, ['action'=>'run', 'arguments'=>'["Ready"]']);
            self::assertSame([['Ready']], $result['results'][0]['rows']);
            self::assertSame(['updated'=>true], $change($event, ['action'=>'schedule', 'repeat'=>'every', 'interval'=>'2', 'unit'=>'DAY',
                'startsAt'=>gmdate('Y-m-d\TH:i', time() + 10 * 86400)]));
            $event = $detail($event);
            self::assertSame('DAY', $event['interval_field']);
            self::assertSame('2', $event['interval_value']);
            self::assertSame('DISABLED', $event['status']);
            self::assertSame(['updated'=>true], $change($event, ['action'=>'enable']));
            $event = $detail($event);
            self::assertSame('ENABLED', $event['status']);
            self::assertSame(['updated'=>true], $change($event, ['action'=>'disable']));
            $writes = ['trigger'=>'SET NEW.name = UPPER(TRIM(NEW.name))',
                'event'=>"BEGIN INSERT INTO no_key VALUES ('updated event'); END",
                'procedure'=>"SELECT CONCAT(label, ' revised') AS label"];
            foreach ([$trigger, $event, $procedure] as $object) {
                $identity = array_intersect_key($object, array_flip(['kind', 'name']));
                $edit = $change($identity, ['action'=>'editDefinition']);
                $body = $writes[$object['kind']];
                $input = ['definition'=>$body, 'revision'=>$edit['revision']];
                $preview = $change($identity, ['action'=>'previewDefinition'] + $input);
                self::assertSame($edit['current'], $preview['current']);
                self::assertStringContainsString($body, $preview['proposed']);
                $fields = ['operation'=>'objectChange', 'action'=>'applyDefinition'] + $connection + $identity + $input + ['preview'=>$preview['preview']];
                if (($expected = getenv('FM_EXPECT_OBJECT_REPLACE')) !== false || $object['kind'] === 'event') {
                    self::assertSame($object['kind'] === 'event' || $expected === '1', $preview['canApply']);
                }
                if ($preview['canApply']) {
                    $site->request($api, array_replace($fields, ['preview'=>'unreviewed']), 409);
                    $invalid = ['definition'=>'BEGIN SELECT ; END', 'revision'=>$edit['revision']];
                    $invalidReview = $change($identity, ['action'=>'previewDefinition'] + $invalid);
                    $site->request($api, array_replace($fields, $invalid, ['preview'=>$invalidReview['preview']]), 409);
                    self::assertSame($edit['body'], $detail($identity)['definition']);
                    $site->request($api, $fields);
                    $site->request($api, $fields, 409);
                    self::assertSame($body, $detail($identity)['definition']);
                    if ($object['kind'] === 'procedure') {
                        $result = $change($detail($identity), ['action'=>'run', 'arguments'=>'["Ready"]']);
                        self::assertSame([['Ready revised']], $result['results'][0]['rows']);
                    }
                    if ($object['kind'] === 'event') {
                        self::assertSame('DAY', $detail($identity)['interval_field']);
                        self::assertSame('DISABLED', $detail($identity)['status']);
                    }
                } else {
                    self::assertStringContainsString('DROP ' . strtoupper($object['kind']), $preview['script']);
                    $site->request($api, $fields, 403);
                    self::assertSame($edit['body'], $detail($identity)['definition']);
                }
                self::assertSame(['removed'=>true], $change($detail($identity), ['action'=>'drop']));
            }
            self::assertSame([], json_decode($site->request($api, ['operation'=>'objects'] + $connection), true)['objects']);
        }
    }

    public function testSaveTestsTheDatabaseAndStoresOnlyCiphertext(): void
    {
        $ports = getenv('FM_DATABASE_TEST_PORTS');
        if (!$ports || !function_exists('sodium_crypto_secretbox')) self::markTestSkipped('Requires disposable MySQL/MariaDB fixtures and sodium.');
        $site = $this->server();
        $site->login($this->password);
        $api = '?route=databaseApi';
        $state = $this->home . '/state/database-connections';
        $fixture = ['schema'=>'fm_fixture', 'host'=>'127.0.0.1', 'user'=>'fixture_reader', 'password'=>'fixture-pass'];
        $ids = [];
        foreach (explode(',', $ports) as $port) {
            $profile = $fixture + ['port'=>$port, 'name'=>'Fixture ' . $port];
            self::assertSame(['tested'=>true], json_decode($site->request($api,
                ['operation'=>'test'] + array_replace($profile, ['host'=>'localhost'])), true));
            $invalid = array_replace($profile, ['schema'=>'unavailable_schema']);
            self::assertStringContainsString('cannot access', $site->request($api, ['operation'=>'test'] + $invalid, 404));
            self::assertSame(['tested'=>true], json_decode($site->request($api, ['operation'=>'test'] + $profile), true));
            $result = json_decode($site->request($api, ['operation'=>'save'] + $profile), true)['connection'];
            self::assertSame(['id'=>$result['id'], 'name'=>$profile['name'], 'schema'=>$profile['schema']], $result);
            self::assertSame(['tables'=>['records']], json_decode($site->request($api,
                ['operation'=>'tables', 'connection'=>$result['id']]), true));
            $rows = json_decode($site->request($api, ['operation'=>'rows', 'connection'=>$result['id'], 'table'=>'records']), true);
            self::assertSame([['1', 'first']], $rows['rows']);
            $query = ['operation'=>'query', 'connection'=>$result['id']];
            $resultPage = json_decode($site->request($api, $query + [
                'sql'=>"SELECT name, id FROM `records` WHERE id >= 1 AND name = 'first' ORDER BY id DESC LIMIT 2;",
            ]), true);
            self::assertSame(['name', 'id'], array_column($resultPage['columns'], 'name'));
            self::assertSame([['first', '1']], $resultPage['rows']);
            self::assertFalse($resultPage['hasMore']);
            $site->request($api, $query + ['sql'=>'SELECT * FROM other_schema.records'], 400);
            $site->request($api, $query + ['sql'=>'SELECT absent FROM records'], 400);
            $id = $ids[] = $result['id'];
            $saved = ['connection'=>$id];
            $details = json_decode($site->request($api, ['operation'=>'connection'] + $saved), true)['connection'];
            self::assertSame($result + ['host'=>'127.0.0.1', 'port'=>(int) $port, 'user'=>'fixture_reader', 'revision'=>'initial'], $details);
            self::assertSame(['tested'=>true], json_decode($site->request($api, ['operation'=>'testSaved'] + $saved), true));
            $edit = $saved + array_replace($profile, ['name'=>'Renamed ' . $port, 'password'=>'']) + ['revision'=>$details['revision']];
            $site->request($api, ['operation'=>'test'] + $edit);
            $site->request($api, ['operation'=>'update'] + array_replace($edit, ['user'=>'fixture_rotated']), 400);
            $site->request($api, ['operation'=>'update'] + array_replace($edit, ['schema'=>'unavailable_schema']), 404);
            $updated = json_decode($site->request($api, ['operation'=>'update'] + $edit), true)['connection'];
            self::assertSame(['id'=>$id, 'name'=>'Renamed ' . $port, 'schema'=>$profile['schema']], $updated);
            $site->request($api, ['operation'=>'update'] + $edit, 409);
            $revision = json_decode($site->request($api, ['operation'=>'connection'] + $saved), true)['connection']['revision'];
            $rotate = array_replace($edit, ['revision'=>$revision, 'user'=>'fixture_rotated', 'password'=>'fixture-rotated-pass']);
            $site->request($api, ['operation'=>'update'] + $rotate);
            $site->request($api, ['operation'=>'testSaved'] + $saved);
        }
        $catalog = json_decode($site->request($api, ['operation'=>'connections']), true);
        self::assertCount(count(explode(',', $ports)), $catalog['connections']);
        self::assertStringNotContainsString($fixture['password'], file_get_contents($state . '.enc'));
        self::assertStringNotContainsString($fixture['user'], file_get_contents($state . '.enc'));
        self::assertSame(0600, fileperms($state . '.key') & 0777);
        self::assertSame(0600, fileperms($state . '.enc') & 0777);
        self::assertStringNotContainsString('fixture-rotated-pass', file_get_contents($state . '.enc'));
        foreach ($ids as $index => $id) {
            $saved = ['connection'=>$id];
            self::assertSame(['deleted'=>true], json_decode($site->request($api, ['operation'=>'delete'] + $saved), true));
            $site->request($api, ['operation'=>'testSaved'] + $saved, 404);
            self::assertCount(count($ids) - $index - 1, json_decode($site->request($api, ['operation'=>'connections']), true)['connections']);
        }
        file_put_contents($state . '.enc', str_repeat('x', 64));
        self::assertStringContainsString('storage is unavailable', $site->request($api, ['operation'=>'connections'], 503));
    }
}
