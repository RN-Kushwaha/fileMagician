<?php
declare(strict_types=1);

use FileMagician\Modules\Database\Repositories\DatabaseVault;
use FileMagician\Modules\Database\Repositories\QueryLibrary;
use FileMagician\Modules\Database\Repositories\ReportHistory;
use FileMagician\Modules\Database\Services\QueryControl;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;
use Tests\DatabaseFixture;

require_once __DIR__ . '/../Support/DatabaseFixture.php';

final class DatabasePhaseTest extends SiteTest
{
    use DatabaseFixture;

    #[RunInSeparateProcess]
    public function testHistoryRetentionAndSlowReadAnalysis(): void
    {
        putenv('FM_ROOT='.$this->workspace);
        putenv('FM_STATE='.$this->env['FM_STATE']);
        $profile = ['driver'=>'sqlite','path'=>'private.sqlite','historyDays'=>365];
        $file = 'database-history-'.QueryLibrary::scope('env-0',$profile);
        $row = ['kind'=>'query','status'=>200,'fingerprint'=>'abcdef1234567890','metrics'=>[]];
        $now = time();
        $old = ['at'=>$now-86400*100,'ms'=>10]+$row;
        DatabaseVault::change($file,static fn()=>[
            ['at'=>$now,'ms'=>3000]+$row,['at'=>$now,'ms'=>1500]+$row,
            ...array_fill(0,599,$old),['at'=>$now-86400*366,'ms'=>5000]+$row,
        ]);
        $rules = ['slowMs'=>1000,'slowCount'=>2,'errorCount'=>0,'minutes'=>15];
        $result = ReportHistory::history('env-0',$profile,'saveAlerts',$rules);
        self::assertSame(['2 slow reads'],$result['alerts']);
        self::assertSame(601,$result['total']);
        self::assertCount(100,$result['items']);
        self::assertSame(10,$result['queries'][0]['p95_ms']);
        self::assertSame(3000,$result['queries'][0]['max_ms']);
        self::assertSame([$old],ReportHistory::history('env-0',$profile,'reportHistory',['offset'=>600])['items']);
        self::assertSame(2,ReportHistory::history('env-0',['historyDays'=>7]+$profile,'reportHistory')['total']);
        self::assertSame([],ReportHistory::history('env-1',$profile,'reportHistory')['items']);
        self::assertSame($rules,ReportHistory::history('env-0',$profile,'clearHistory')['rules']);
    }

    public function testSelectBudgetUsesTheProfileAsDefaultAndCeiling(): void
    {
        self::assertSame(30, QueryControl::budget(null, ''));
        self::assertSame(1800, QueryControl::budget(null, '1800'));
        self::assertSame(120, QueryControl::budget(120, ''));
        self::assertSame(5, QueryControl::budget(120, '5'));
        self::assertSame(10, QueryControl::budget(10, '1800'));
        foreach (['0','1801','1.5', ['30']] as $invalid) {
            try {
                QueryControl::budget(null, $invalid);
                self::fail('Invalid query timeout accepted.');
            } catch (RuntimeException $error) {
                self::assertSame(400, $error->getCode());
            }
        }
    }

