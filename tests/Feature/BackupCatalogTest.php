<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\TestWith;
use FileMagician\Modules\Database\Repositories\DatabaseVault;
use FileMagician\Modules\Database\Repositories\QueryLibrary;
use FileMagician\Modules\Database\Services\DatabaseConnections;
use FileMagician\Modules\Database\Services\NativeBackup;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\SiteTest;

require_once __DIR__ . '/../Support/DatabaseFixture.php';

final class BackupCatalogTest extends SiteTest
{
    use Tests\DatabaseFixture;

    private function database(): array
    {
        $db = new PDO('sqlite:'.$this->workspace.'/source.db');
        $db->exec("CREATE TABLE t(id INTEGER PRIMARY KEY); INSERT INTO t VALUES(1)");
        $this->env['FM_DATABASES'] = json_encode([['driver'=>'sqlite','name'=>'Source','path'=>'source.db','backupRoot'=>$this->workspace],
            ['driver'=>'sqlite','name'=>'Second','path'=>'source.db','backupRoot'=>$this->workspace],
            ['driver'=>'sqlite','name'=>'Disabled','path'=>'source.db']]);
        $site = $this->signedIn();
        $api = fn($operation,$data=[],$code=200)=>json_decode($site->request('?route=databaseApi',
            compact('operation')+$data+['connection'=>'env-0'],$code),true,flags:JSON_THROW_ON_ERROR);
        return [$db,$api,$site];
    }

    private function tick(int $expected=0): string
    {
        $process = proc_open([PHP_BINARY,$this->root.'/index.php','--database-backups'],
            [1=>['pipe','w'],2=>['redirect',1]],$pipes,$this->home,$this->env);
        $text = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame($expected,proc_close($process),$text);
        return $text;
    }

