<?php
declare(strict_types=1);

use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use Tests\SiteTest;

final class StorageManagementTest extends SiteTest
{
    private const URL = '?route=settings&section=storage&database=';

    public function testMissingMarkerCannotReactivateAStaleFileAccount(): void
    {
        $dir = $this->env['FM_STATE'];
        $this->signedIn()->request(self::URL . 'users');
        $users = new PDO('sqlite:' . $dir . '/users.sqlite');
        $users->prepare('INSERT INTO accounts(id,email,password_hash,backup_codes) VALUES(1,?,?,?)')
            ->execute([self::EMAIL, $this->env['FM_PASSWORD_HASH'], '[]']);
        file_put_contents($dir . '/account.json', json_encode(['email'=>self::EMAIL,
            'hash'=>password_hash('stale-password-example', PASSWORD_DEFAULT)]));
        foreach (['0','1'] as $sqlite) {
            $site = $this->server(['FM_STATE'=>$dir,'FM_ROOT'=>$this->workspace,'FM_SQLITE'=>$sqlite], hosting:true);
            $site->request('?route=login', status:503);
            self::assertFileDoesNotExist($dir . '/storage-mode');
            self::assertSame([], glob($dir . '/setup-code-*.txt'));
        }
    }

    public function testLegacyAccountKeepsFileSettingsWithoutImportingCredentials(): void
    {
        $dir = $this->home . '/state';
        mkdir($dir,0700);
        $account = json_encode(['email'=>self::EMAIL, 'hash'=>$this->env['FM_PASSWORD_HASH']],JSON_THROW_ON_ERROR);
        file_put_contents($dir . '/account.json',$account);
        chmod($dir . '/account.json',0600);
        $options = ['FM_STATE'=>$dir, 'FM_ROOT'=>$this->workspace];
        $site = $this->server($options, hosting:true);
        $site->login($this->password);
        self::assertSame('files',file_get_contents($dir . '/storage-mode'));
        $site->request(self::URL . 'system', ['action'=>'timezone','timezone'=>'Europe/Paris']);
        self::assertSame('files', file_get_contents($dir . '/storage-mode'));
        self::assertSame('Europe/Paris',json_decode(file_get_contents($dir . '/settings.json'),true)['timezone']);
        self::assertSame(0600,fileperms($dir . '/settings.json') & 0777);
        self::assertSame($account,file_get_contents($dir . '/account.json'));
        $site->request(self::URL . 'users');
        self::assertSame(0,(new PDO('sqlite:' . $dir . '/users.sqlite'))->query('SELECT count(*) FROM accounts')->fetchColumn());
        $this->server(['FM_SQLITE'=>'0'] + $options,hosting:true)->login($this->password);
        rename($dir . '/account.json',$dir . '/missing-account');
        $site->request('?route=login',status:503);
        self::assertSame([], glob($dir . '/setup-code-*.txt'));
    }

    public function testApplicationSettingsAreValidatedAndRespectServerOverrides(): void
    {
        $url = '?route=settings&section=storage';
        $site = $this->signedIn();
        $site->request($url, ['action'=>'timezone','timezone'=>'../invalid'], 400);
        $site->request($url, ['action'=>'timezone','timezone'=>'Europe/Paris']);
        $db = new PDO('sqlite:' . $this->home . '/state/system.sqlite');
        $sql = "SELECT value FROM settings WHERE name='config.settings'";
        self::assertSame(['timezone'=>'Europe/Paris'],json_decode($db->query($sql)->fetchColumn(),true));
        self::assertFileDoesNotExist($this->home . '/state/settings.json');
        self::assertStringContainsString('data-server-zone="Europe/Paris"', $site->request('?route=server'));
        $override = $this->server(['FM_TIMEZONE'=>'UTC']);
        $override->login($this->password);
        self::assertStringContainsString('data-server-zone="UTC"', $override->request('?route=server'));
        $override->request($url, ['action'=>'timezone','timezone'=>'Asia/Kolkata'], 403);
        $site->csrf = 'bad';
        $site->request($url, ['action'=>'timezone','timezone'=>'UTC'], 403);
        self::assertSame(['timezone'=>'Europe/Paris'],json_decode($db->query($sql)->fetchColumn(),true));
    }

    public function testFileSetupRejectsPublicAndLinkedStateBeforeWriting(): void
    {
        $this->unpack('manager/');
        symlink($this->root, $this->home . '/alias');
        foreach ([$this->root, $this->home . '/alias', $this->workspace] as $root) {
            $dir = $root . '/private/state';
            $client = $this->server(['FM_SQLITE'=>'0','FM_STATE'=>$dir,'FM_FORM_ROOT'=>$this->workspace],
                hosting:true,prefix:'manager/');
            $client->request('?route=login',status:503);
            self::assertDirectoryDoesNotExist($dir);
        }
        $dir = $this->home . '/state';
        mkdir($dir,0700);
        file_put_contents($this->root . '/public.json','{}');
        symlink($this->root . '/public.json', $dir . '/account.json');
        $this->server(['FM_SQLITE'=>'0','FM_STATE'=>$dir], hosting:true, prefix:'manager/')->request('?route=login',status:503);
        self::assertSame([],glob($dir . '/setup-code-*.txt'));
    }

