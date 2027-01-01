<?php
declare(strict_types=1);

use FileMagician\Modules\Database\Services\RecoveryMetadata;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;

require_once __DIR__.'/../Support/DatabaseFixture.php';

final class AdvancedEngineTest extends SiteTest
{
    use Tests\DatabaseFixture;

    private function api(array $profile): Closure
    {
        $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $site->login($this->password);
        return static fn($operation,$args=[],$status=200)=>json_decode($site->request('?route=databaseApi',
            compact('operation')+['connection'=>'env-0']+$args,$status),true,flags:JSON_THROW_ON_ERROR);
    }

    public function testNamedConstraintsOnlyPublishVerifiedCopies(): void
    {
        if (!class_exists(SQLite3::class)) self::markTestSkipped('Requires SQLite3.');
        [$db,$profile] = $this->databaseFixture('sqlite');
        $db->exec("INSERT INTO marker VALUES(1);
            CREATE TABLE entry(id INTEGER PRIMARY KEY, first INTEGER, last INTEGER, note TEXT DEFAULT 'a,b',
                CONSTRAINT order_check CHECK(first <= last)) STRICT;
            INSERT INTO entry(id,first,last) VALUES(1,1,3),(2,1,4)");
        $api = $this->api($profile);
        $base = ['task'=>'constraint','table'=>'entry','target'=>'order_check','mode'=>'replace','field'=>'first',
            'constraint'=>'pair','other'=>'last','destination'=>'pair.db'];
        $review = $api('planObject',$base);
        self::assertStringContainsString('UNIQUE ("first", "last")',$review['sql']);
        $api('createObject',['mode'=>'remove','preview'=>$review['token']]+$base,409);
        $api('createObject',$base+['preview'=>$review['token']]);
        $copy = new PDO('sqlite:'.$this->workspace.'/pair.db');
        self::assertSame('a,b',$copy->query('SELECT note FROM entry')->fetchColumn());
        self::assertSame(1,$copy->query("SELECT count(*) FROM pragma_index_list('entry') WHERE [unique]")->fetchColumn());
        $bad = ['mode'=>'add','target'=>'limits','constraint'=>'range','min'=>'2','max'=>'5','destination'=>'bad.db']+$base;
        $review = $api('planObject',$bad);
        $api('createObject',$bad+['preview'=>$review['token']],409);
        self::assertFileDoesNotExist($this->workspace.'/bad.db');
        $api('planObject',['target'=>'malicious);']+$bad,400);
        $fk = ['target'=>'parent','mode'=>'add','parent'=>'marker','constraint'=>'foreign','onDelete'=>'CASCADE','destination'=>'fk.db']+$base;
        $api('planObject',['onDelete'=>'CASCADE;']+$fk,400);
        $api('createObject',$fk+['preview'=>$api('planObject',$fk)['token']]);
        $copy = new PDO('sqlite:'.$this->workspace.'/fk.db');
        $copy->exec('PRAGMA foreign_keys=ON; DELETE FROM marker');
        self::assertSame(0,$copy->query('SELECT COUNT(*) FROM entry')->fetchColumn());
        $remove = ['mode'=>'remove','destination'=>'removed.db']+$base;
        $api('createObject',$remove+['preview'=>$api('planObject',$remove)['token']]);
        (new PDO('sqlite:'.$this->workspace.'/removed.db'))->exec('UPDATE entry SET first=9');
        self::assertSame(2,$db->query('SELECT COUNT(*) FROM entry WHERE first=1')->fetchColumn());
    }

    public function testNativeReadGuardAndProfileIsolation(): void
    {
        if (!$path=getenv('FM_TEST_SQLITE_PROGRESS')) self::markTestSkipped('Build fmprogress.so first.');
        [$db,$profile] = $this->databaseFixture('sqlite');
        $db->exec('WITH RECURSIVE n(i) AS (VALUES(1) UNION ALL SELECT i+1 FROM n WHERE i<2000) INSERT INTO marker SELECT i FROM n');
        $profile['sqliteProgress'] = $path;
        $profile['progressSha256'] = hash_file('sha256',$path);
        $sql = 'SELECT COUNT(*) FROM marker';
        $api = $this->api($profile);
        self::assertSame([['2000']],$api('query',compact('sql')+['sqliteProgress'=>'untrusted'])['rows']);
        $this->api(['progressSha256'=>str_repeat('0',64)]+$profile)('query',compact('sql'),503);
        $db->exec('ALTER TABLE marker ADD COLUMN k INT DEFAULT 1');
        $sql = 'SELECT SUM(a.id) FROM marker a JOIN marker b ON a.k=b.k JOIN marker c ON b.k=c.k';
        $start = microtime(true);
        $timeout = $api('query',compact('sql')+['seconds'=>'1'],409);
        self::assertStringContainsString('timed out',$timeout['error']);
        self::assertLessThan(4,microtime(true)-$start);
        $settings = ['FM_DATABASES'=>json_encode([$profile])];
        $other = $this->server($settings);
        $other->login($this->password);
        $worker = $this->server($settings);
        $worker->cookie = $other->cookie;
        $worker->csrf = $other->csrf;
        $runId = bin2hex(random_bytes(16));
        $args = ['connection'=>'env-0','runId'=>$runId];
        $request = $worker->prepare('?route=databaseApi',$args+['operation'=>'query','sql'=>$sql,'seconds'=>'5']);
        $multi = curl_multi_init();
        curl_multi_add_handle($multi,$request);
        $deadline = microtime(true)+3;
        do {
            curl_multi_exec($multi,$active);
            usleep(50000);
            self::assertFalse($api('cancelQuery',$args)['requested']);
            $cancel = json_decode($other->request('?route=databaseApi',$args+['operation'=>'cancelQuery']),true);
        } while (!$cancel['requested'] && $active && microtime(true)<$deadline);
        self::assertTrue($cancel['requested']);
        do {
            curl_multi_exec($multi,$active);
            if ($active) curl_multi_select($multi,0.1);
        } while ($active);
        self::assertStringContainsString('cancel',curl_multi_getcontent($request));
        curl_multi_remove_handle($multi,$request);
        self::assertLessThan($deadline,microtime(true));
    }

    public function testMultiOwnerPlan(): void
    {
        $base = ['kind'=>'TABLE','grantee'=>null,'privilege'=>null];
        $items = [['name'=>'demo.first','owner'=>'one']+$base,['name'=>'demo.second','owner'=>'two']+$base];
        self::assertSame(['ALTER TABLE demo.first OWNER TO "reader";','ALTER TABLE demo.second OWNER TO "other""owner";'],
            RecoveryMetadata::accessPlan($items,'new',true,['one'=>'reader','two'=>'other"owner']));
    }

    public function testInteractiveDebuggerOnExpendableCopy(): void
    {
        if (!$settings=getenv('FM_TEST_DEBUG_PROFILE')) self::markTestSkipped('Requires a disposable pldbgapi fixture.');
        if (getenv('FM_TEST_RELEASE')==='1') $this->unpack();
        $run = function (string $database,string $commands,int $expected=0) use ($settings): string {
            $process = proc_open([PHP_BINARY,$this->root.'/index.php','--database-debug','env-0',$database,'test_steps'],
                [['pipe','r'],['pipe','w'],['redirect',1]],$pipes,$this->home,['FM_DATABASES'=>$settings]+$this->env);
            fwrite($pipes[0],$commands);
            fclose($pipes[0]);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame($expected,proc_close($process),$output);
            return $output;
        };
        $run('postgres',"quit\n",1);
        $database = 'fmrecover11111111111111111111';
        $result = $run($database,"next\nvars\nstack\nstep\nvars\nquit\n");
        self::assertStringContainsString('"value":"5"',$result);
        self::assertStringContainsString('"value":"7"',$result);
        self::assertStringContainsString('"level":"0"',$result);
        self::assertStringContainsString('"enabled":"t"',$run($database,"break 5\ncontinue\nquit\n"));
        $run($database,"invalid\n",1);
    }

    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    #[TestWith(['pgsql'])]
    public function testAdministratorPlans(string $engine): void
    {
        if (!getenv('FM_TEST_P2')) self::markTestSkipped('Requires expendable server fixtures.');
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $table = 'events_'.$suffix;
        $view = 'details_'.$suffix;
        $api = $this->api(['replicationStatus'=>true]+$profile);
        try {
            $db->exec("CREATE TABLE $table(id INT PRIMARY KEY, value INT)");
            $db->exec("INSERT INTO $table VALUES(1,2),(10,20)");
            $args = ['task'=>'replica','name'=>'local_test','user'=>'replicator','host'=>'publisher.example','port'=>'3306'];
            if ($engine==='pgsql') {
                $subscription = 'local_'.$suffix;
                $args = ['task'=>'subscription','name'=>$subscription,'service'=>'source','publication'=>'changes','slot'=>'test_slot'];
                $api('enginePlan',['service'=>"invalid'"]+$args,400);
                $plan = $api('enginePlan',$args);
                self::assertStringContainsString('connect=false, enabled=false',$plan['sql']);
                $db->exec($plan['sql']);
                try {
                    self::assertSame(0,(int)$db->query("SELECT subenabled::int FROM pg_subscription WHERE subname='$subscription'")->fetchColumn());
                    self::assertContains($subscription,array_column($api('health')['subscriptions'],'subscription'));
                } finally {
                    $db->exec("ALTER SUBSCRIPTION $subscription SET (slot_name=NONE); DROP SUBSCRIPTION $subscription");
                }
                return;
            }
            if ($engine==='mysql') {
                $api('enginePlan',['host'=>"host'"]+$args,400);
                $this->api($profile)('enginePlan',$args,403);
                self::assertStringContainsString('SOURCE_SSL_VERIFY_SERVER_CERT=1',$api('enginePlan',$args)['sql']);
            } else $api('enginePlan',$args,409);
            $db->exec("CREATE SQL SECURITY INVOKER VIEW $view AS SELECT id FROM $table");
            $def = ['task'=>'definer','kind'=>'VIEW','name'=>$view,'account'=>'mapped@localhost'];
            $api('enginePlan',['account'=>'injected;@host']+$def,400);
            self::assertStringContainsString('DEFINER=`mapped`@`localhost` SQL SECURITY INVOKER',$api('enginePlan',$def)['sql']);
            $base = ['task'=>'partition','target'=>$table,'table'=>$table,'field'=>'id','parts'=>'2'];
            $api('planObject',['partitionMode'=>'range','bounds'=>'3,2']+$base,400);
            foreach (['key','add','coalesce','remove','range'] as $mode) {
                $input = $base+['partitionMode'=>$mode,'bounds'=>'3,10'];
                $plan = $api('planObject',$input);
                $api('createObject',$input+['preview'=>$plan['token']],403);
                $db->exec($plan['sql']);
                self::assertSame(2,(int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn());
            }
        } finally {
            if ($engine==='pgsql') $cleanup('','');
            else {
                $db->exec("DROP VIEW IF EXISTS $view");
                $db->exec("DROP TABLE IF EXISTS $table");
            }
        }
    }

    #[TestWith(['timestamp'])]
    #[TestWith(['transaction'])]
    public function testCustomPeriodsAndRetention(string $periodType): void
    {
        if (!getenv('FM_TEST_P2')) self::markTestSkipped('Requires expendable MariaDB.');
        [$db,$profile,$suffix] = $this->databaseFixture('mariadb');
        $table = 'versions_'.$suffix;
        $api = $this->api($profile);
        try {
            $db->exec("CREATE TABLE $table(id INT PRIMARY KEY, label VARCHAR(20)) ENGINE=InnoDB");
            $input = compact('table','periodType')+['task'=>'temporal','target'=>'valid from','end'=>'valid to'];
            $plan = $api('planObject',$input);
            $api('createObject',$input,403);
            $db->exec($plan['sql']);
            $db->exec("INSERT INTO $table(id,label) VALUES (1,'before')");
            $db->exec("UPDATE $table SET label='after'");
            $all = $api('sample',compact('table')+['asOf'=>'','historyMode'=>'all']);
            self::assertSame('valid from',$all['start']);
            self::assertCount(2,$all['rows']);
            $tx = $periodType==='transaction';
            self::assertSame($tx,$all['transaction']);
            $asOf = $tx?$all['rows'][0][2]:gmdate('Y-m-d\TH:i:s',time()-3600);
            $options = compact('table','asOf')+['historyMode'=>$periodType,'retention'=>'1'];
            $api('sample',['asOf'=>'1;']+$options,400);
            $sample = $api('sample',$options);
            self::assertSame(2,(int)$sample['stats'][0]['versions']);
            if ($tx) self::assertSame('before',$sample['rows'][0][1]);
            self::assertStringContainsString('DELETE HISTORY FROM',$sample['retentionSql']);
            $db->exec($sample['retentionSql']);
            self::assertSame(2,(int)$db->query("SELECT COUNT(*) FROM $table FOR SYSTEM_TIME ALL")->fetchColumn());
        } finally { $db->exec("DROP TABLE IF EXISTS $table"); }
    }
}