    public function testScheduledAndManualBackupsAreScopedAndReverified(): void
    {
        [$db,$api,$site] = $this->database();
        $api('backupCatalog',['connection'=>'env-2'],403);
        $policy = ['minutes'=>'60','keep'=>'2','days'=>'30','restore'=>'1','revision'=>''];
        $api('backupPolicy',['keep'=>'0']+$policy,400);
        $api('backupPolicy',['days'=>'500']+$policy,400);
        $api('backupPolicy',$policy);
        $api('backupPolicy',$policy,409);
        self::assertStringContainsString('Saved backup',$this->tick());
        self::assertStringContainsString('No backups due',$this->tick());
        $db->exec('INSERT INTO t VALUES(2)');
        $data = $api('saveBackup');
        self::assertCount(2,$data['archives']);
        [$manual,$scheduled] = $data['archives'];
        self::assertTrue($scheduled['scheduled']);
        $args = ['archive'=>$scheduled['id'],'destination'=>'restored.db'];
        $api('prepareRecovery',['connection'=>'env-1']+$args,403);
        $api('openBackup',['connection'=>'env-1']+$args,404);
        $api('openBackup',['archive'=>'../outside'],404);
        $api('removeBackup',$args+['confirm'=>$scheduled['sha256']],409);
        $review = $api('prepareRecovery',$args);
        $apply = ['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>'restored.db'];
        $site2 = $this->signedIn();
        $site2->request('?route=databaseApi',['operation'=>'restoreRecovery','connection'=>'env-0']+$apply,410);
        $api('restoreRecovery',$apply);
        $api('restoreRecovery',$apply,409);
        self::assertSame(1,(new PDO('sqlite:'.$this->workspace.'/restored.db'))->query('SELECT count(*) FROM t')->fetchColumn());
        self::assertSame(2,$db->query('SELECT count(*) FROM t')->fetchColumn());
        $review = $api('prepareRecovery',['destination'=>'race.db']+$args);
        file_put_contents($this->workspace.'/race.db','other writer');
        $api('restoreRecovery',['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>'race.db'],409);
        self::assertSame('other writer',file_get_contents($this->workspace.'/race.db'));
        $review = $api('prepareRecovery',['destination'=>'blocked.db']+$args);
        $api('backupPolicy',['revision'=>$data['policy']['revision'],'restore'=>'0']+$policy);
        $api('restoreRecovery',['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>'blocked.db'],403);
        self::assertFileDoesNotExist($this->workspace.'/blocked.db');
        $files = glob($this->env['FM_STATE'].'/database-backups-*/'.$manual['id'].'.archive');
        self::assertCount(1,$files);
        self::assertSame(0600,fileperms($files[0])&0777);
        file_put_contents($files[0],'damaged',LOCK_EX);
        $api('openBackup',['archive'=>$manual['id']],409);
        $catalog = $api('removeBackup',['archive'=>$manual['id'],'confirm'=>$manual['sha256']]);
        self::assertFileDoesNotExist($files[0]);
        self::assertCount(1,$catalog['archives']);
    }

    #[RunInSeparateProcess]
    public function testDamagedCatalogDoesNotBlockOtherSchedules(): void
    {
        [, $api] = $this->database();
        $policy = ['minutes'=>'60','keep'=>'2','days'=>'7','restore'=>'0','revision'=>''];
        $api('backupPolicy',$policy);
        $api('backupPolicy',['connection'=>'env-1']+$policy);
        foreach ($this->env as $key=>$value) putenv("$key=$value");
        $key = 'database-backups-'.QueryLibrary::scope('env-0',DatabaseConnections::profiles()['env-0']);
        $path = $this->env['FM_STATE'].'/'.$key.'.enc';
        self::assertFileExists($path);
        file_put_contents($path,'damaged');
        $output = $this->tick(1);
        self::assertStringContainsString('Cannot read backup settings for env-0',$output);
        self::assertStringContainsString('Saved backup for env-1',$output);
        self::assertCount(1,$api('backupCatalog',['connection'=>'env-1'])['archives']);
    }

    #[RunInSeparateProcess]
    public function testWorkerRetentionContentionInterruptedRunAndFailure(): void
    {
        [$db,$api] = $this->database();
        foreach ($this->env as $key=>$value) putenv("$key=$value");
        $key = 'database-backups-'.QueryLibrary::scope('env-0',DatabaseConnections::profiles()['env-0']);
        $api('backupPolicy',['minutes'=>'60','keep'=>'2','days'=>'7','restore'=>'0','revision'=>'']);
        $manual = $api('saveBackup')['archives'][0];
        $file = $this->env['FM_STATE'].'/'.$key.'/'.str_repeat('a',32).'.part';
        file_put_contents($file,'interrupted');
        $orphan = dirname($file).'/'.str_repeat('b',32).'.archive';
        file_put_contents($orphan,'unpublished');
        DatabaseVault::change($key,static fn($data)=>['pending'=>str_repeat('b',32)]+$data);
        $lock = fopen($this->env['FM_STATE'].'/database-backup-worker.lock','c+b');
        self::assertTrue(flock($lock,LOCK_EX));
        try { self::assertStringContainsString('already active',$this->tick()); }
        finally { fclose($lock); }
        self::assertFileExists($file);
        $this->tick();
        self::assertFileDoesNotExist($file);
        self::assertFileDoesNotExist($orphan);
        $due = static function ($age=0) use ($key) {
            DatabaseVault::change($key,static function ($state) use ($age) {
                $state['last'] = ['status'=>'started','at'=>time()-3601];
                foreach ($state['archives'] as &$item) $item['at'] -= $age;
                return $state;
            });
        };
        $due();
        $this->tick();
        $due();
        $this->tick();
        self::assertCount(3,$api('backupCatalog')['archives']);
        $due(86400*8);
        $this->tick();
        $archives = $api('backupCatalog')['archives'];
        self::assertCount(2,$archives);
        self::assertSame($manual['id'],$archives[1]['id']);
        $due();
        rename($this->workspace.'/source.db',$this->workspace.'/absent.db');
        $this->tick(1);
        $state = $api('backupCatalog');
        self::assertSame('failed',$state['last']['status']);
        self::assertSame($archives,$state['archives']);
        self::assertStringContainsString('No backups due',$this->tick());
    }

    #[RunInSeparateProcess]
    public function testRotationProtectsOnlyTheLastVerifiedScheduledCopy(): void
    {
        [$db,$api] = $this->database();
        foreach ($this->env as $key=>$value) putenv("$key=$value");
        $key = 'database-backups-'.QueryLibrary::scope('env-0',DatabaseConnections::profiles()['env-0']);
        $policy = $api('backupPolicy',['minutes'=>'60','keep'=>'1','days'=>'1','restore'=>'1','revision'=>'']);
        self::assertStringContainsString('overdue',$policy['notice']);
        $rotate = function () use ($db,$key,$api) {
            $db->exec('INSERT INTO t DEFAULT VALUES');
            DatabaseVault::change($key,static fn($data)=>['last'=>null]+$data);
            $this->tick();
            return $api('backupCatalog')['archives'][0];
        };
        $approve = static function ($archive,$destination) use ($api) {
            $plan = $api('prepareRecovery',compact('archive','destination'));
            return ['transfer'=>$plan['transfer'],'preview'=>$plan['review'],'confirm'=>$destination];
        };
        $first = $rotate();
        $api('restoreRecovery',$approve($first['id'],'one.db'));
        $second = $rotate();
        $catalog = $api('backupCatalog');
        self::assertSame($first['id'],$catalog['extra']);
        self::assertSame($first['sha256'],$catalog['protected']['sha256']);
        self::assertStringContainsString('Retention exception',$catalog['notice']);
        $blocked = $approve($second['id'],'two.db');
        file_put_contents($this->workspace.'/two.db','concurrent');
        $api('restoreRecovery',$blocked,409);
        $staged = $api('openBackup',['archive'=>$second['id']]);
        $stale = $approve($second['id'],'stale.db');
        $third = $rotate();
        $api('downloadData',$staged,410);
        $api('restoreRecovery',$stale,410);
        $catalog = $api('backupCatalog');
        self::assertSame([$third['id'],$first['id']],array_column($catalog['archives'],'id'));
        self::assertSame($first['id'],$catalog['verified']['id']);
        self::assertSame('two.db',$catalog['attempt']['destination']);
        $api('restoreRecovery',$approve($third['id'],'three.db'));
        $catalog = $api('backupCatalog');
        self::assertSame([$third['id']],array_column($catalog['archives'],'id'));
        self::assertSame('',$catalog['notice']);
        self::assertSame($third['sha256'],$catalog['protected']['sha256']);
        self::assertFileDoesNotExist($this->env['FM_STATE'].'/'.$key.'/'.$first['id'].'.archive');
    }

    public function testRealVolumeExhaustionDuringCaptureAndRestore(): void
    {
        $mount = getenv('FM_TEST_RECOVERY_VOLUME');
        if (!$mount) self::markTestSkipped('Requires a disposable 32–128 MiB volume.');
        self::assertSame($mount,realpath($mount));
        self::assertNotSame(stat(dirname($mount))['dev'],stat($mount)['dev']);
        self::assertGreaterThanOrEqual(32*1048576,disk_total_space($mount));
        self::assertLessThanOrEqual(128*1048576,disk_total_space($mount));
        $dir = $mount.'/fm-'.bin2hex(random_bytes(10));
        self::assertTrue(mkdir($dir,0700));
        try {
            $this->env['FM_ROOT'] = $this->workspace = $dir.'/workspace';
            $this->env['FM_STATE'] = $dir.'/state';
            mkdir($this->workspace,0700);
            [$db,$api] = $this->database();
            $db->exec('CREATE TABLE big(payload BLOB); INSERT INTO big VALUES(zeroblob(4194304))');
            $api('backupPolicy',['minutes'=>'0','keep'=>'1','days'=>'1','restore'=>'1','revision'=>'']);
            $original = $api('saveBackup')['archives'];
            $args = ['archive'=>$original[0]['id'],'destination'=>'retry.db'];
            $review = $api('prepareRecovery',$args);
            $apply = static fn($r)=>['transfer'=>$r['transfer'],'preview'=>$r['review'],'confirm'=>'retry.db'];
            $filler = fopen($dir.'/filler','xb');
            for ($i=0;$i<512 && disk_free_space($mount)>1048576;++$i) {
                self::assertSame(262144,fwrite($filler,str_repeat('x',262144)));
            }
            fclose($filler);
            self::assertLessThanOrEqual(1048576,disk_free_space($mount));
            $api('saveBackup',[],[409,507]);
            $api('restoreRecovery',$apply($review),507);
            unlink($dir.'/filler');
            self::assertFileDoesNotExist($this->workspace.'/retry.db');
            self::assertSame([],glob($dir.'/state/history-*/pending-*'));
            self::assertSame([],glob($dir.'/state/database-backups-*/*.part*'));
            self::assertSame($original,$api('backupCatalog')['archives']);
            self::assertSame(4194304,$db->query('SELECT length(payload) FROM big')->fetchColumn());
            $api('restoreRecovery',$apply($review),409);
            $fresh = $api('prepareRecovery',$args);
            self::assertSame('verified',$api('restoreRecovery',$apply($fresh))['status']);
            self::assertSame($original[0]['sha256'],hash_file('sha256',$this->workspace.'/retry.db'));
        } finally {
            unset($db);
            $this->remove($dir);
        }
    }

    #[RunInSeparateProcess]
    public function testKilledPublisherAndRestoreWorkerPreserveLastTestedArchive(): void
    {
        if (!getenv('FM_TEST_RECOVERY') || !getenv('FM_TEST_DUMP_PGSQL') || PHP_OS_FAMILY==='Windows') {
            self::markTestSkipped('Requires disposable PostgreSQL servers and Unix signals.');
        }
        [$db,$profile,,$cleanup] = $this->databaseFixture('pgsql');
        $profile['backupRoot'] = $this->workspace;
        $profile['dumpPath'] = $this->home.'/pg_dump';
        $profile['recovery'] = ['user'=>'restore_user','password'=>'fixture-pass','port'=>(int)$profile['port']+10,
            'trustedSource'=>true,'restorePath'=>$this->home.'/pg_restore'];
        $this->env['FM_DATABASES'] = json_encode([$profile]);
        foreach ($this->env as $name=>$value) putenv("$name=$value");
        $key = 'database-backups-'.QueryLibrary::scope('env-0',DatabaseConnections::profiles()['env-0']);
        $dir = $this->env['FM_STATE'].'/'.$key;
        $due = static fn()=>DatabaseVault::change($key,static fn($data)=>['last'=>null]+$data);
        $tool = function ($name,$before='') {
            $path = $this->home.'/'.$name;
            $binary = dirname(getenv('FM_TEST_DUMP_PGSQL')).'/'.$name;
            file_put_contents($path,"#!/bin/sh\ncd ".escapeshellarg($this->home)." || exit 1\n".$before."\nexec ".escapeshellarg($binary).' "$@"');
            chmod($path,0700);
        };
        $tool('pg_dump');
        $tool('pg_restore');
        $site = $this->signedIn();
        $api = static function ($operation,$args=[],$code=200) use (&$site) {
            return json_decode($site->request('?route=databaseApi',compact('operation')+['connection'=>'env-0']+$args,$code),true);
        };
        $apply = static fn($r)=>['transfer'=>$r['transfer'],'preview'=>$r['review'],'confirm'=>$r['destination']];
        try {
            $db->exec('CREATE TABLE example(id INT PRIMARY KEY); INSERT INTO example VALUES(1)');
            $api('backupPolicy',['minutes'=>'60','keep'=>'1','days'=>'1','restore'=>'1','revision'=>'']);
            $this->tick();
            $good = $api('backupCatalog')['archives'][0];
            $review = $api('prepareRecovery',['archive'=>$good['id']]);
            self::assertSame('verified',$api('restoreRecovery',$apply($review))['status']);
            $db->exec('INSERT INTO example VALUES(2)');
            $due();
            // Wait at the real catalog lock after the archive rename, before publication.
            $tool('pg_dump',': > dumping; i=0; while [ ! -f release ]; do i=$((i+1)); [ "$i" -lt 200 ] || exit 1; sleep 0.05; done');
            $worker = proc_open([PHP_BINARY,$this->root.'/index.php','--database-backups'],
                [1=>['pipe','w'],2=>['redirect',1]],$pipes,$this->home,$this->env);
            try {
                for ($i=0;$i<500 && !is_file($this->home.'/dumping');++$i) usleep(10000);
                self::assertFileExists($this->home.'/dumping');
                $pending = DatabaseVault::readAll($key)['pending'];
                $lock = fopen($dir.'.lock','r+b');
                self::assertTrue(flock($lock,LOCK_EX));
                touch($this->home.'/release');
                for ($i=0;$i<500 && !is_file("$dir/$pending.archive");++$i) usleep(10000);
                self::assertFileExists("$dir/$pending.archive");
            } finally {
                proc_terminate($worker,9);
                proc_close($worker);
                if (isset($lock)) fclose($lock);
            }
            self::assertSame([$good],$api('backupCatalog')['archives']);
            $api('openBackup',['archive'=>$pending],404);
            $due();
            $this->tick();
            self::assertFileDoesNotExist("$dir/$pending.archive");
            self::assertFileDoesNotExist("$dir/$pending.json");
            [$new,$kept] = $api('backupCatalog')['archives'];
            self::assertSame($good,$kept);
            self::assertNotSame($good['sha256'],$new['sha256']);

            // The recovery database exists when pg_restore starts. Terminate the owning PHP process.
            $tool('pg_restore',': > restoring; sleep 1; exit 1');
            $review = $api('prepareRecovery',['archive'=>$new['id']]);
            $request = $site->prepare('?route=databaseApi',['operation'=>'restoreRecovery','connection'=>'env-0']+$apply($review));
            $batch = curl_multi_init();
            curl_multi_add_handle($batch,$request);
            for ($i=0;$i<500 && !is_file($this->home.'/restoring');++$i) {
                curl_multi_exec($batch,$running);
                usleep(10000);
            }
            self::assertFileExists($this->home.'/restoring');
            $this->killLastServer();
            curl_multi_remove_handle($batch,$request);
            $next = $this->server();
            $next->cookie = $site->cookie;
            $next->csrf = $site->csrf;
            $site = $next;
            $catalog = $api('backupCatalog');
            self::assertSame($review['destination'],$catalog['attempt']['destination']);
            self::assertStringContainsString('incomplete',$catalog['notice']);
            self::assertSame($good['id'],$catalog['protected']['id']);
            // A surviving client can hold inherited descriptors until it exits.
            $job = fopen($dir.'-job.lock','r+b');
            for ($i=0;$i<500 && !flock($job,LOCK_EX|LOCK_NB);++$i) usleep(10000);
            self::assertLessThan(500,$i);
            fclose($job);
            $api('restoreRecovery',$apply($review),409);
            $retry = $api('prepareRecovery',['archive'=>$new['id']]);
            self::assertNotSame($review['destination'],$retry['destination']);
            $api('restoreRecovery',$apply($retry),409);
            self::assertSame($good['id'],$api('backupCatalog')['protected']['id']);
            $tool('pg_restore');
            $fresh = $api('prepareRecovery',['archive'=>$new['id']]);
            self::assertSame('verified',$api('restoreRecovery',$apply($fresh))['status']);
            self::assertSame([$new],$api('backupCatalog')['archives']);
            self::assertSame(2,(int)$db->query('SELECT count(*) FROM example')->fetchColumn());
        } finally { $cleanup('',''); }
    }

    public function testNativeWriterRejectsFullOutputStream(): void
    {
        if (!function_exists('proc_open')) self::markTestSkipped('Requires native client support.');
        // Simulate a rejected write without filling the test machine's filesystem.
        $sink = fopen('php://memory','rb');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(507);
        NativeBackup::execute([PHP_BINARY,'-r','echo "archive";'],[],$sink);
    }

    public function testInsufficientRestoreSpaceLeavesNoDestinationOrReusableApproval(): void
    {
        $this->env['FM_QUOTA_BYTES'] = '1024';
        [$db,$api] = $this->database();
        $api('backupPolicy',['minutes'=>'0','keep'=>'2','days'=>'30','restore'=>'1','revision'=>'']);
        $archive = $api('saveBackup')['archives'][0]['id'];
        $review = $api('prepareRecovery',['archive'=>$archive,'destination'=>'copy.db']);
        $apply = ['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>'copy.db'];
        $api('restoreRecovery',$apply,507);
        $api('restoreRecovery',$apply,409);
        self::assertFileDoesNotExist($this->workspace.'/copy.db');
        self::assertSame(1,$db->query('SELECT count(*) FROM t')->fetchColumn());
    }

    public function testInterruptedRestoreConcurrentWriterAndOperatorPinnedArchive(): void
    {
        if (!getenv('FM_TEST_RECOVERY') || !getenv('FM_TEST_DUMP_PGSQL')) self::markTestSkipped('Requires disposable PostgreSQL servers.');
        [$db,$profile,,$cleanup] = $this->databaseFixture('pgsql');
        $profile['backupRoot'] = $this->workspace;
        $profile['dumpPath'] = getenv('FM_TEST_DUMP_PGSQL');
        $profile['recovery'] = ['user'=>'restore_user','password'=>'fixture-pass','port'=>(int)$profile['port']+10,
            'trustedSource'=>true,'restorePath'=>dirname($profile['dumpPath']).'/pg_restore'];
        $connect = function (array $config) {
            $site = $this->server(['FM_DATABASES'=>json_encode([$config])]);
            $site->login($this->password);
            return static function ($operation,$args=[],$code=200) use ($site) {
                $body = $site->request('?route=databaseApi',compact('operation')+['connection'=>'env-0']+$args,$code);
                return $operation==='downloadData' ? $body : json_decode($body,true,flags:JSON_THROW_ON_ERROR);
            };
        };
        $apply = static fn($r)=>['transfer'=>$r['transfer'],'preview'=>$r['review'],'confirm'=>$r['destination']];
        try {
            $db->exec('CREATE TABLE example(id INT PRIMARY KEY); INSERT INTO example VALUES (1)');
            $api = $connect($profile);
            $api('backupPolicy',['minutes'=>'0','keep'=>'1','days'=>'1','restore'=>'1','revision'=>'']);
            $archive = $api('saveBackup')['archives'][0]['id'];

            $other = $profile;
            $other['recovery']['trustedSource'] = false;
            $untrusted = $connect($other)('saveBackup')['archives'][0];
            self::assertFalse($untrusted['trusted']);
            $api('prepareRecovery',['archive'=>$untrusted['id']],403);

            // Commit a change between the first verification pass and the real dump.
            $writer = $profile;
            $writer['dumpPath'] = $this->home.'/pg_dump';
            $insert = '(new PDO("pgsql:host=127.0.0.1;port='.(int)$profile['port'].';dbname=postgres","fm_fixture",getenv("PGPASSWORD")))
                ->exec("INSERT INTO '.$profile['namespace'].'.example VALUES (2)");';
            file_put_contents($writer['dumpPath'],"#!/bin/sh\n".escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($insert)." || exit 1\nexec ".escapeshellarg($profile['dumpPath']).' "$@"');
            chmod($writer['dumpPath'],0700);
            $connect($writer)('saveBackup',[],409);
            self::assertSame(2,(int)$db->query('SELECT count(*) FROM example')->fetchColumn());
            self::assertCount(2,$api('backupCatalog')['archives']);

            // Terminate the native client after the new database has been reserved.
            $broken = $profile;
            $path = $broken['recovery']['restorePath'] = $this->home.'/pg_restore';
            file_put_contents($path,"#!/bin/sh\nkill -TERM $$\n");
            chmod($path,0700);
            $crash = $connect($broken);
            $review = $crash('prepareRecovery',compact('archive'));
            $crash('restoreRecovery',$apply($review),409);
            $crash('restoreRecovery',$apply($review),409);
            $lines = file($this->env['FM_STATE'].'/database-recovery.jsonl');
            $audit = array_map(static fn($line)=>json_decode($line,true),$lines);
            self::assertSame(['started','incomplete'],array_column($audit,6));
            self::assertSame([$review['destination'],$review['destination']],array_column($audit,3));
            $retry = $api('prepareRecovery',compact('archive'));
            self::assertNotSame($review['destination'],$retry['destination']);
            self::assertSame('verified',$api('restoreRecovery',$apply($retry))['status']);

            $bytes = $api('downloadData',$api('openBackup',compact('archive')));
            $sha = hash('sha256',$bytes);
            $dir = $this->env['FM_STATE'].'/trusted-archives';
            mkdir($dir,0700);
            file_put_contents("$dir/$sha",$bytes);
            chmod("$dir/$sha",0600);
            $api('prepareRecovery',['archive'=>$sha],404);
            $profile['recovery']['trustedArchives'] = [$sha];
            $pinned = $connect($profile);
            $registered = $pinned('prepareRecovery',['archive'=>$sha]);
            self::assertTrue($registered['registered']);
            self::assertFalse($pinned('restoreRecovery',$apply($registered))['verified']);
            self::assertSame($archive,$pinned('backupCatalog')['verified']['id']);
            self::assertArrayNotHasKey('protected',$pinned('backupCatalog'));
            file_put_contents("$dir/$sha",str_repeat('X',strlen($bytes)));
            $pinned('prepareRecovery',['archive'=>$sha],409);
            self::assertSame(2,(int)$db->query('SELECT count(*) FROM example')->fetchColumn());
        } finally { $cleanup('',''); }
    }

    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testSavedServerArchiveRestoresPastRowsAndSequenceState(string $engine): void
    {
        if (!getenv('FM_TEST_RECOVERY')) self::markTestSkipped('Requires expendable native recovery servers.');
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $pg = $engine==='pgsql';
        $profile['backupRoot'] = $this->workspace;
        $profile['dumpPath'] = getenv('FM_TEST_DUMP_'.strtoupper($engine));
        $port = (int)$profile['port']+10;
        $profile['recovery'] = ['user'=>'restore_user','password'=>'fixture-pass','port'=>$port,'trustedSource'=>true,
            'restorePath'=>dirname($profile['dumpPath']).'/'.($pg?'pg_restore':$engine)];
        if (!$pg) {
            $name = $profile['schema'] = 'native_'.$suffix;
            $db->exec("CREATE DATABASE $name");
            $db->exec("USE $name");
        }
        try {
            $db->exec('CREATE TABLE example(id INT PRIMARY KEY)');
            $db->exec('CREATE TABLE related_item(id INT PRIMARY KEY, parent_id INT, CONSTRAINT parent_fk FOREIGN KEY (parent_id) REFERENCES example(id) ON DELETE CASCADE)');
            $db->exec('INSERT INTO example VALUES (1)');
            if ($pg || $engine==='mariadb') {
                $db->exec('CREATE SEQUENCE ticket START WITH 11 INCREMENT BY 3 MINVALUE 2 MAXVALUE 1000 CACHE 1 CYCLE');
                $db->query($pg?"SELECT nextval('ticket')":'SELECT NEXT VALUE FOR ticket')->fetchColumn();
            }
            if ($pg) {
                $db->exec('CREATE VIEW related AS SELECT id FROM example');
                $db->exec('GRANT SELECT ON example TO PUBLIC');
                $db->exec('GRANT UPDATE (id) ON example TO PUBLIC');
                $db->exec("CREATE FUNCTION sample() RETURNS integer LANGUAGE sql AS 'SELECT 1'");
                $db->exec('REVOKE EXECUTE ON FUNCTION sample() FROM PUBLIC');
            }
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $site->login($this->password);
            $api = fn($operation,$args=[],$code=200)=>json_decode($site->request('?route=databaseApi',
                compact('operation')+['connection'=>'env-0']+$args,$code),true,flags:JSON_THROW_ON_ERROR);
            $api('backupPolicy',['minutes'=>'60','keep'=>'3','days'=>'30','restore'=>'1','revision'=>'']);
            $this->env['FM_DATABASES'] = json_encode([$profile]);
            self::assertStringContainsString('Saved backup',$this->tick());
            $saved = $api('backupCatalog')['archives'][0];
            self::assertTrue($saved['scheduled']);
            $archive = $saved['id'];
            $db->exec('INSERT INTO example VALUES (2)');
            $review = $api('prepareRecovery',compact('archive'));
            self::assertSame(1,$review['count']);
            self::assertContains('parent_fk',array_column($review['dependencies'],'name'));
            if ($pg) {
                self::assertStringContainsString('TO PUBLIC;',implode(' ',$review['accessPlan']));
                self::assertContains('view',array_column($review['dependencies'],'kind'));
            }
            $dest = $review['destination'];
            $args = ['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>$dest];
            self::assertSame('verified',$api('restoreRecovery',$args)['status']);
            $api('restoreRecovery',$args,409);
            $driver = $pg?'pgsql':'mysql';
            $copy = new PDO("$driver:host=127.0.0.1;port=$port;dbname=$dest",'restore_user','fixture-pass');
            if ($pg) $copy->exec('SET search_path TO '.$profile['namespace']);
            self::assertSame(1,(int)$copy->query('SELECT COUNT(*) FROM example')->fetchColumn());
            $copy->beginTransaction();
            $copy->exec('INSERT INTO related_item VALUES (1,1)');
            $copy->exec('DELETE FROM example WHERE id=1');
            self::assertSame(0,(int)$copy->query('SELECT count(*) FROM related_item')->fetchColumn());
            $copy->rollBack();
            self::assertSame(2,(int)$db->query('SELECT COUNT(*) FROM example')->fetchColumn());
            if ($pg || $engine==='mariadb') self::assertSame(14,(int)$copy->query($pg?"SELECT nextval('ticket')":'SELECT NEXT VALUE FOR ticket')->fetchColumn());
            if ($pg && getenv('FM_TEST_RECOVERY_ACCESS')==='1') {
                $ns = $profile['namespace'];
                $expected = [
                    "ALTER SCHEMA $ns OWNER TO \"fm_fixture\";",
                    "ALTER SEQUENCE $ns.ticket OWNER TO \"fm_fixture\";",
                    "ALTER TABLE $ns.example OWNER TO \"fm_fixture\";",
                    "ALTER TABLE $ns.related_item OWNER TO \"fm_fixture\";",
                    "ALTER VIEW $ns.related OWNER TO \"fm_fixture\";",
                    "ALTER FUNCTION $ns.sample() OWNER TO \"fm_fixture\";",
                    "REVOKE ALL ON FUNCTION $ns.sample() FROM PUBLIC;",
                    "GRANT SELECT ON TABLE $ns.example TO PUBLIC;",
                    "GRANT UPDATE (id) ON TABLE $ns.example TO PUBLIC;",
                ];
                self::assertEqualsCanonicalizing($expected,$review['accessPlan']);
                $admin = new PDO("pgsql:host=127.0.0.1;port=$port;dbname=$dest",$profile['user'],$profile['password']);
                $admin->beginTransaction();
                foreach ($review['accessPlan'] as $statement) $admin->exec($statement);
                self::assertSame('fm_fixture',$admin->query("SELECT tableowner FROM pg_tables WHERE schemaname='$ns' AND tablename='example'")->fetchColumn());
                self::assertTrue($admin->query("SELECT has_table_privilege('restore_user','$ns.example','SELECT')")->fetchColumn());
                self::assertTrue($admin->query("SELECT has_column_privilege('restore_user','$ns.example','id','UPDATE')")->fetchColumn());
                self::assertFalse($admin->query("SELECT has_function_privilege('restore_user','$ns.sample()','EXECUTE')")->fetchColumn());
                $admin->rollBack();
            }
        } finally {
            if ($pg) $cleanup('','');
            else $db->exec("DROP DATABASE $name");
        }
    }
}