    public function testPrivateStoresAndSnapshotsNeverImportTheCombinedDatabase(): void
    {
        $dir = $this->home . '/state';
        mkdir($dir,0700);
        $legacy = $dir . '/database.sqlite';
        file_put_contents($legacy, 'legacy data');
        $client = $this->signedIn();
        $client->request('?route=activity',['action'=>'bookmark','id'=>'scratch']);
        $client->request('?route=activity',['action'=>'preference','id'=>'theme','value'=>'monokai']);
        $system = new PDO('sqlite:' . $dir . '/system.sqlite');
        $users = new PDO('sqlite:' . $dir . '/users.sqlite');
        self::assertSame(0,$system->query("SELECT count(*) FROM sqlite_master WHERE name IN ('bookmarks','history','recent_files')")->fetchColumn());
        self::assertSame(0,$users->query("SELECT count(*) FROM sqlite_master WHERE name IN ('activity_logs','sessions')")->fetchColumn());
        self::assertSame('scratch',$users->query('SELECT path FROM bookmarks')->fetchColumn());
        self::assertSame('monokai',$users->query("SELECT value FROM settings WHERE name='editor.theme'")->fetchColumn());
        self::assertSame(1,$system->query('SELECT count(*) FROM sessions')->fetchColumn());
        foreach (['system','users'] as $role) {
            $url = self::URL . $role;
            $info = json_decode($client->request($url),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame($role . '.sqlite',$info['file']);
            self::assertGreaterThan(0,$info['bytes']);
            self::assertNotEmpty($info['groups']);
            self::assertGreaterThan(0,array_sum(array_column($info['groups'],'bytes')));
            foreach (['check','compact','backup'] as $action) $client->request($url,compact('action'));
            $copies = glob($dir . '/backup-' . $role . '-*.sqlite');
            self::assertCount(1,$copies);
            self::assertSame(0600,fileperms($copies[0]) & 0777);
            self::assertSame('ok',(new PDO('sqlite:' . $copies[0]))->query('PRAGMA integrity_check')->fetchColumn());
        }
        self::assertSame('legacy data',file_get_contents($legacy));
        $client->request(self::URL . '../users',null,400);
        $client->request(self::URL . 'users',['action'=>'drop'],400);
        $client->csrf = 'bad';
        $client->request(self::URL . 'system',['action'=>'backup'],403);
        self::assertCount(2,glob($dir . '/backup-*.sqlite'));
    }

    public function testUserStoreFailureDoesNotDisableSessionRevocation(): void
    {
        $dir = $this->home . '/state';
        mkdir($dir,0700);
        file_put_contents($dir . '/users.sqlite', 'invalid database');
        chmod($dir . '/users.sqlite',0600);
        $client = $this->signedIn();
        $client->request(self::URL.'users',null,503);
        $client->request(self::URL.'system');
        $page = $client->request('?route=server&view=bookmarks');
        self::assertStringContainsString('id="shortcutNotice"', $page);
        self::assertStringContainsString('data-system-view="sessions"', $page);
        $system = new PDO('sqlite:' . $dir . '/system.sqlite');
        self::assertSame(1, $system->exec('DELETE FROM sessions'));
        $client->request(self::URL.'system',null,302);
        self::assertSame('invalid database',file_get_contents($dir . '/users.sqlite'));
    }

    public function testCliSnapshotSelectsOnlyTheRequestedDatabase(): void
    {
        $client = $this->signedIn();
        $client->request('?route=activity',['action'=>'bookmark','id'=>'scratch']);
        foreach (['check','backup'] as $command) {
            $proc = proc_open([PHP_BINARY,$this->root . '/index.php',$command,'users'], [1=>['pipe','w']], $pipes, null, $this->env + getenv());
            $result = trim(stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            self::assertSame(0,proc_close($proc));
            if ($command === 'check') self::assertSame('ok',$result);
        }
        self::assertStringStartsWith('backup-users-',basename($result));
        $snapshot = new PDO('sqlite:' . $result);
        self::assertSame('scratch',$snapshot->query('SELECT path FROM bookmarks')->fetchColumn());
        self::assertSame(0,$snapshot->query("SELECT count(*) FROM sqlite_master WHERE name='sessions'")->fetchColumn());
    }

    public function testReadonlyProjectCannotRunMaintenance(): void
    {
        $client = $this->server(['FM_PROJECTS'=>json_encode(['Preview'=>['root'=>$this->workspace,'mode'=>'readonly']],JSON_THROW_ON_ERROR)]);
        $client->signIn($this->password);
        $html = $client->request('?project=preview');
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$html,$matches);
        $client->csrf = $matches[1];
        $url = self::URL . 'system&project=preview';
        self::assertFalse(json_decode($client->request($url),true,flags:JSON_THROW_ON_ERROR)['writable']);
        foreach (['retention','backup','compact','cleanup'] as $action) $client->request($url,compact('action'),403);
        self::assertSame([],glob($this->home . '/state/backup-*.sqlite'));
    }

    public function testPoliciesSeparateLogCategoriesAndPreserveBookmarks(): void
    {
        $client = $this->signedIn();
        $db = new PDO('sqlite:' . $this->home . '/state/system.sqlite');
        $old = time()-10*86400;
        foreach (['open'=>200,'login'=>401,'download'=>404] as $event=>$code) {
            $db->prepare("INSERT INTO activity_logs(scope,at,action,path,target,status,ip,detail) VALUES('test',?,?,'','',?,'','')")->execute([$old,$event,$code]);
        }
        $policy = ['action'=>'retention','retention'=>'2','errorDays'=>'7','loginDays'=>'90'];
        $client->request(self::URL.'system',['errorDays'=>'0']+$policy,400);
        $client->request(self::URL.'system',$policy);
        $client->request(self::URL.'system',['action'=>'cleanup']);
        self::assertSame(['login'],$db->query("SELECT action FROM activity_logs WHERE scope='test'")->fetchAll(PDO::FETCH_COLUMN));
        $users = new PDO('sqlite:' . $this->home . '/state/users.sqlite');
        foreach (['recent_files','bookmarks'] as $table) $users->exec("INSERT INTO $table VALUES('scope','test',$old)");
        $client->request(self::URL.'users',['action'=>'retention','recentDays'=>7]);
        $info = json_decode($client->request(self::URL.'users',['action'=>'cleanup']),true,flags:JSON_THROW_ON_ERROR);
        self::assertGreaterThan(0,$info['last']);
        self::assertSame(0,$users->query('SELECT count(*) FROM recent_files')->fetchColumn());
        self::assertSame(1,$users->query('SELECT count(*) FROM bookmarks')->fetchColumn());
    }

    public function testMailMaintenanceIsSiteScopedAndPreservesPendingWork(): void
    {
        $client = $this->server(['FM_FORM_ROOT'=>$this->workspace]);
        $client->login($this->password);
        $url = self::URL . 'mail&folder=scratch';
        $site = realpath($this->workspace . '/scratch');
        $dir = FormStorage::directory($site,realpath($this->workspace));
        $client->request($url,null,404);
        self::assertDirectoryDoesNotExist($dir);
        $client->request(self::URL.'mail&folder=../',null,400);
        $db = SiteDatabase::open($dir);
        $entries = new FormEntries($dir);
        $ids = [];
        foreach (range(1,5) as $index) {
            $id = '1700000000-' . str_repeat((string)$index,24);
            $entries->add($id . ($index === 5 ? '' : '-read'),['answers'=>[]]);
            $ids[$index] = $id;
        }
        $db->put('intake',$ids[2],['to'=>'owner@example.invalid']);
        $db->put('mail_threads',$ids[3],['draft'=>'Keep']);
        foreach (['captured','accepted','uncertain','queued'] as $state) {
            $db->put('mail_jobs',$state,['state'=>$state,'submission'=>$ids[4],'created'=>time()-10*86400,'next'=>0]);
            $db->put('mail_content',$state,['text'=>'private content']);
        }
        $db->put('subscription_links','expired',['kind'=>'verify','expires'=>time()-1]);
        $db->put('subscription_links','keep',['kind'=>'unsubscribe','expires'=>0]);
        $db->put('suppressions','keep',['status'=>'blocked']);
        $client->request($url,['action'=>'cleanup']);
        self::assertSame(5,$entries->total(false));
        self::assertFalse($db->has('mail_content','captured'));
        self::assertTrue($db->has('mail_content','accepted'));
        self::assertFalse($db->has('subscription_links','expired'));
        self::assertTrue($db->has('subscription_links','keep'));
        $client->request($url,['action'=>'retention','retention'=>7,'captureDays'=>2,'submissionDays'=>30]);
        $client->request($url,['action'=>'cleanup']);
        self::assertSame(4,$entries->total(false));
        self::assertNull($entries->read($ids[1].'-read'));
        self::assertTrue($db->has('suppressions','keep'));
        self::assertFalse($db->has('mail_jobs','accepted'));
        self::assertTrue($db->has('mail_jobs','queued'));
        self::assertTrue($db->has('mail_jobs','uncertain'));
        $client->request($url,['action'=>'backup']);
        self::assertCount(1,glob($dir.'/backup-mail-*.sqlite'));
        $client->request($url,['action'=>'compact']);
        $client->request($url,['action'=>'check']);
    }
}
