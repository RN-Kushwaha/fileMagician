<?php
declare(strict_types=1);

use Tests\SiteTest;

final class DatabaseTest extends SiteTest
{
    public function testNewConnectionAcceptsAnEmptyPassword(): void
    {
        $profile = FileMagician\Database\MySqlBrowser::profile([
            'name'=>'Local database', 'schema'=>'demo', 'user'=>'reader', 'password'=>'',
        ]);
        self::assertSame('', $profile['password']);
    }

    public function testCatalogRequiresSignInAndCsrfAndExposesOnlyPublicFields(): void
    {
        if (!class_exists(PDO::class) || !in_array('mysql', PDO::getAvailableDrivers(), true)) self::markTestSkipped('pdo_mysql unavailable.');
        $site = $this->server(['FILEMAGICIAN_DATABASES'=>json_encode([[
            'name'=>'Site database', 'schema'=>'site_schema', 'user'=>'private_user', 'password'=>'private_password',
        ]], JSON_THROW_ON_ERROR)]);
        $endpoint = '?route=databaseApi';
        $catalog = ['operation'=>'connections'];
        $site->request('?route=database', status:302);
        self::assertStringContainsString('database', $site->headers['location']);
        $site->request($endpoint, $catalog, 302);
        $site->login($this->password);
        self::assertStringContainsString('id="databaseConnectionForm"', $site->request('?route=database'));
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
        foreach (['SHOW TABLES', 'SELECT * FROM records; SELECT * FROM records', 'SELECT COUNT(*) FROM records'] as $sql) {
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
        $site = $this->server(['FILEMAGICIAN_DATABASES'=>json_encode([[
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
            $site = $this->server(['FILEMAGICIAN_DATABASES'=>json_encode([[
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
            $site = $this->server(['FILEMAGICIAN_DATABASES'=>json_encode([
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
            $site = $this->server(['FILEMAGICIAN_DATABASES'=>json_encode([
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
            $site->request($api, $write + $identity + $revision + ['action'=>'delete']);
            self::assertSame([$rows['rowIds'][1]], json_decode($site->request($api, $query), true)['rowIds']);
            $copy = ['id'=>$rows['rowIds'][1], 'action'=>'delete'];
            $copyVersion = json_decode($site->request($api, $form + $copy), true)['revision'];
            $site->request($api, $write + $copy + ['revision'=>$copyVersion]);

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
