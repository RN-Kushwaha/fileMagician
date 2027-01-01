<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;
use Tests\DatabaseFixture;

require_once __DIR__ . '/../Support/DatabaseFixture.php';

final class DatabaseToolsTest extends SiteTest
{
    use DatabaseFixture;

    public function testComparisonBatchMatchesSingleTableAndRejectsInvalidScope(): void
    {
        [$db,$profile] = $this->databaseFixture('sqlite');
        $db->exec('CREATE TABLE events(id INTEGER PRIMARY KEY, ref INT REFERENCES marker(id));
            CREATE INDEX event_ref ON events(ref) WHERE ref>0');
        $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $site->login($this->password);
        $request = static fn(array $args,int $status=200)=>json_decode($site->request('?route=databaseApi',
            $args+['operation'=>'compareMetadata','connection'=>'env-0'],$status),true,flags:JSON_THROW_ON_ERROR);
        $tables = ['events','marker'];
        $batch = $request(['tables'=>json_encode($tables)]);
        self::assertSame(array_map(fn($table)=>$request(compact('table')), $tables), $batch['definitions']);
        self::assertLessThanOrEqual(1048576,$batch['bytes']);
        $body = str_repeat('x',360000);
        $large = ['first','second','third'];
        foreach ($large as $name) {
            $db->exec("CREATE TABLE $name(id INTEGER);
                CREATE TRIGGER log_$name AFTER INSERT ON $name BEGIN SELECT '$body'; END");
        }
        $prefix = $request(['tables'=>json_encode($large)]);
        self::assertSame(['first','second'],array_column($prefix['definitions'],'table'));
        self::assertLessThanOrEqual(1048576,$prefix['bytes']);
        $tail = $request(['tables'=>json_encode(array_slice($large,count($prefix['definitions'])))]);
        self::assertSame(['third'],array_column($tail['definitions'],'table'));
        foreach (['[]','{"0":"events"}','["events","events"]','["events",null]','["\u0000"]','[["marker"]]',
            json_encode(range(1,26)),json_encode(array_map('strval',range(1,26))),str_repeat('x',40961)] as $invalid) {
            $request(['tables'=>$invalid],400);
        }
        $request(['tables'=>'["events"]','table'=>'marker'],400);
        $request(['tables'=>'["events","missing"]'],404);
        $request(['tables'=>'["events"]','connection'=>'env-99'],404);
        $request(['tables'=>'["events","sqlite_schema"]'],404);
    }

    public function testReadOnlyProjectsAndPrivateTransfers(): void
    {
        $db = new PDO('sqlite:' . $this->workspace . '/tools.sqlite');
        $db->exec("CREATE TABLE notes(id INTEGER PRIMARY KEY, title TEXT); INSERT INTO notes VALUES(1,'=2+2')");
        $profile = ['driver'=>'sqlite','name'=>'Tools','path'=>'tools.sqlite'];
        $site = $this->server(['FM_PROJECTS'=>json_encode(['Reports'=>['root'=>$this->workspace,'mode'=>'readonly']]),
            'FM_DATABASES'=>json_encode([$profile])]);
        $site->signIn($this->password);
        $list = $site->request('?route=projects');
        self::assertSame(1,preg_match('/href="\/\?project=([a-z0-9-]+)" target="_blank"/',$list,$links));
        $page = $site->request('?project=' . $links[1]);
        self::assertSame(1,preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$page,$token));
        $site->csrf = $token[1];
        $api = '?route=databaseApi&project=' . $links[1];
        $params = ['connection'=>'env-0'];
        foreach (['createSqlite','createObject','maintainApply','writeBlob','startUpload','uploadStatus','saveAlerts','uploadChunk','reviewData','applyData','designPreview','designApply',
            'accessPreview','accessApply','saveQuery','deleteQuery'] as $operation) {
            $site->request($api,$params + compact('operation'),403);
        }
        foreach (['access','activity','library','catalogColumns','backupInfo','compareMetadata'] as $operation) $site->request($api,$params + compact('operation'));
        $comparison = json_decode($site->request($api,$params + ['operation'=>'compareMetadata','tables'=>'["notes"]']),true);
        self::assertSame('notes',$comparison['definitions'][0]['table']);
        $result = json_decode($site->request($api,$params + ['operation'=>'exportData','format'=>'csv','tables'=>'["notes"]']),true);
        $download = $params + ['operation'=>'downloadData','transfer'=>$result['transfer']];
        self::assertStringContainsString("'=2+2",$site->request($api,$download));
        $site->request($api,$download,410);
        $site->request($api,$params+['operation'=>'exportData','sql'=>'DELETE FROM notes','format'=>'csv'],400);
        $export = json_decode($site->request($api,$params+['operation'=>'exportData','sql'=>'SELECT title FROM notes','format'=>'csv']),true);
        self::assertStringContainsString("'=2+2",$site->request($api,['transfer'=>$export['transfer']]+$download));
        self::assertSame(1,$db->query('SELECT count(*) FROM notes')->fetchColumn());
    }

    public function testQueryExportUsesTheSelectedCsvSeparator(): void
    {
        [$db,$profile] = $this->databaseFixture('sqlite');
        $db->exec('INSERT INTO marker VALUES (42)');
        $client = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $client->login($this->password);
        $api = fn($operation,$args,$status=200)=>$client->request('?route=databaseApi',
            compact('operation')+$args+['connection'=>'env-0'],$status);
        $args = ['sql'=>'SELECT id, id AS copy FROM marker','format'=>'csv'];
        $api('exportData',$args+['separator'=>'|'],400);
        $ticket = json_decode($api('exportData',$args+['separator'=>';']),true);
        self::assertSame("\"id\";\"copy\"\r\n\"42\";\"42\"\r\n",$api('downloadData',$ticket));
    }

    public function testDenseJsonIsRejectedBeforeImportOrApplyingWrites(): void
    {
        [$db,$profile] = $this->databaseFixture('sqlite');
        $client = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $client->login($this->password);
        $api = fn($operation,$args,$status=200)=>json_decode($client->request('?route=databaseApi',
            compact('operation')+$args+['connection'=>'env-0'],$status),true);
        $line = '[' . str_repeat('[],', 50000) . "[]]\n";
        $api('queryApplyBatch',['writes'=>$line],413);
        $upload = $api('startUpload',['size'=>strlen($line)]);
        $api('uploadChunk',$upload+['offset'=>0,'chunk'=>base64_encode($line)]);
        foreach (['jsonl','fmbackup'] as $format) {
            $api('reviewData',$upload+['table'=>'marker','format'=>$format],413);
        }
        self::assertSame(0,$db->query('SELECT count(*) FROM marker')->fetchColumn());
    }

    public function testResumableDataFilesRemainPrivateAndBackupLimitsHold(): void
    {
        [, $profile] = $this->databaseFixture('sqlite');
        $client = $this->server(['FM_DATABASES'=>json_encode([$profile,$profile])]);
        $client->login($this->password);
        $post = fn($operation,$args=[],$status=200)=>$client->request('?route=databaseApi',
            compact('operation')+$args+['connection'=>'env-0'],$status);
        $api = fn(...$args)=>json_decode($post(...$args),true);
        $api('startUpload',['size'=>536870913,'format'=>'fmbackup'],413);
        $api('startUpload',['size'=>'4294967297','format'=>'jsonl'],413);
        $large = $api('startUpload',['size'=>'4294967296','format'=>'csv']);
        self::assertSame(4294967296,$api('uploadStatus',$large)['length']);
        $api('cancelTransfer',$large);
        $upload = $api('startUpload',['size'=>7,'format'=>'csv']);
        $first = ['offset'=>0,'chunk'=>base64_encode("id\n1")];
        $api('uploadChunk',$upload+$first);
        $api('uploadChunk',$upload+$first,409);
        $api('uploadStatus',$upload+['connection'=>'env-1'],410);
        $api('uploadStatus',$upload+['start'=>5],409);
        $status = $api('uploadStatus',$upload);
        self::assertSame([hash('sha256',"id\n1")],$status['hashes']);
        $api('uploadChunk',$upload+['offset'=>$status['offset'],'chunk'=>base64_encode("\n2\n")]);
        $args = $upload+['table'=>'marker','format'=>'csv'];
        $review = $api('reviewData',$args);
        self::assertSame(2,$api('applyData',$args+['preview'=>$review['token']])['count']);
        $api('uploadStatus',$upload,410);
        $file = $api('exportData',['format'=>'csv','tables'=>'["marker"]']);
        $ticket = ['transfer'=>$file['transfer']];
        $post('downloadData',$ticket+['part'=>'2'],400);
        $bytes = $post('downloadData',$ticket+['part'=>'1']);
        self::assertSame($bytes,$post('downloadData',$ticket+['part'=>'1']));
        self::assertSame($bytes,$post('downloadData',$ticket));
        $post('downloadData',$ticket,410);
    }

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    public function testCompareTracksSpecialIndexesTriggersAndDirectGrants(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $table = 'events_'.$suffix;
        $index = 'active_'.$suffix;
        $trigger = 'track_'.$suffix;
        try {
            $db->exec("CREATE TABLE $table(id INTEGER PRIMARY KEY, title TEXT)");
            $client = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $client->login($this->password);
            $inspect = function () use ($client,$table) {
                $result = json_decode($client->request('?route=databaseApi',
                    ['operation'=>'compareMetadata','table'=>$table,'connection'=>'env-0']),true);
                $facts = [];
                foreach ($result['metadata']['entries'] as $entry) $facts[$entry['kind']][$entry['name']][] = $entry['detail'];
                return $facts;
            };
            $before = $inspect();
            self::assertArrayNotHasKey('Trigger',$before);
            $db->exec("CREATE INDEX $index ON $table(lower(title)) WHERE id>1");
            if ($engine==='pgsql') {
                $db->exec("CREATE FUNCTION save_$suffix() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RETURN NEW; END';
                    CREATE TRIGGER $trigger BEFORE INSERT ON $table FOR EACH ROW EXECUTE FUNCTION save_$suffix();
                    GRANT SELECT ON $table TO PUBLIC; GRANT UPDATE(title) ON $table TO PUBLIC");
            } else {
                $db->exec("CREATE TRIGGER $trigger AFTER INSERT ON $table BEGIN SELECT new.title; END");
            }
            $first = $inspect();
            self::assertArrayHasKey($trigger,$first['Trigger']);
            self::assertStringContainsString('WHERE',$first['Index definition'][$index][0]);
            if ($engine==='pgsql') {
                self::assertStringContainsString('SELECT',$first['Table grant']['PUBLIC'][0]);
                self::assertArrayHasKey('title',$first['Column grants']);
                $db->exec("ALTER TABLE $table DISABLE TRIGGER $trigger; REVOKE SELECT ON $table FROM PUBLIC");
            } else {
                $db->exec("DROP TRIGGER $trigger; CREATE TRIGGER $trigger AFTER UPDATE ON $table BEGIN SELECT new.title; END");
            }
            $db->exec("DROP INDEX $index; CREATE INDEX $index ON $table(lower(title)) WHERE id>2");
            $after = $inspect();
            self::assertNotSame($first['Index definition'][$index],$after['Index definition'][$index]);
            self::assertNotSame($first['Trigger'][$trigger],$after['Trigger'][$trigger]);
            self::assertFalse(isset($after['Table grant']['PUBLIC']));
        } finally { $cleanup($table,'unused_'.$suffix); }
    }

    public function testLargeDataExport(): void
    {
        if (!getenv('FM_TEST_LARGE_TRANSFER')) self::markTestSkipped('Opt in with 700 MiB of free temporary disk space.');
        [$db,$profile] = $this->databaseFixture('sqlite');
        $db->exec('CREATE TABLE bulk(id INTEGER PRIMARY KEY, payload TEXT GENERATED ALWAYS AS (hex(zeroblob(135))) VIRTUAL);
            WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM n WHERE i<2000001) INSERT INTO bulk(id) SELECT i FROM n');
        $client = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $client->login($this->password);
        $args = ['connection'=>'env-0','operation'=>'exportData','sql'=>'SELECT id, payload FROM bulk','seconds'=>300,'format'=>'jsonl'];
        $handle = $client->prepare('?route=databaseApi',$args);
        curl_setopt($handle,CURLOPT_TIMEOUT,330);
        $result = json_decode(curl_exec($handle),true);
        self::assertSame(2000001,$result['count'] ?? null,json_encode($result));
        self::assertGreaterThan(536870912,$result['bytes']);
        $last = $client->request('?route=databaseApi',['connection'=>'env-0','operation'=>'downloadData',
            'transfer'=>$result['transfer'],'part'=>ceil($result['bytes']/67108864)]);
        self::assertStringContainsString('"id":2000001,',$last);
        self::assertSame($result['bytes']%67108864,strlen($last));
    }

    public function testInvalidUploadsAndSchemaDrift(): void
    {
        $db = new PDO('sqlite:' . $this->workspace . '/tools.sqlite');
        $db->exec('CREATE TABLE notes(id INTEGER PRIMARY KEY, title TEXT)');
        $profile = ['driver'=>'sqlite','name'=>'Tools','path'=>'tools.sqlite'];
        $client = $this->server(['FM_DATABASES'=>json_encode([$profile,['name'=>'Other'] + $profile])]);
        $client->login($this->password);
        $api = '?route=databaseApi';
        $params = ['connection'=>'env-0'];
        foreach (["title\n\"hello\"trailing\n", "title\n\"unfinished", "title\n1,2", "title\nx\n"] as $i=>$text) {
            $upload = json_decode($client->request($api,$params + ['operation'=>'startUpload','size'=>strlen($text)]),true);
            $chunk = $upload + ['operation'=>'uploadChunk','chunk'=>base64_encode($text)];
            $client->request($api,$params + $chunk + ['offset'=>1],409);
            $client->request($api,['connection'=>'env-1'] + $chunk + ['offset'=>0],410);
            $client->request($api,$params + $chunk + ['offset'=>0]);
            $args = $upload + $params + ['format'=>'csv','table'=>'notes'];
            $review = $client->request($api,$args + ['operation'=>'reviewData'],$i<3 ? 400 : 200);
            if ($i===3) {
                $db->exec('ALTER TABLE notes ADD COLUMN memo TEXT');
                $client->request($api,$args + ['operation'=>'applyData','preview'=>json_decode($review,true)['token']],409);
            }
            $client->request($api,$upload + $params + ['operation'=>'cancelTransfer']);
        }
        self::assertSame(0,$db->query('SELECT count(*) FROM notes')->fetchColumn());
    }

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testDesignTransferAndRollback(string $driver): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($driver);
        $parent = "teams_$suffix";
        $child = "members_$suffix";
        try {
            $client = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $client->login($this->password);
            $post = fn($operation,$args=[],$status=200) => $client->request('?route=databaseApi',
                compact('operation') + ['connection'=>'env-0'] + $args,$status);
            $api = fn(...$args) => json_decode($post(...$args),true,32,JSON_THROW_ON_ERROR);
            $upload = function ($text) use ($api) {
                $id = $api('startUpload',['size'=>strlen($text)]);
                $offset = 0;
                foreach (str_split($text,524288) as $part) {
                    $result = $api('uploadChunk',$id + compact('offset') + ['chunk'=>base64_encode($part)]);
                    self::assertSame($offset+=strlen($part),$result['offset']);
                }
                return $id;
            };
            $design = function ($table,$columns,$constraints=[],$create=true,$remove=[]) use ($api) {
                $args = ['definition'=>json_encode(compact('table','columns','constraints','create','remove'))];
                $preview = $api('designPreview',$args);
                self::assertStringContainsString($table,$preview['sql']);
                $api('designApply',$args + ['preview'=>'stale'],409);
                self::assertSame($table,$api('designApply',$args + ['preview'=>$preview['token']])['table']);
            };
            self::assertContains('INT',$api('designOptions')['types']);
            $range = ['name'=>'valid_range','kind'=>'check','columns'=>['lower_limit'],'operator'=>'BETWEEN','value'=>'0','upper'=>'10'];
            $compare = ['name'=>'ordered','kind'=>'check','columns'=>['lower_limit'],'operator'=>'<=','operand'=>'column','other'=>'upper_limit'];
            $bounds = ['table'=>'limits_'.$suffix,'create'=>true,'columns'=>[
                ['name'=>'lower_limit','type'=>'INT'],['name'=>'upper_limit','type'=>'INT']]];
            $rules = fn(...$constraints)=>['definition'=>json_encode($bounds+compact('constraints'))];
            $preview = $api('designPreview',$rules($range,$compare));
            self::assertStringContainsString("BETWEEN '0' AND '10'",$preview['sql']);
            self::assertStringContainsString('<=',$preview['sql']);
            $api('designPreview',$rules(['other'=>'bad']+$compare),400);
            $api('designPreview',$rules(['timing'=>'DEFERRED']+$range),400);
            $id = ['name'=>'id','type'=>'INT','primary'=>true,'auto'=>true];
            $design($parent,[$id,['name'=>'title','type'=>'VARCHAR(255)','length'=>210],
                ['name'=>'amount','type'=>'DECIMAL(10,2)','precision'=>12,'scale'=>3,'nullable'=>true]],[
                ['kind'=>'unique','name'=>'uq_' . $suffix,'columns'=>['title']]]);
            $design($child,[$id,['name'=>'team','type'=>'INT'],['name'=>'photo','type'=>$driver==='pgsql'?'BYTEA':'BLOB','nullable'=>true]],[
                ['kind'=>'foreign','name'=>'fk_' . $suffix,'columns'=>['team'],'table'=>$parent,'references'=>['id'],'delete'=>'CASCADE']]);
            $sqlite = $driver==='sqlite';
            $fk = ['name'=>'later_'.$suffix,'kind'=>'foreign','columns'=>['lower_limit'],'table'=>$parent,
                'references'=>['id'],'timing'=>'DEFERRED'];
            if ($sqlite || $driver==='pgsql') {
                self::assertStringContainsString('DEFERRABLE INITIALLY DEFERRED',$api('designPreview',$rules($fk))['sql']);
            } else $api('designPreview',$rules($fk),400);
            $design($child,$sqlite ? [['name'=>'score','type'=>'INT','nullable'=>true]] : [],[
                ['kind'=>'check','name'=>'valid_' . $suffix,'columns'=>[$sqlite?'score':'team'],'operator'=>'>=','value'=>'0']],false);
            $metadata = $api('compareMetadata',['table'=>$child]);
            $kinds = array_column($metadata['metadata']['entries'],'kind');
            self::assertContains($driver==='pgsql'?'Constraint':'Reference actions',$kinds);
            if (in_array($driver,['mysql','mariadb'],true)) self::assertContains('Check',$kinds);
            $rename = $api('planObject',['task'=>'rename','table'=>$parent,'target'=>'new_'.$suffix]);
            self::assertStringContainsString($child,implode(' ',$rename['dependencies']['before']));
            $csv = "id,title\n1,\"a,\nb\"\n";
            for ($i=2;$i<=3000;$i++) $csv .= "$i," . str_repeat('a',180) . "$i\n";
            $args = ['table'=>$parent,'format'=>'csv'];
            $bad = $upload($csv . "1,duplicate\n") + $args;
            $review = $api('reviewData',$bad);
            $api('applyData',$bad + ['preview'=>$review['token']],409);
            self::assertSame(0,(int)$db->query("SELECT COUNT(*) FROM $parent")->fetchColumn());
            $api('cancelTransfer',$bad);
            $good = $upload($csv) + $args;
            $review = $api('reviewData',$good);
            self::assertSame(3000,$review['count']);
            self::assertSame("a,\nb",$review['samples'][0][1]);
            $api('applyData',['separator'=>';','preview'=>$review['token']] + $good,409);
            self::assertSame(3000,$api('applyData',$good + ['preview'=>$review['token']])['count']);
            $api('applyData',$good + ['preview'=>$review['token']],410);
            $blob = $driver==='pgsql' ? "decode('ff00','hex')" : "X'FF00'";
            $db->exec("INSERT INTO $child(team,photo) VALUES(1,$blob)");
            $json = $api('exportData',['format'=>'jsonl','tables'=>json_encode([$child])]);
            self::assertStringContainsString('/wA=', $post('downloadData',['transfer'=>$json['transfer']]));
            $export = $api('exportData',['format'=>'fmbackup','tables'=>json_encode([$child,$parent])]);
            self::assertSame([$parent,$child],array_column($export['summary'],'table'));
            $bytes = $post('downloadData',['transfer'=>$export['transfer']]);
            self::assertSame($export['bytes'],strlen($bytes));
            $restore = $upload($bytes) + ['format'=>'fmbackup'];
            $api('reviewData',$restore,409);
            self::assertSame(3000,(int)$db->query("SELECT COUNT(*) FROM $parent")->fetchColumn());
            $db->exec("DELETE FROM $child");
            $db->exec("DELETE FROM $parent");
            $damaged = $upload(str_replace('aaaa','bbbb',$bytes)) + ['format'=>'fmbackup'];
            $api('reviewData',$damaged,400);
            $review = $api('reviewData',$restore);
            self::assertSame(3001,$api('applyData',$restore + ['preview'=>$review['token']])['count']);
            $lines = $upload("{\"title\":\"next\"}\n") + ['table'=>$parent,'format'=>'jsonl'];
            $token = $api('reviewData',$lines)['token'];
            self::assertSame(1,$api('applyData',$lines + ['preview'=>$token])['count']);
            self::assertGreaterThan(3000,(int)$db->query("SELECT max(id) FROM $parent")->fetchColumn());
            $hex = $driver==='pgsql' ? "encode(photo,'hex')" : 'hex(photo)';
            self::assertSame('ff00',strtolower($db->query("SELECT $hex FROM $child")->fetchColumn()));
            if (!$sqlite) {
                $metadata = $api('designOptions',['table'=>$child]);
                self::assertCount(2,$metadata['constraints']);
                $design($child,[],[],false,$metadata['constraints']);
                self::assertSame([],$api('designOptions',['table'=>$child])['constraints']);
            }
        } finally {
            $cleanup($child,$parent);
        }
    }
}
