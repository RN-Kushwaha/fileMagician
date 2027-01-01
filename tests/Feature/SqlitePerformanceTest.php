<?php
declare(strict_types=1);

use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\UserDatabase;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\Services\Threads;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\SiteTest;

final class SqlitePerformanceTest extends SiteTest
{
    private function measure(string $name, callable $operation): void
    {
        $operation();
        $times = [];
        for ($i = 0; $i < 5; ++$i) {
            $start = hrtime(true);
            $operation();
            $times[] = (hrtime(true)-$start)/1e6;
        }
        sort($times);
        if (getenv('FM_BENCHMARK')) printf("%s median %.3f ms\n",$name,$times[2]);
    }

    #[RunInSeparateProcess]
    public function testScopedTimeIndexesAndPaging(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
        putenv('FM_ROOT=' . $this->workspace);
        putenv('FM_STATE=' . $this->env['FM_STATE']);
        putenv('FM_SQLITE=1');
        $db = Database::open();
        $users = new UserDatabase('root');
        foreach ([$db,$users] as $store) {
            $file = $store->run('PRAGMA database_list')->fetch()['file'];
            self::assertSame(realpath($this->env['FM_STATE']).'/'.$store::FILE,$file);
        }
        $db->run("WITH RECURSIVE records(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM records WHERE n<50000)
            INSERT INTO activity_logs(scope,at,action,path,target,status,ip,detail)
            SELECT 'root',n/5,'open','scratch/page-'||n||'.html','',200,'127.0.0.1','' FROM records");
        $users->run("WITH RECURSIVE records(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM records WHERE n<4000)
            INSERT INTO history(scope,id,path,action,at) SELECT 'root',printf('%06d',n),'scratch/page-'||n||'.html','save',n/5 FROM records");
        foreach ([
            [$db,'activity_logs','activity_time',45000,'action,path,target,at,status,ip,detail'],
            [$users,'history','history_time',3500,'id,path,at,action'],
            [$users,'file_versions','history_lookup',3500,'id,path,at,action'],
        ] as [$store,$table,$index,$offset,$columns]) {
            $sql = "SELECT $columns FROM $table WHERE scope=? ORDER BY at DESC,id DESC LIMIT 31 OFFSET ?";
            $plan = implode(' ',array_column($store->run('EXPLAIN QUERY PLAN '.$sql,['root',0])->fetchAll(),'detail'));
            self::assertStringContainsString($index, $plan);
            self::assertStringNotContainsString('TEMP B-TREE', $plan);
            foreach ([0,$offset] as $skip) {
                $read = fn()=>$store->run($sql,['root',$skip])->fetchAll();
                self::assertCount(31, $read());
                $this->measure("$table offset $skip", $read);
            }
        }
        // Compare equal insert batches without changing the number of retained rows.
        $insert = function () use ($db) {
            $db->transaction(function () use ($db) {
                $db->run("WITH RECURSIVE records(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM records WHERE n<500)
                    INSERT INTO activity_logs(scope,at,action,path,target,status,ip,detail)
                    SELECT 'other',n,'open','scratch','','200','','' FROM records");
                $db->run("DELETE FROM activity_logs WHERE scope='other'");
            });
        };
        $this->measure('Activity write and delete 500 indexed', $insert);
        $db->run('DROP INDEX activity_time');
        $this->measure('Activity write and delete 500 baseline', $insert);
        self::assertSame(50000, $db->value('SELECT count(*) FROM activity_logs'));
    }

    public function testPagedInboxPreservesFiltersAndStableOrder(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
        $mail = realpath($this->home) . '/mail';
        $db = SiteDatabase::open($mail);
        $id = static fn($i)=>(1700000000+$i).'-'.str_repeat('a',24);
        $db->transaction(function () use ($db,$id) {
            for ($i = 0; $i < 5000; ++$i) {
                $data = ['form'=>'contact','received'=>'2026-01-01','answers'=>[
                    ['name'=>'message','value'=>str_repeat('m',2048)],['name'=>'name','value'=>"Sender $i"]]];
                $db->run('INSERT INTO entries(id,payload,read) VALUES(?,?,?)',[$id($i),json_encode($data),0]);
            }
        });
        $threads = new Threads($mail);
        $this->measure('Inbox offset 4900',fn()=>$threads->list('inbox','',4900));
        $this->measure('Inbox sender',fn()=>$threads->list('inbox','',0,'sender'));
        $db->run('UPDATE entries SET read=1 WHERE id=?',[$id(4999)]);
        $db->put('mail_threads',$id(4998),['folder'=>'archive','starred'=>true,'draft'=>'send later']);
        $page = $threads->list('inbox','',4974);
        self::assertFalse($page['more']);
        self::assertSame(array_map($id,range(24,0)), array_column($page['items'],'id'));
        self::assertTrue($threads->list('inbox','',4973)['more']);
        self::assertSame($id(4997), $threads->list('unread','',0)['items'][0]['id']);
        self::assertSame($id(25), $threads->list('inbox','',25,'sender','asc')['items'][0]['id']);
        self::assertSame($id(4999), $threads->list('inbox','Sender 4999',0)['items'][0]['id']);
        foreach (['starred','archive','drafts'] as $folder) {
            self::assertSame([$id(4998)], array_column($threads->list($folder,'',0)['items'],'id'));
        }
    }
}
