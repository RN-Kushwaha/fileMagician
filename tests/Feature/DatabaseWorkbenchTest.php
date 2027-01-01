<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;
use Tests\DatabaseFixture;

require_once __DIR__ . '/../Support/DatabaseFixture.php';

final class DatabaseWorkbenchTest extends SiteTest
{
    use DatabaseFixture;

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testLibraryAndActivity(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $table = "sales_$suffix";
        try {
            $db->exec("CREATE TABLE $table(id INT PRIMARY KEY, name VARCHAR(70))");
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile,['name'=>'Other']+$profile])]);
            $site->login($this->password);
            $api = fn($operation,$fields=[],$status=200) => json_decode($site->request('?route=databaseApi',
                $fields+compact('operation')+['connection'=>'env-0'],$status),true,32,JSON_THROW_ON_ERROR);
            $snapshot = $api('activity');
            self::assertArrayHasKey('Sample (ms)',$snapshot['metrics']);
            self::assertIsArray($snapshot['locks']);
            self::assertIsArray($snapshot['sessions']);
            if ($engine==='pgsql') {
                $db->beginTransaction();
                try {
                    $db->query("SELECT 'private-session-value' FROM $table FOR UPDATE")->closeCursor();
                    $snapshot = $api('activity');
                    self::assertContains($table,array_column($snapshot['locks'],'object'));
                    self::assertContains('SELECT',array_column($snapshot['sessions'],'operation'));
                    self::assertStringNotContainsString('private-session-value',json_encode($snapshot));
                } finally { $db->rollBack(); }
            }
            if (in_array($engine,['mariadb','mysql'],true) && class_exists(mysqli::class) && getenv('FM_TEST_DATABASE_ADMIN')==='1') {
                $waiting = new mysqli($profile['host'],$profile['user'],$profile['password'],$profile['schema'],(int)$profile['port']);
                $waiting->query('SET SESSION innodb_lock_wait_timeout=8');
                $db->exec("INSERT INTO $table VALUES(1,'test')");
                $db->beginTransaction();
                try {
                    $db->query("SELECT id FROM $table WHERE id=1 FOR UPDATE")->closeCursor();
                    $waiting->query("SELECT 'private-session-value' FROM $table WHERE id=1 FOR UPDATE",MYSQLI_ASYNC);
                    $deadline = microtime(true)+3;
                    do {
                        usleep(100000);
                        $snapshot = $api('activity');
                        $waits = array_filter($snapshot['locks'],fn($row)=>
                            (int)$row['id']===$waiting->thread_id && $row['mode']==='Row wait');
                    } while (!$waits && microtime(true)<$deadline);
                    self::assertNotEmpty($waits);
                    self::assertContains('SELECT',array_column($snapshot['sessions'],'operation'));
                    self::assertStringNotContainsString('private-session-value',json_encode($snapshot));
                } finally {
                    $db->rollBack();
                    $waiting->close();
                }
            }
            self::assertFalse($api('access',compact('table'))['editable']);
            $api('accessPreview',['manageAccess'=>'1','action'=>'createRole','name'=>'bad'],403);
            $api('accessApply',['action'=>'grant'],403);
            $sql = "SELECT id,name FROM $table WHERE name='private-test-string'";
            $entry = $api('saveQuery',compact('sql')+['name'=>'Customers','dashboard'=>'Sales','group'=>'name'])['entry'];
            self::assertSame([$entry],$api('library')['entries']);
            self::assertSame([],$api('library',['connection'=>'env-1'])['entries']);
            self::assertStringNotContainsString('private-test-string',file_get_contents($this->env['FM_STATE'].'/database-queries.enc'));
            $api('saveQuery',['sql'=>"DELETE FROM $table WHERE id=1"]+$entry,400);
            $api('saveQuery',['chart'=>'untrusted']+$entry,400);
            $new = $api('saveQuery',['name'=>'Changed']+$entry)['entry'];
            $api('deleteQuery',$entry,409);
            $api('deleteQuery',$new);
            self::assertSame([],$api('library')['entries']);
        } finally { $cleanup("unused_$suffix",$table); }
    }

    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testReviewedAccess(string $engine): void
    {
        if (getenv('FM_TEST_DATABASE_ADMIN')!=='1') self::markTestSkipped('Requires isolated servers with account administration grants.');
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $table = "sales_$suffix";
        $role = "report_$suffix";
        $user = "reader_$suffix";
        $host = 'localhost';
        $pg = $engine==='pgsql';
        $roleName = $engine==='mysql' ? "'$role'@'%'" : $role;
        $userName = $pg ? $user : "'$user'@'$host'";
        $created = [];
        try {
            $db->exec("CREATE TABLE $table(id INT PRIMARY KEY)");
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile+['manageAccess'=>true,'unlockLogins'=>[$pg?$user:"$user@$host"]]])]);
            $site->login($this->password);
            $api = fn($operation,$fields=[],$status=200) => json_decode($site->request('?route=databaseApi',
                ['operation'=>$operation,'table'=>$table]+['connection'=>'env-0']+$fields,$status),true,32,JSON_THROW_ON_ERROR);
            $apply = static function ($action,$fields) use ($api) {
                $args = compact('action')+$fields;
                $preview = $api('accessPreview',$args);
                if (isset($fields['password'])) self::assertStringNotContainsString($fields['password'],json_encode($preview));
                $api('accessApply',$args+['preview'=>'invalid'],409);
                self::assertTrue($api('accessApply',$args+['preview'=>$preview['token']])['applied']);
            };
            self::assertTrue($api('access')['editable']);
            $api('accessPreview',['action'=>'createRole','name'=>'invalid;'],400);
            $apply('createRole',['name'=>$role]);
            $created[] = "DROP ROLE $roleName";
            $apply('createUser',['name'=>$user,'host'=>$host,'password'=>bin2hex(random_bytes(16)).'!W3']);
            $created[] = "DROP USER $userName";
            $accounts = array_column($api('access')['accounts'],'id','name');
            $grant = ['account'=>$accounts[$role],'rights'=>'["SELECT"]'];
            $api('accessPreview',['rights'=>'["ALL"]']+$grant,400);
            $apply('grant',$grant);
            self::assertStringContainsString($role,json_encode($api('access')['grants']));
            $membership = ['account'=>$accounts[$user],'role'=>$accounts[$role]];
            $apply('assign',$membership);
            self::assertStringContainsString($user,json_encode($api('access')['memberships']));
            self::assertStringContainsString($role,json_encode($api('access')['inherited']));
            $nested = "nested_$suffix";
            $nestedRole = $engine==='mysql' ? "'$nested'@'%'" : $nested;
            $db->exec("CREATE ROLE $nestedRole");
            $created[] = "DROP ROLE $nestedRole";
            $db->exec("GRANT $nestedRole TO $roleName");
            $target = $pg ? $profile['namespace'].".".$table : $profile['schema'].".".$table;
            $db->exec("GRANT SELECT ON $target TO $nestedRole");
            $inherited = $api('access')['inherited'];
            self::assertNotEmpty(array_filter($inherited,fn($grant)=>str_contains($grant['account'],$user)
                && str_contains($grant['via_role'],$nested) && str_contains($grant['via_role'],$role)));
            $db->exec("REVOKE SELECT ON $target FROM $nestedRole");
            $db->exec("REVOKE $nestedRole FROM $roleName");
            $apply('unassign',$membership);
            $apply('revoke',$grant);
            $apply('rotate',['account'=>$accounts[$user],'password'=>bin2hex(random_bytes(16)).'!W4']);
            $apply('lock',['account'=>$accounts[$user]]);
            $locked = array_column($api('access')['accounts'],null,'name');
            self::assertSame('Locked login',$locked[$user]['kind']);
            $api('accessPreview',['action'=>'unlock','account'=>$locked[$role]['id']],400);
            $apply('unlock',['account'=>$locked[$user]['id']]);
            self::assertSame('Login',array_column($api('access')['accounts'],'kind','name')[$user]);
        } finally {
            $cleanup("unused_$suffix",$table);
            foreach (array_reverse($created) as $drop) $db->exec($drop);
        }
    }
}