    public function testSqliteBusyWaitRespectsShortProfileLimit(): void
    {
        [$db, $profile] = $this->databaseFixture('sqlite');
        $profile['querySeconds'] = 1;
        $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $site->login($this->password);
        $params = ['connection'=>'env-0','operation'=>'query','sql'=>'SELECT id FROM marker','seconds'=>'1800'];
        $db->exec('BEGIN EXCLUSIVE');
        try {
            $start = hrtime(true);
            $site->request('?route=databaseApi', $params, 409);
            self::assertLessThan(3, (hrtime(true) - $start) / 1e9);
        } finally {
            $db->exec('ROLLBACK');
        }
        self::assertSame([], json_decode($site->request('?route=databaseApi', $params), true)['rows']);
    }

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testReports(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $name = "report_$suffix";
        $other = "catalog_$suffix";
        try {
            $db->exec("CREATE TABLE $name(id INT PRIMARY KEY, region VARCHAR(20), amount DECIMAL(12,2))");
            $db->exec("CREATE TABLE $other(id INT PRIMARY KEY)");
            $db->exec("INSERT INTO $other VALUES (1),(2)");
            for ($i=0;$i<10000;$i+=500) {
                $values = [];
                for ($j=$i+1;$j<=$i+500;$j++) $values[] = "($j,'".($j%2?'east':'west')."',".($j%5?'10.25':'NULL').')';
                $db->exec("INSERT INTO $name VALUES ".implode(',',$values));
            }
            $profile['querySeconds'] = 10;
            $profile['maintenance'] = true;
            $profile['allowAnalyze'] = true;
            $profile['replicationStatus'] = true;
            $view = "listing_$suffix";
            $db->exec("CREATE VIEW $view AS SELECT id, region FROM $name WHERE id<=5");
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $site->login($this->password);
            $api = static fn($operation,$args=[],$status=200)=>json_decode($site->request('?route=databaseApi',
                ['connection'=>'env-0']+compact('operation')+$args,$status),true);
            $query = static fn($sql,$args=[],$status=200)=>$api('query',compact('sql')+$args,$status);
            $analyze = ['explain'=>'1','actual'=>'1'];
            $plan = $query("SELECT id FROM $name WHERE id>1",$analyze);
            self::assertTrue($plan['actual']);
            self::assertNotEmpty($plan['steps']);
            $query("DELETE FROM $name",$analyze,400);
            $copy = "copy_$suffix";
            $plan = ['table'=>$name,'task'=>'view','selection'=>'["region"]','target'=>$copy];
            $create = $api('planObject',$plan);
            $api('createObject',$plan+['preview'=>'stale'],409);
            self::assertTrue($api('createObject',$plan+['preview'=>$create['token']])['applied']);
            self::assertCount(1,$api('viewRows',['table'=>$copy])['columns']);
            $definition = ['table'=>$name,'task'=>'column','target'=>'region','type'=>'VARCHAR(64)','defaultMode'=>'none','nullable'=>'1'];
            $alter = $api('planObject',$definition);
            self::assertStringContainsString($view,implode(' ',$alter['dependencies']['before']));
            self::assertNotEmpty($api('compareMetadata')['metadata']['entries']);
            $metadata = $api('compareMetadata',['table'=>$name]);
            self::assertContains('Storage',array_column($metadata['metadata']['entries'],'kind'));
            self::assertFalse($alter['canApply']);
            $api('createObject',$definition+['preview'=>$alter['token']],403);
            $api('planObject',['type'=>'INT; DROP TABLE x']+$definition,400);
            $fields = $api('catalogColumns',['search'=>$name.'.region']);
            self::assertSame(['region'],array_column($fields['fields'],'field_name'));
            self::assertSame([],$api('catalogColumns',['search'=>'%_'])['fields']);
            $api('catalogColumns',['page'=>-1],400);
            self::assertContains($view,array_column($api('inventory')['views'],'name'));
            self::assertCount(5,$api('viewRows',['table'=>$view])['rows']);
            $api('viewRows',['table'=>$other],404);
            $health = $api('health',['check'=>'1']);
            self::assertNotEmpty($health['health']);
            self::assertSame($engine!=='sqlite',$health['replicationEnabled']);
            self::assertIsArray($health['storage']);
            $task = ['table'=>$name,'task'=>'analyze'];
            $review = $api('maintainPreview',$task);
            $api('maintainApply',$task+['preview'=>'wrong'],409);
            self::assertTrue($api('maintainApply',$task+['preview'=>$review['token']])['applied']);
            $filtered = $api('exportData',['format'=>'csv','tables'=>json_encode([$name]),'filters'=>'[{"column":"region","operator":"contains","value":"west"}]']);
            self::assertSame(5000,$filtered['count']);
            $query("SELECT id FROM $name",['seconds'=>-1],400);
            $runId = bin2hex(random_bytes(16));
            self::assertSame([['10000']],$query("SELECT COUNT(*) FROM $name",compact('runId'))['rows']);
            self::assertFalse($api('cancelQuery',compact('runId'))['requested']);
            $api('cancelQuery',['runId'=>'123'],400);
            $sql = "SELECT region, COUNT(*) AS n, SUM(amount) AS revenue, AVG(amount) AS mean, MIN(id), MAX(id)
                FROM $name WHERE (id BETWEEN 1 AND 9999 OR id = 10000) AND region IN ('east','west')
                GROUP BY region HAVING COUNT(*) > 100 ORDER BY revenue DESC, region";
            $result = $query($sql);
            self::assertTrue($result['aggregate']);
            self::assertEquals($db->query($sql)->fetchAll(PDO::FETCH_NUM),$result['rows']);
            self::assertSame([['east']],$query("SELECT DISTINCT region FROM $name WHERE region=:region",['parameters'=>'{"region":"east"}'])['rows']);
            self::assertSame([],$query("SELECT id FROM $name WHERE region=:region",['parameters'=>json_encode(['region'=>"x' OR 1=1"])])['rows']);
            $report = "SELECT region,amount FROM $name WHERE id >= :minimum ORDER BY id LIMIT 2";
            $params = ['parameters'=>'{"minimum":"3"}'];
            $chart = ['calculation'=>'sum','group'=>'region','measure'=>'amount']+$params;
            $totals = $query($report,$chart);
            self::assertEquals($db->query("SELECT region,SUM(amount),COUNT(*) FROM $name WHERE id>=3 GROUP BY region ORDER BY region")->fetchAll(PDO::FETCH_NUM),$totals['rows']);
            $query($report,['calculation'=>'invalid']+$chart,400);
            $query($report,['measure'=>'region']+$chart,400);
            $api('exportData',['sql'=>"DELETE FROM $name",'format'=>'csv'],400);
            $resultFile = $api('exportData',['sql'=>$report,'format'=>'jsonl']+$params);
            self::assertSame(9998,$resultFile['count']);
            $lines = explode("\n",trim($site->request('?route=databaseApi',['operation'=>'downloadData','connection'=>'env-0','transfer'=>$resultFile['transfer']])));
            self::assertCount(9998,$lines);
            self::assertSame(['region','amount'],array_keys(json_decode($lines[0],true)));
            self::assertSame('101',$query("SELECT id FROM $name ORDER BY id LIMIT 100",['queryPage'=>1])['rows'][0][0]);
            self::assertSame([['1','1'],['2','2']],$query("WITH sample AS (SELECT id FROM $name WHERE id IN (SELECT id FROM $other))
                SELECT id, ROW_NUMBER() OVER (ORDER BY id) AS pos FROM sample ORDER BY id")['rows']);
            self::assertSame([['1',null],['2','1']],$query("SELECT id,LAG(id) OVER (ORDER BY id) AS before_id FROM $other ORDER BY id")['rows']);
            $windows = "SELECT id,NTILE(2) OVER (ORDER BY id) AS bucket,
                NTH_VALUE(id,2) OVER (ORDER BY id ROWS BETWEEN UNBOUNDED PRECEDING AND UNBOUNDED FOLLOWING) AS second_id,
                SUM(id) OVER (ORDER BY id ROWS BETWEEN 1 PRECEDING AND CURRENT ROW) AS running,
                LAG(id,1) OVER (ORDER BY id) AS previous_id FROM $other ORDER BY id";
            self::assertSame([['1','1','2','1',null],['2','2','2','3','1']],$query($windows)['rows']);
            self::assertEquals([[0,0.5],[1,1]],$query("SELECT PERCENT_RANK() OVER (ORDER BY id) AS pct,
                CUME_DIST() OVER (ORDER BY id) AS dist FROM $other ORDER BY id")['rows']);
            $chain = "WITH RECURSIVE base AS (SELECT id FROM $other), walk(node) AS (
                SELECT id FROM base WHERE id=1 UNION SELECT b.id FROM base b JOIN walk a ON a.node=b.id
                JOIN $other c ON c.id=b.id WHERE b.id=c.id AND c.id<=:last) SELECT node FROM walk";
            self::assertSame([['1']],$query($chain,['parameters'=>'{"last":"1"}'])['rows']);
            $query(str_replace('JOIN '.$other,'JOIN private.'.$other,$chain),[],400);
            $query(str_replace('NTILE(2)','NTILE(0)',$windows),[],400);
            $query(str_replace('1 PRECEDING','10001 PRECEDING',$windows),[],400);
            $query(str_replace('c.id<=:last','c.id IN (SELECT id FROM walk)',$chain),[],400);
            $query("SELECT id FROM $other a WHERE a.id=b.id",[],400);
            $walk = "WITH RECURSIVE walk AS (SELECT id FROM $other WHERE id=1 UNION SELECT b.id FROM $other b JOIN walk a ON a.id=b.id) SELECT id FROM walk";
            self::assertSame([['1']],$query($walk)['rows']);
            $query(str_replace(' UNION ',' UNION ALL ',$walk),[],400);
            $depth = "WITH RECURSIVE walk(node,depth) AS (SELECT id,0 FROM $other WHERE id=1 UNION ALL
                SELECT b.id,a.depth + 1 FROM $other b JOIN walk a ON a.node=b.id WHERE a.depth < 2)
                SELECT node,depth FROM walk ORDER BY depth";
            self::assertSame([['1','0'],['1','1'],['1','2']],$query($depth)['rows']);
            foreach (['a.depth < 65','a.depth < 2 OR b.id=1','a.node < 2','a.depth < :n'] as $guard) {
                $query(str_replace('a.depth < 2',$guard,$depth),[],400);
            }
            $query(str_replace('a.depth + 1','a.node',$depth),[],400);
            $query(str_replace('JOIN walk','JOIN system.walk',$walk),[],400);
            $query("SELECT LAG(id) FROM $other",[],400);
            self::assertSame([['1'],['2']],$query("SELECT id FROM $name WHERE id=1 UNION SELECT id FROM $other ORDER BY id")['rows']);
            self::assertSame([['2']],$query("SELECT COUNT(*) FROM $name a JOIN $other b ON a.id=b.id JOIN $other c ON b.id=c.id")['rows']);
            foreach (["SELECT bad(id) FROM $name","SELECT * FROM $name WHERE id IN (SELECT id FROM private.items)",
                "WITH a AS (DELETE FROM $name) SELECT * FROM a","SELECT id FROM $name UNION SELECT * FROM sys.passwords",
                "SELECT COUNT(*) FROM $name WHERE id=:missing","SELECT id,COUNT(*) FROM $name"] as $bad) $query($bad,[],400);
        } finally {
            if (isset($copy)) $db->exec("DROP VIEW IF EXISTS $copy");
            if (isset($view)) $db->exec("DROP VIEW IF EXISTS $view");
            $cleanup($other,$name);
        }
    }

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testIsolatedRecovery(string $engine): void
    {
        if ($engine!=='sqlite' && getenv('FM_TEST_DATABASE_ADMIN')!=='1') self::markTestSkipped('Requires disposable databases.');
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $parent = "dept_$suffix";
        $child = "staff_$suffix";
        $target = "empty_$suffix";
        $dest = $profile;
        $dest['name'] = 'Recovery';
        $auto = match ($engine) {
            'sqlite'=>'INTEGER PRIMARY KEY AUTOINCREMENT',
            'pgsql'=>'INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY',
            default=>'INT AUTO_INCREMENT PRIMARY KEY',
        };
        if ($engine==='sqlite') {
            $dest['path'] = "$target.db";
            $out = new PDO('sqlite:'.$this->workspace.'/'.$dest['path']);
            $out->exec('PRAGMA user_version=1');
            $prefix = '';
        } else {
            $db->exec("CREATE SCHEMA $target");
            $dest[$engine==='pgsql'?'namespace':'schema'] = $target;
            $out = $db;
            $prefix = "$target.";
        }
        try {
            $comparison = match ($engine) {
                'sqlite'=>'COLLATE NOCASE',
                'pgsql'=>'COLLATE "C"',
                default=>'CHARACTER SET utf8mb4 COLLATE utf8mb4_bin',
            };
            $db->exec("CREATE TABLE $parent(id $auto, label VARCHAR(80) $comparison NOT NULL)");
            $db->exec("CREATE INDEX by_label_$suffix ON $parent(label)");
            $db->exec("CREATE UNIQUE INDEX unique_label_$suffix ON $parent(label,id)");
            $db->exec("INSERT INTO $parent(label) VALUES ('Hello'),('second'),('third')");
            $db->exec("DELETE FROM $parent WHERE id=3");
            $db->exec("CREATE TABLE $child(id INT PRIMARY KEY, dept INT, FOREIGN KEY (dept) REFERENCES $parent(id))");
            $db->exec("INSERT INTO $child VALUES(1,2)");
            $dump = getenv('FM_TEST_DUMP_'.strtoupper($engine));
            if ($dump) $profile['dumpPath'] = $dump;
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile,$dest])]);
            $site->login($this->password);
            $post = fn($operation,$args=[],$status=200)=>$site->request('?route=databaseApi',
                compact('operation')+$args+['connection'=>'env-1'],$status);
            $api = fn(...$args)=>json_decode($post(...$args),true);
            $info = $api('backupInfo',['connection'=>'env-0']);
            self::assertNotEmpty($info['coverage']);
            if ($dump || ($engine==='sqlite' && class_exists(SQLite3::class))) {
                $snapshot = $api('exportData',['connection'=>'env-0','format'=>'native']);
                $bytes = $post('downloadData',['connection'=>'env-0','transfer'=>$snapshot['transfer']]);
                self::assertSame($snapshot['sha256'],hash('sha256',$bytes));
                if ($engine==='sqlite') self::assertStringStartsWith("SQLite format 3",$bytes);
            }
            $format = 'fmbackup';
            $file = $api('exportData',['connection'=>'env-0','tables'=>json_encode([$child,$parent])]+compact('format'));
            $source = $post('downloadData',['connection'=>'env-0','transfer'=>$file['transfer']]);
            $upload = static function ($source) use ($api) {
                $args = $api('startUpload',['size'=>strlen($source)]);
                $api('uploadChunk',$args+['offset'=>0,'chunk'=>base64_encode($source)]);
                return $args;
            };
            if ($engine==='sqlite' && isset($bytes)) {
                $native = $upload($bytes)+['format'=>'sqlite','destination'=>'verified.sqlite'];
                $api('reviewData',['destination'=>'../escape.db']+$native,400);
                $api('reviewData',['destination'=>$dest['path']]+$native,409);
                $review = $api('reviewData',$native);
                $api('applyData',['destination'=>'swapped.sqlite','preview'=>$review['token']]+$native,409);
                $api('applyData',['preview'=>$review['token']]+$native);
                self::assertSame($bytes,file_get_contents($this->workspace.'/verified.sqlite'));
                $api('reviewData',$upload($bytes.'bad')+$native,409);
            }
            $fresh = ['format'=>$format,'fresh'=>'1'];
            if ($engine!=='sqlite') {
                $lines = explode("\n",trim($source));
                $footer = json_decode(array_pop($lines),true);
                $repack = static function ($lines) use ($footer) {
                    $body = implode("\n",$lines)."\n";
                    $footer['sha256'] = hash('sha256',$body);
                    return $body.json_encode($footer)."\n";
                };
                $legacy = $lines;
                $record = json_decode($legacy[1],true);
                unset($record['model']['collations']);
                if ($engine!=='pgsql') {
                    $record['ddl'] = "CREATE TABLE `$parent` (\n  `id` int NOT NULL,\n  `label` varchar(80) COLLATE utf8mb4_bin NOT NULL\n)";
                    $legacy[1] = json_encode($record);
                    $explicit = $upload($repack($legacy))+$fresh;
                    self::assertStringContainsString('utf8mb4_bin',$api('reviewData',$explicit)['sql']);
                    $api('cancelTransfer',$explicit);
                    unset($record['ddl']);
                }
                $legacy[1] = json_encode($record);
                $error = $api('reviewData',$upload($repack($legacy))+$fresh,400);
                self::assertStringContainsString("$parent.label",$error['error']);
                if ($engine!=='pgsql') {
                    // Duplicate a row after valid DDL. Inspect both created tables before fixture cleanup.
                    $lines[3] = $lines[2];
                    $broken = $upload($repack($lines))+$fresh;
                    $approval = $api('reviewData',$broken);
                    $attempt = $broken+['preview'=>$approval['token']];
                    $error = $api('applyData',$attempt,409);
                    self::assertStringContainsString('Restore incomplete',$error['error']);
                    $api('applyData',$attempt,409);
                    $api('reviewData',$broken,409);
                    foreach ([$child,$parent] as $name) {
                        self::assertSame(0,(int)$out->query("SELECT COUNT(*) FROM $prefix$name")->fetchColumn());
                        $out->exec("DROP TABLE $prefix$name");
                    }
                }
            }
            $args = $upload($source)+$fresh;
            $api('reviewData',$upload(str_replace('Hello','altered',$source))+['format'=>$format,'fresh'=>'1'],400);
            $preview = $api('reviewData',$args);
            $out->exec("CREATE TABLE {$prefix}occupied(id INT PRIMARY KEY)");
            $api('applyData',$args+['preview'=>$preview['token']],409);
            $out->exec("DROP TABLE {$prefix}occupied");
            if ($engine!=='sqlite') {
                $definition = $engine==='pgsql' ? "LANGUAGE SQL AS 'SELECT 1'" : 'SELECT 1';
                $out->exec("CREATE PROCEDURE {$prefix}occupied() $definition");
                try { $api('reviewData',$args,409); }
                finally { $out->exec("DROP PROCEDURE {$prefix}occupied"); }
            }
            $preview = $api('reviewData',$args);
            self::assertStringContainsString('CREATE TABLE',$preview['sql']);
            $api('applyData',$args+['preview'=>'wrong'],409);
            $done = $api('applyData',$args+['preview'=>$preview['token']]);
            self::assertTrue($done['verified']);
            self::assertSame(3,$done['count']);
            $restored = $api('structure',['table'=>$parent]);
            self::assertContains("by_label_$suffix",array_column($restored['indexes'],'name'));
            self::assertTrue(array_column($restored['indexes'],'unique','name')["unique_label_$suffix"]);
            self::assertSame('Hello',$out->query("SELECT label FROM $prefix$parent WHERE id=1")->fetchColumn());
            self::assertSame($engine==='sqlite'?1:0,(int)$out->query("SELECT COUNT(*) FROM $prefix$parent WHERE label='hello'")->fetchColumn());
            $out->exec("INSERT INTO $prefix$parent(label) VALUES ('new')");
            self::assertSame(4,(int)$out->query("SELECT id FROM $prefix$parent WHERE label='new'")->fetchColumn());
            $api('reviewData',$upload($source)+['format'=>$format,'fresh'=>'1'],409);
            $csv = "key,name\n1,changed\n5,caf\xe9\n";
            $mapped = $upload($csv)+['format'=>'csv','table'=>$parent,'duplicates'=>'skip','encoding'=>'ISO-8859-1','mapping'=>'{"key":"id","name":"label"}'];
            $preview = $api('reviewData',$mapped);
            self::assertSame(1,$preview['skipped']);
            $api('applyData',$mapped+['preview'=>$preview['token']]);
            self::assertSame('café',$out->query("SELECT label FROM $prefix$parent WHERE id=5")->fetchColumn());
            self::assertSame('Hello',$out->query("SELECT label FROM $prefix$parent WHERE id=1")->fetchColumn());
            self::assertSame($engine==='sqlite'?1:0,(int)$out->query("SELECT COUNT(*) FROM $prefix$parent WHERE label='hello'")->fetchColumn());
            $precise = $upload("id,label\n6,rollback\n1,duplicate\n")+['format'=>'csv','table'=>$parent,'precise'=>'1'];
            $review = $api('reviewData',$precise);
            $error = $api('applyData',$precise+['preview'=>$review['token']],409);
            self::assertStringContainsString('row 2.',$error['error']);
            self::assertSame(0,(int)$out->query("SELECT count(*) FROM $prefix$parent WHERE id=6")->fetchColumn());
            self::assertSame(2,(int)$db->query("SELECT count(*) FROM $parent")->fetchColumn());
        } finally {
            if ($prefix) $db->exec("DROP SCHEMA $target".($engine==='pgsql'?' CASCADE':''));
            $cleanup($child,$parent);
        }
    }

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testActiveCancellationAndBinaryData(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $name = "items_$suffix";
        $profile['querySeconds'] = 6;
        $binary = $engine==='pgsql'?'BYTEA':($engine==='sqlite'?'BLOB':'MEDIUMBLOB');
        try {
            $db->exec("CREATE TABLE $name(id INT PRIMARY KEY,k INT,payload $binary)");
            for ($i=0;$i<5000;$i+=500) {
                $values = [];
                for ($j=$i+1;$j<=$i+500;$j++) $values[] = "($j,1)";
                $db->exec("INSERT INTO $name(id,k) VALUES ".implode(',',$values));
            }
            $settings = ['FM_DATABASES'=>json_encode([$profile])];
            $site = $this->server($settings);
            $site->login($this->password);
            $params = ['connection'=>'env-0'];
            $route = '?route=databaseApi';
            $api = fn($operation,$args=[],$status=200)=>json_decode($site->request($route,$params+compact('operation')+$args,$status),true);
            $api('query',['sql'=>"SELECT id FROM $name",'explain'=>'1','actual'=>'1','allowAnalyze'=>'1'],403);
            $row = ['action'=>'edit','table'=>$name,'id'=>'1'];
            $revision = $api('rowForm',$row)['revision'];
            $changes = json_encode([['name'=>'payload','mode'=>'binary','value'=>base64_encode("\0\xffab")]]);
            $api('rowWrite',$row+compact('revision','changes'));
            $blob = $row+['column'=>'payload'];
            $api('rowBlob',$blob+compact('revision'),409);
            $revision = $api('rowForm',$row)['revision'];
            self::assertSame("\0\xffab",base64_decode($api('rowBlob',$blob+compact('revision'))['chunk']));
            $bytes = str_repeat("\x00\xffABC",150000);
            $ticket = $api('startUpload',['size'=>strlen($bytes)]);
            $api('writeBlob',$ticket+$blob+compact('revision'),409);
            foreach (str_split($bytes,250000) as $i=>$chunk) {
                $api('uploadChunk',$ticket+['offset'=>$i*250000,'chunk'=>base64_encode($chunk)]);
            }
            $api('writeBlob',$ticket+$blob+['revision'=>str_repeat('a',64)],409);
            $api('writeBlob',$ticket+$blob+compact('revision'));
            $api('writeBlob',$ticket+$blob+compact('revision'),410);
            $revision = $api('rowForm',$row)['revision'];
            $read = '';
            while (strlen($read)<strlen($bytes)) {
                $part = $api('rowBlob',$blob+compact('revision')+['offset'=>strlen($read)]);
                self::assertSame(strlen($bytes),$part['length']);
                self::assertNotEmpty($part['chunk']);
                $read .= base64_decode($part['chunk']);
            }
            self::assertSame(hash('sha256',$bytes),hash('sha256',$read));
            $second = $this->server($settings);
            $second->cookie = $site->cookie;
            $second->csrf = $site->csrf;
            $runId = bin2hex(random_bytes(16));
            $sql = "SELECT SUM(a.id) FROM $name a JOIN $name b ON a.k=b.k JOIN $name c ON b.k=c.k";
            $request = $second->prepare($route,$params+['operation'=>'query']+compact('runId','sql'));
            $multi = curl_multi_init();
            curl_multi_add_handle($multi,$request);
            $end = microtime(true)+3;
            do {
                curl_multi_exec($multi,$active);
                if (!$active) break;
                usleep(80000);
                $signal = $api('cancelQuery',compact('runId'));
            } while (!$signal['requested'] && microtime(true)<$end);
            do {
                curl_multi_exec($multi,$active);
                if ($active) curl_multi_select($multi,0.1);
            } while ($active);
            $response = curl_multi_getcontent($request);
            curl_multi_remove_handle($multi,$request);
            self::assertTrue($signal['requested'] ?? false,$response ?? '');
            self::assertStringContainsString('cancel',strtolower($response));
            self::assertLessThan($end+1,microtime(true));
            self::assertFalse($api('cancelQuery',compact('runId'))['requested']);

            // A shorter editor limit must interrupt the same scan without a cancel request.
            $start = hrtime(true);
            $timeout = $api('query',compact('sql','runId') + ['seconds'=>'1','budget'=>'1800'],
                in_array($engine,['mysql','mariadb'],true) ? 503 : 409);
            self::assertMatchesRegularExpression('/timed out|time limit/i', $timeout['error']);
            self::assertLessThan(4, (hrtime(true) - $start) / 1e9);
            self::assertFalse($api('cancelQuery',compact('runId'))['requested']);
            self::assertSame([['5000']], $api('query',['sql'=>"SELECT COUNT(*) FROM $name"])['rows']);
        } finally { $cleanup("unused_$suffix",$name); }
    }

    public function testCreateEmptyFileIsExclusive(): void
    {
        $site = $this->server();
        $site->login($this->password);
        $args = ['name'=>'Test','operation'=>'createSqlite','path'=>'new.sqlite'];
        $api = fn($path,$status)=>$site->request('?route=databaseApi',compact('path')+$args,$status);
        $api('../other.db',400);
        $api('other.php.db',400);
        $api('new.sqlite',200);
        $db = new PDO('sqlite:'.$this->workspace.'/new.sqlite');
        $db->exec("CREATE TABLE keep(id INT); INSERT INTO keep VALUES(7)");
        $api('new.sqlite',409);
        self::assertSame(7,(int)$db->query("SELECT id FROM keep")->fetchColumn());
        file_put_contents($this->workspace.'/other.db-wal','occupied');
        $api('other.db',409);
        self::assertFileDoesNotExist($this->workspace.'/other.db');
    }

    public function testBackupReportsUnavailableSequence(): void
    {
        if (getenv('FM_TEST_DATABASE_ADMIN')!=='1') self::markTestSkipped('Needs an isolated cluster.');
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture('pgsql');
        $user = 'limited_'.$suffix;
        $password = bin2hex(random_bytes(24));
        $schema = $profile['namespace'];
        $db->exec("CREATE ROLE $user LOGIN PASSWORD '$password'");
        try {
            $db->exec("CREATE TABLE ticks(id SERIAL PRIMARY KEY); INSERT INTO ticks DEFAULT VALUES;
                GRANT USAGE ON SCHEMA $schema TO $user; GRANT SELECT ON ticks TO $user");
            $site = $this->server(['FM_DATABASES'=>json_encode([compact('user','password')+$profile])]);
            $site->login($this->password);
            $result = json_decode($site->request('?route=databaseApi',['connection'=>'env-0','operation'=>'exportData',
                'format'=>'fmbackup','tables'=>'["ticks"]']),true);
            self::assertSame(1,$result['count']);
            self::assertStringContainsString('sequence state unavailable',implode(' ',$result['warnings']));
        } finally {
            $cleanup('','');
            $db->exec("DROP ROLE $user");
        }
    }

    public function testRebuildPublishesOnlyAVerifiedSQLiteCopy(): void
    {
        if (!class_exists(SQLite3::class)) self::markTestSkipped('Needs SQLite online backup.');
        [$db,$profile] = $this->databaseFixture('sqlite');
        $db->exec("PRAGMA journal_mode=WAL;
            CREATE TABLE parent(id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL, price DECIMAL(10,2) CHECK(price>=0));
            CREATE TABLE child(id INTEGER PRIMARY KEY, parent_id INT REFERENCES parent(id));
            CREATE TABLE log(value TEXT);
            CREATE VIEW visible AS SELECT label FROM parent;
            CREATE INDEX expensive ON parent(price) WHERE price>10;
            CREATE TRIGGER updated AFTER UPDATE ON parent BEGIN INSERT INTO log VALUES (new.label); END;
            INSERT INTO parent VALUES(1,'001',14.50),(10,'keep sequence',20);
            DELETE FROM parent WHERE id=10;
            INSERT INTO child VALUES(1,1)");
        $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $site->login($this->password);
        $api = fn($operation,$args,$status=200)=>json_decode($site->request('?route=databaseApi',
            compact('operation')+['connection'=>'env-0']+$args,$status),true);
        $args = ['table'=>'parent','task'=>'column','target'=>'label','type'=>'VARCHAR(100)','defaultMode'=>'none',
            'nullable'=>'0','destination'=>'rebuilt.db','constraint'=>'nonempty'];
        $bad = ['type'=>'INTEGER']+$args;
        $review = $api('planObject',$bad);
        $api('createObject',$bad+['preview'=>$review['token']],409);
        $exact = ['conversion'=>'exact','destination'=>'converted.sqlite','constraint'=>'']+$bad;
        $cast = $api('planObject',$exact);
        $api('createObject',$exact+['preview'=>$cast['token']],409);
        self::assertFileDoesNotExist($this->workspace.'/converted.sqlite');
        $db->exec("UPDATE parent SET label='123'");
        self::assertTrue($api('createObject',$exact+['preview'=>$cast['token']])['verified']);
        $converted = new PDO('sqlite:'.$this->workspace.'/converted.sqlite');
        self::assertSame(123,$converted->query('SELECT label FROM parent')->fetchColumn());
        $db->exec("UPDATE parent SET label='001'; DELETE FROM log");
        self::assertFileDoesNotExist($this->workspace.'/rebuilt.db');
        $plan = $api('planObject',$args);
        self::assertTrue($plan['canApply']);
        $api('createObject',['destination'=>'other.db','preview'=>$plan['token']]+$args,409);
        self::assertTrue($api('createObject',$args+['preview'=>$plan['token']])['verified']);
        $api('createObject',$args+['preview'=>$plan['token']],409);
        $copy = new PDO('sqlite:'.$this->workspace.'/rebuilt.db');
        self::assertStringContainsString('CHECK (length(trim("label")) > 0)',$copy->query("SELECT sql FROM sqlite_schema WHERE name='parent'")->fetchColumn());
        self::assertSame('VARCHAR(100)',$copy->query("SELECT type FROM pragma_table_info('parent') WHERE name='label'")->fetchColumn());
        self::assertSame('001',$copy->query('SELECT label FROM visible')->fetchColumn());
        self::assertSame(1,$copy->query("SELECT count(*) FROM pragma_index_list('parent') WHERE name='expensive'")->fetchColumn());
        self::assertSame(1,$copy->query("SELECT count(*) FROM pragma_foreign_key_list('child')")->fetchColumn());
        $copy->exec("UPDATE parent SET label='changed'; INSERT INTO parent(label) VALUES('next')");
        self::assertSame('changed',$copy->query('SELECT value FROM log')->fetchColumn());
        self::assertSame(11,$copy->query('SELECT max(id) FROM parent')->fetchColumn());
        self::assertSame('001',$db->query('SELECT label FROM parent')->fetchColumn());
        self::assertSame(0,$db->query('SELECT count(*) FROM log')->fetchColumn());
    }

    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testIsolatedNativeRecovery(string $engine): void
    {
        if (!getenv('FM_TEST_RECOVERY')) self::markTestSkipped('Needs dedicated expendable recovery servers.');
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $pg = $engine==='pgsql';
        $profile['dumpPath'] = getenv('FM_TEST_DUMP_'.strtoupper($engine));
        $port = (int)$profile['port']+10;
        $profile['recovery'] = ['user'=>'restore_user','password'=>'fixture-pass','port'=>$port,'trustedSource'=>true,'debug'=>$pg,
            'restorePath'=>dirname($profile['dumpPath']).'/'.($pg?'pg_restore':$engine)];
        if ($engine==='mariadb') $profile['dumpHistory'] = true;
        if (!$pg) {
            $name = $profile['schema'] = 'native_'.$suffix;
            $db->exec("CREATE DATABASE $name");
            $db->exec("USE $name");
        }
        try {
            $db->exec("CREATE TABLE example(id INT PRIMARY KEY, note VARCHAR(50))");
            if ($engine==='mariadb') {
                $db->exec("CREATE TABLE historical(id INT PRIMARY KEY, note VARCHAR(50)) WITH SYSTEM VERSIONING");
                $db->exec("INSERT INTO historical VALUES (1,'first')");
                $db->exec("UPDATE historical SET note='second'");
            }
            if ($pg) $db->exec("CREATE PROCEDURE sample_check() LANGUAGE plpgsql AS 'BEGIN PERFORM 1/0; END;'");
            $db->exec("INSERT INTO example VALUES (2,NULL),(1,'important')");
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $site->login($this->password);
            $api = fn($operation,$args=[],$status=200)=>json_decode($site->request('?route=databaseApi',
                ['operation'=>$operation,'connection'=>'env-0']+$args,$status),true);
            self::assertTrue($api('backupInfo')['recovery']);
            $plan = ['task'=>'rename','table'=>'example','target'=>'renamed'];
            $api('createObject',$plan+['verifiedCopy'=>'1'],403);
            $review = $api('prepareRecovery',$plan);
            self::assertSame($engine==='mariadb'?4:2,$review['count']);
            self::assertStringNotContainsString('fixture-pass',json_encode($review));
            $apply = ['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>$review['destination']];
            $api('restoreRecovery',['confirm'=>'example']+$apply,409);
            self::assertSame('rehearsed',$api('restoreRecovery',$apply)['status']);
            $api('restoreRecovery',$apply,409);
            $dest = $review['destination'];
            self::assertMatchesRegularExpression('/^fmrecover[a-f0-9]{20}$/D',$dest);
            $driver = $pg?'pgsql':'mysql';
            $other = new PDO("$driver:host=127.0.0.1;port=$port;dbname=$dest",'restore_user','fixture-pass');
            if ($engine==='mariadb') self::assertSame(['first','second'],$other->query('SELECT note FROM historical FOR SYSTEM_TIME ALL ORDER BY row_start')->fetchAll(PDO::FETCH_COLUMN));
            if ($pg) $other->exec('SET search_path TO '.$profile['namespace']);
            self::assertSame('important',$other->query('SELECT note FROM renamed WHERE id=1')->fetchColumn());
            self::assertSame('important',$db->query('SELECT note FROM example WHERE id=1')->fetchColumn());
            if ($pg) {
                $check = $api('prepareRecovery',['task'=>'debug','target'=>'sample_check']);
                $trace = $api('restoreRecovery',['transfer'=>$check['transfer'],'preview'=>$check['review'],'confirm'=>$check['destination']])['trace'];
                self::assertSame('22012',$trace['state']);
                self::assertSame(1,$trace['frames'][0]['line']);
            }
            $task = $pg ? ['task'=>'publication','target'=>'publish_example'] : ['task'=>'partition','target'=>'example','parts'=>'4'];
            $change = $api('prepareRecovery',$task+['table'=>'example']);
            $outcome = $api('restoreRecovery',['transfer'=>$change['transfer'],'preview'=>$change['review'],'confirm'=>$change['destination']]);
            self::assertSame('rehearsed',$outcome['status']);
            $bad = $api('prepareRecovery');
            $files = glob($this->home.'/state/database-transfers/*-'.$bad['transfer']);
            self::assertCount(1,$files);
            file_put_contents($files[0],'corrupt',FILE_APPEND);
            $api('downloadData',['transfer'=>$bad['transfer']],409);
            $api('restoreRecovery',['transfer'=>$bad['transfer'],'preview'=>$bad['review'],'confirm'=>$bad['destination']],409);
            $upload = $api('startUpload',['size'=>'1']);
            $api('restoreRecovery',['transfer'=>$upload['transfer']]+$apply,409);
        } finally {
            if ($pg) $cleanup('','');
            else $db->exec("DROP DATABASE $name");
        }
    }

    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testSpecialistCatalog(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $shapes = 'shapes_'.$suffix;
        $history = 'history_'.$suffix;
        try {
            $db->exec("CREATE TABLE $shapes(id INT PRIMARY KEY, pin POINT)");
            $db->exec("INSERT INTO $shapes VALUES (1,POINT(3,4))");
            if ($engine==='mariadb') {
                $db->exec("CREATE TABLE $history(id INT PRIMARY KEY, label VARCHAR(20)) WITH SYSTEM VERSIONING");
                $db->exec("INSERT INTO $history VALUES(1,'sample')");
            }
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $site->login($this->password);
            $sample = fn($args,$status=200)=>json_decode($site->request('?route=databaseApi',
                ['operation'=>'sample','connection'=>'env-0']+$args,$status),true);
            $row = $sample(['table'=>$shapes,'field'=>'pin'])['records'][0];
            self::assertEquals([3,4],json_decode($row['geo'],true)['coordinates']);
            $sample(['table'=>$shapes,'field'=>'id'],400);
            if ($engine==='mariadb') {
                $sample(['table'=>$history,'asOf'=>'2025-02-30T00:00:00'],400);
                $args = ['table'=>$history,'asOf'=>gmdate('Y-m-d\TH:i:s',time()+30)];
                self::assertSame([['1','sample']],$sample($args)['rows']);
                self::assertSame(1,(int)$sample($args+['retention'=>'1'])['stats'][0]['versions']);
            }
        } finally { $cleanup($history,$shapes); }
    }

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testServerReporting(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $name = 'weekly_'.$suffix;
        try {
            $db->exec("CREATE TABLE $name (id INT PRIMARY KEY, region VARCHAR(16))");
            $db->exec("INSERT INTO $name VALUES(1,'privatevalue'),(2,'privatevalue')");
            $profile['reportsRoot'] = $this->workspace;
            $profile['historyDays'] = 365;
            $env = ['FM_DATABASES'=>json_encode([$profile])];
            $site = $this->server($env);
            $site->login($this->password);
            $api = fn($operation,$args=[],$status=200)=>json_decode($site->request('?route=databaseApi',
                ['operation'=>$operation,'connection'=>'env-0']+$args,$status),true);
            $select = "SELECT region FROM $name";
            $api('query',['sql'=>$select]);
            $api('query',['sql'=>$select." WHERE region='privatevalue'"]);
            $api('query',['sql'=>$select." WHERE region='another'"]);
            $api('query',['sql'=>'DELETE FROM '.$name],400);
            $rules = ['slowMs'=>'1','errorCount'=>'1','slowCount'=>'0','minutes'=>'15'];
            $api('saveAlerts',['minutes'=>'-1']+$rules,400);
            self::assertSame(['1 failed reads'],$api('saveAlerts',$rules)['alerts']);
            $history = $api('reportHistory');
            self::assertSame(4,$history['total']);
            self::assertSame($history['items'][1]['fingerprint'],$history['items'][2]['fingerprint']);
            self::assertNotSame($history['items'][1]['fingerprint'],$history['items'][3]['fingerprint']);
            self::assertSame(1,$api('reportHistory',['offset'=>3])['rules']['errorCount']);
            self::assertSame('query',$history['items'][0]['kind']);
            self::assertStringNotContainsString('privatevalue',json_encode($history));
            self::assertSame([],$api('clearHistory')['items']);
            $settings = ['name'=>'Daily','sql'=>$select,'minutes'=>'60','dashboard'=>'Sales','group'=>'region'];
            $api('saveQuery',['sql'=>$select.' WHERE id=:id']+$settings,400);
            $api('saveQuery',$settings);
            $scheduled = ['sql'=>$select." WHERE id=:id AND region<>':literal'"]+$settings;
            foreach (['{"id":null}','{"other":1}','{"id":1,"extra":2}','{"id":[]}'] as $invalid) {
                $api('saveQuery',['scheduleParameters'=>$invalid]+$scheduled,400);
            }
            $api('saveQuery',['scheduleParameters'=>'{"id":"2"}']+$scheduled);
            foreach ([2,0] as $count) {
                $proc = proc_open([PHP_BINARY,$this->root.'/index.php','--database-reports'],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$env+$this->env);
                $out = stream_get_contents($pipes[1]);
                $err = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                self::assertSame(0,proc_close($proc),$err);
                self::assertStringContainsString("processed: $count",$out);
                $entries = $api('library')['entries'];
                self::assertEquals([['privatevalue','1','1']],$entries[1]['lastRun']['rows']);
                $entry = $entries[0];
                self::assertTrue($entry['lastRun']['ok']);
                self::assertSame(['region','COUNT','Rows'],$entry['lastRun']['columns']);
                self::assertEquals([['privatevalue','2','2']],$entry['lastRun']['rows']);
            }
        } finally { $cleanup($name,'unused_'.$suffix); }
    }

    public function testVirtualTableMaintenanceChecks(): void
    {
        [$db,$profile] = $this->databaseFixture('sqlite');
        if ((int)$db->query("SELECT count(*) FROM pragma_module_list WHERE name IN ('fts5','rtree')")->fetchColumn()!==2) {
            self::markTestSkipped('Requires FTS5 and R-tree.');
        }
        $db->exec("CREATE VIRTUAL TABLE notes USING fts5(body); INSERT INTO notes VALUES ('preserve me');
            CREATE VIRTUAL TABLE places USING rtree(id,minx,maxx); INSERT INTO places VALUES (1,1,2)");
        $profile['maintenance'] = true;
        $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $site->login($this->password);
        $api = fn($operation,$args,$status=200)=>json_decode($site->request('?route=databaseApi',
            ['operation'=>$operation,'connection'=>'env-0']+$args,$status),true);
        foreach (['ftsCheck'=>'notes','ftsOptimize'=>'notes','treeCheck'=>'places'] as $task=>$table) {
            $plan = $api('maintainPreview',compact('task','table'));
            $api('maintainApply',compact('task','table'),409);
            self::assertTrue($api('maintainApply',compact('task','table')+['preview'=>$plan['token']])['applied']);
        }
        self::assertSame('preserve me',$db->query("SELECT body FROM notes WHERE notes MATCH 'preserve'")->fetchColumn());
        self::assertSame(1,$db->query('SELECT count(*) FROM places')->fetchColumn());
    }

    public function testInterruptibleSqliteReader(): void
    {
        [$db,$profile] = $this->databaseFixture('sqlite');
        $db->exec("INSERT INTO marker VALUES(1),(2),(3)");
        $profile['phpCli'] = PHP_BINARY;
        $profile['querySeconds'] = 1;
        $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $site->login($this->password);
        $query = fn($sql,$status=200)=>json_decode($site->request('?route=databaseApi',
            ['operation'=>'query','connection'=>'env-0','runId'=>bin2hex(random_bytes(16)),'sql'=>$sql],$status),true);
        self::assertEquals([['1'],['2'],['3']],$query('SELECT id FROM marker ORDER BY id')['rows']);
        $query('DELETE FROM marker',400);
        $db->exec('BEGIN EXCLUSIVE');
        try {
            $start = hrtime(true);
            $query('SELECT id FROM marker',409);
            self::assertLessThan(3,(hrtime(true)-$start)/1e9);
        } finally {
            $db->exec('ROLLBACK');
        }
        self::assertSame(3,(int)$db->query('SELECT COUNT(*) FROM marker')->fetchColumn());
    }

    public function testNativePublicSchemaAndIdentity(): void
    {
        if (!getenv('FM_TEST_RECOVERY')) self::markTestSkipped('Needs expendable recovery servers.');
        [$admin,$profile,$suffix,$cleanup] = $this->databaseFixture('pgsql');
        $name = "public_fixture_$suffix";
        $profile['schema'] = $name;
        $profile['namespace'] = 'public';
        $profile['dumpPath'] = getenv('FM_TEST_DUMP_PGSQL');
        $port = (int)$profile['port']+10;
        $profile['recovery'] = ['user'=>'restore_user','password'=>'fixture-pass','port'=>$port,'trustedSource'=>true,
            'restorePath'=>dirname($profile['dumpPath']).'/pg_restore'];
        $admin->exec("CREATE DATABASE $name TEMPLATE template0");
        try {
            $db = new PDO("pgsql:host=127.0.0.1;port={$profile['port']};dbname=$name",$profile['user'],$profile['password']);
            $db->exec("CREATE TABLE public.parent(id INTEGER GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY, value VARCHAR(20));
                INSERT INTO public.parent(value) VALUES ('keep'),('deleted');
                DELETE FROM public.parent WHERE id=2;
                CREATE TABLE public.child(id INTEGER PRIMARY KEY REFERENCES public.parent(id));
                INSERT INTO public.child VALUES(1)");
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $site->login($this->password);
            $api = fn($operation,$args=[],$status=200)=>json_decode($site->request('?route=databaseApi',
                ['operation'=>$operation,'connection'=>'env-0']+$args,$status),true);
            $review = $api('prepareRecovery');
            $dest = $review['destination'];
            $result = $api('restoreRecovery',['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>$dest]);
            self::assertSame('verified',$result['status']);
            $copy = new PDO("pgsql:host=127.0.0.1;port=$port;dbname=$dest",'restore_user','fixture-pass');
            self::assertSame(3,(int)$copy->query("INSERT INTO public.parent(value) VALUES('next') RETURNING id")->fetchColumn());
            self::assertSame('keep',$db->query("SELECT value FROM public.parent JOIN public.child USING(id)")->fetchColumn());
            self::assertSame(1,(int)$db->query("SELECT count(*) FROM public.parent")->fetchColumn());

            // A destination can become occupied after review. Even a failed attempt consumes its ticket.
            $occupied = $api('prepareRecovery');
            $reserved = $occupied['destination'];
            self::assertMatchesRegularExpression('/^fmrecover[a-f0-9]{20}$/D',$reserved);
            $copy->exec("CREATE DATABASE $reserved TEMPLATE template0");
            $guard = new PDO("pgsql:host=127.0.0.1;port=$port;dbname=$reserved",'restore_user','fixture-pass');
            $guard->exec("CREATE TABLE public.keep_me(id INT PRIMARY KEY); INSERT INTO public.keep_me VALUES(42)");
            $args = ['transfer'=>$occupied['transfer'],'preview'=>$occupied['review'],'confirm'=>$reserved];
            $api('restoreRecovery',$args,409);
            $api('restoreRecovery',$args,409);
            self::assertSame(42,(int)$guard->query("SELECT id FROM public.keep_me")->fetchColumn());
            self::assertNull($guard->query("SELECT to_regclass('public.parent')")->fetchColumn());
            $events = file_get_contents($this->home.'/state/database-recovery.jsonl');
            self::assertSame(2,substr_count($events,$reserved));
            self::assertStringContainsString('incomplete',$events);
            self::assertStringNotContainsString('fixture-pass',$events);
        } finally {
            unset($db);
            $admin->exec("DROP DATABASE $name");
            $cleanup('','');
        }
    }
}
