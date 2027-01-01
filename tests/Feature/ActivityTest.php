<?php
declare(strict_types=1);

use Tests\Client;
use Tests\SiteTest;

final class ActivityTest extends SiteTest
{
    public function testWorkspaceConfiguredInPrivateFile(): void
    {
        mkdir($this->home . '/state', 0700);
        file_put_contents($this->home . '/state/workspace.txt', $this->workspace);
        $client = $this->server(['FM_ROOT'=>'']);
        $client->login($this->password);
        $client->files('create_node', ['id'=>'scratch', 'type'=>'file', 'text'=>'configured.txt']);
        self::assertFileExists($this->workspace . '/scratch/configured.txt');
    }

    private function sqlite(): PDO
    {
        return new PDO('sqlite:' . $this->home . '/state/system.sqlite');
    }

    private function read(Client $client, string $section, array $args = []): array
    {
        return json_decode($client->request('?route=activity&' . http_build_query(['section'=>$section]+$args)),
            true, flags: JSON_THROW_ON_ERROR);
    }

    private function requireDriver(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
    }

    public function testPortableSetupAndRecovery(): void
    {
        $this->unpack('manager/');
        $client = $this->server(['FM_SQLITE'=>'0'], hosting:true, prefix:'manager/');
        $form = $client->request('?route=login');
        preg_match('/name="token" value="([a-f0-9]+)"/', $form, $matches);
        $state = glob($this->home . '/filemagician-*/state')[0];
        $client->request('?route=login', ['create'=>1, 'token'=>$matches[1], 'code'=>file_get_contents(glob($state . '/setup-code-*.txt')[0]),
            'email'=>self::EMAIL, 'password'=>$this->password, 'confirm'=>$this->password], 201);
        $page = $client->login($this->password);
        self::assertStringNotContainsString('id="activity"', $page);
        self::assertStringNotContainsString('data-profile-view', $page);
        $history = $client->request('?route=server&view=history');
        self::assertStringContainsString('data-system-view="history"', $history);
        self::assertStringNotContainsString('data-system-view="sessions"', $history);
        self::assertSame([], json_decode($client->request('?route=activity'), true)['rows']);
        $client->request('?route=activity&section=activity', status:503);
        $client->request('?route=activity', ['action'=>'preference','id'=>'theme','value'=>'auto'], 503);
        $client->files('create_node', ['id'=>'/','type'=>'file','text'=>'notes.txt']);
        $client->files('save_content', ['id'=>'notes.txt', 'content'=>base64_encode('saved'), 'revision'=>hash('sha256','')]);
        $deleted = $client->files('delete_node', ['id'=>'notes.txt']);
        self::assertFileDoesNotExist($state . '/system.sqlite');
        self::assertFileExists($state . '/account.json');
        self::assertCount(2, glob($state . '/history-*/*/info.json'));
        $history = $this->read($client, 'history')['rows'];
        self::assertCount(2, $history);
        self::assertSame($deleted['recovery'], $this->read($client,'trash')['rows'][0]['id']);
        if (!extension_loaded('pdo_sqlite')) return;
        $site = $this->server(hosting:true, prefix:'manager/');
        $site->login($this->password);
        self::assertSame($history, $this->read($site,'history')['rows']);
        self::assertCount(1, $this->read($site,'versions')['rows']);
        self::assertSame($deleted['recovery'], $this->read($site,'trash')['rows'][0]['id']);
        $site->request('?route=activity', ['action'=>'restore','id'=>$deleted['recovery']]);
        self::assertSame('saved', file_get_contents($this->root . '/notes.txt'));
        $client->files('delete_node', ['id'=>'notes.txt']);
        self::assertCount(1, $this->read($site,'trash')['rows']);
        $new = bin2hex(random_bytes(12));
        $site->request('?route=activity', ['action'=>'account','current'=>$this->password,'email'=>self::EMAIL,
            'password'=>$new, 'confirm'=>$new]);
        $client->request(status:302);
        $client->login($new);
    }

    public function testFileHistoryWithoutSqlite(): void
    {
        $site = $this->server(['FM_SQLITE'=>'0']);
        $site->request('?route=activity&section=history', status:302);
        $site->login($this->password);
        $path = 'scratch/draft.txt';
        file_put_contents($this->workspace . '/' . $path, 'old');
        $site->files('save_content', ['id'=>$path, 'content'=>base64_encode('new'), 'revision'=>hash('sha256','old')]);
        $id = $this->read($site,'versions',['q'=>'DRAFT'])['rows'][0]['id'];
        $copy = $this->read($site,'compare',compact('id'));
        self::assertSame('old', $copy['previous']);
        self::assertSame('new', $copy['current']);
        $site->request('?route=activity', ['action'=>'restore','id'=>$id],409);
        $site->request('?route=activity', ['action'=>'restore','id'=>$id,'name'=>'copy.txt']);
        self::assertSame('old', file_get_contents($this->workspace . '/scratch/copy.txt'));
        self::assertSame([], $this->read($site,'versions')['rows']);
        $trash = $site->files('delete_node', ['id'=>$path])['recovery'];
        $csrf = $site->csrf;
        $site->csrf = '';
        $site->request('?route=activity', ['action'=>'purge','id'=>$trash],403);
        $site->csrf = $csrf;
        $site->request('?route=activity', ['action'=>'restore','id'=>$trash]);
        self::assertSame('new', file_get_contents($this->workspace . '/' . $path));
        for ($i=0; $i<31; ++$i) {
            $name = "scratch/chapter$i.txt";
            touch($this->workspace . '/' . $name);
            $site->files('delete_node',['id'=>$name]);
        }
        $first = $this->read($site,'history');
        self::assertCount(30, $first['rows']);
        self::assertTrue($first['more']);
        $last = $this->read($site,'trash',['page'=>1]);
        self::assertCount(1, $last['rows']);
        self::assertFalse($last['more']);
        self::assertNotContains($last['rows'][0]['id'], array_column($first['rows'],'id'));
        $sorted = ['sort'=>'path','direction'=>'asc'];
        self::assertSame('scratch/chapter0.txt', $this->read($site,'trash',$sorted)['rows'][0]['path']);
        self::assertSame('scratch/chapter9.txt', $this->read($site,'trash',$sorted+['page'=>1])['rows'][0]['path']);
        $match = $this->read($site,'history',['q'=>'chapter2.txt'])['rows'][0];
        self::assertSame('delete', $match['action']);
        self::assertSame([], $this->read($site,'trash',['until'=>$match['at'],'q'=>'chapter2.txt'])['rows']);
        self::assertSame([$match], $this->read($site,'trash',['from'=>$match['at'],'q'=>'chapter2.txt'])['rows']);
        $site->request('?route=activity', ['action'=>'purge','id'=>$match['id']]);
        self::assertSame([], $this->read($site,'history',['q'=>'chapter2.txt'])['rows']);
        self::assertFileDoesNotExist($this->home . '/state/system.sqlite');
    }

    public function testRecentImageEditsWithoutSqlite(): void
    {
        $site = $this->server(['FM_SQLITE'=>'0']);
        $site->login($this->password);
        $png = file_get_contents(self::PROJECT . '/public/images/logo.png');
        $save = function (int $number) use ($site, $png): void {
            $id = "scratch/image-$number.png";
            file_put_contents($this->workspace . '/' . $id, $png);
            $site->files('save_image', ['id'=>$id, 'img'=>'data:image/png;base64,' . base64_encode($png),
                'revision'=>hash('sha256', $png)]);
        };
        for ($index = 0; $index < 11; $index++) $save($index);
        $save(5);
        $rows = $this->read($site, 'changes')['rows'];
        self::assertSame(array_map(static fn(int $number): string => "scratch/image-$number.png",
            [5, 10, 9, 8, 7, 6, 4, 3, 2, 1]), array_column($rows, 'path'));
        self::assertSame([$rows[0]], $this->read($site, 'changes', ['q'=>'IMAGE-5'])['rows']);
    }

    public function testDamagedDatabaseLeavesCoreOperationsAvailable(): void
    {
        $this->requireDriver();
        $state = $this->home . '/state';
        mkdir($state,0700);
        $contents = str_repeat('damaged database', 100);
        file_put_contents($state . '/system.sqlite', $contents);
        $client = $this->server();
        $client->login($this->password);
        $page = $client->request('?route=server&view=bookmarks');
        self::assertStringContainsString('id="shortcutNotice"', $page);
        self::assertStringNotContainsString('data-system-view="sessions"', $page);
        $client->files('create_node',['id'=>'scratch','type'=>'file','text'=>'test.txt']);
        $client->files('delete_node',['id'=>'scratch/test.txt']);
        self::assertSame('scratch/test.txt', $this->read($client,'history')['rows'][0]['path']);
        self::assertSame($contents, file_get_contents($state . '/system.sqlite'));
        $client->request('?route=logout', [], 302);
    }

    public function testPreferencesPagingAndPrivateBackup(): void
    {
        $this->requireDriver();
        $client = $this->signedIn();
        $client->request('?route=activity', ['action'=>'preference','id'=>'theme','value'=>'monokai']);
        $client->request('?route=activity', ['action'=>'preference','id'=>'retention','value'=>'0'], 400);
        self::assertStringContainsString('data-editor-preferences="{&quot;theme&quot;:&quot;monokai&quot;}"', $client->request());
        $db = $this->sqlite();
        $db->exec("INSERT INTO activity_logs(scope,at,action,path,target,status,ip,detail)
            SELECT scope,at,'test',printf('%02d',x),target,status,ip,detail FROM activity_logs CROSS JOIN
            (WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM n WHERE x<31) SELECT x FROM n) LIMIT 31");
        $first = $this->read($client,'activity',['action'=>'test']);
        self::assertTrue($first['more']);
        self::assertCount(30, $first['rows']);
        self::assertCount(1, $this->read($client,'activity',['action'=>'test','page'=>1])['rows']);
        $sorted = ['action'=>'test','sort'=>'path','direction'=>'asc'];
        self::assertSame('01', $this->read($client,'activity',$sorted)['rows'][0]['path']);
        self::assertSame('31', $this->read($client,'activity',$sorted+['page'=>1])['rows'][0]['path']);
        foreach (['check','backup'] as $action) {
            $proc = proc_open([PHP_BINARY, $this->root . '/index.php', $action], [1=>['pipe','w']], $pipes, null, $this->env + getenv());
            $out = trim(stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            self::assertSame(0, proc_close($proc));
            if ($action === 'check') self::assertSame('ok', $out);
        }
        self::assertSame(realpath($this->home . '/state'), realpath(dirname($out)));
        self::assertSame(0, fileperms($out) & 0077);
        $backup = new PDO('sqlite:' . $out);
        self::assertSame('ok', $backup->query('PRAGMA integrity_check')->fetchColumn());
        self::assertSame(31, $backup->query("SELECT count(*) FROM activity_logs WHERE action='test'")->fetchColumn());
    }

    public function testActivitySearchBookmarksAndRecovery(): void
    {
        $this->requireDriver();
        $client = $this->server();
        $client->request('?route=activity',status:302);
        $client->login($this->password);
        $client->request('?route=activity', ['action'=>'bookmark','id'=>'scratch']);
        self::assertSame('scratch', $this->read($client,'bookmarks')['rows'][0]['path']);
        $client->request('?route=activity', ['action'=>'unbookmark','id'=>'scratch']);
        $csrf = $client->csrf;
        $client->csrf = '';
        $client->request('?route=activity', ['action'=>'clearRecent'],403);
        $client->csrf = $csrf;
        $name = 'scratch/example.txt';
        $item = ['id'=>$name];
        $client->files('save_content', $item+['content'=>base64_encode('private body'),'newfile'=>1]);
        $open = $client->files('get_content', $item);
        $client->request('?route=activity', ['action'=>'bookmark']+$item);
        $client->files('save_content', $item+['content'=>base64_encode('new body'),'revision'=>$open['info']['revision']]);
        $versions = $this->read($client,'versions',['q'=>'EXAMPLE']);
        $id = $versions['rows'][0]['id'];
        $comparison = $this->read($client,'compare',compact('id'));
        self::assertSame('private body', $comparison['previous']);
        self::assertSame('new body', $comparison['current']);
        $client->request('?route=activity', ['action'=>'restore','id'=>$id],409);
        $client->request('?route=activity', ['action'=>'restore','id'=>$id,'name'=>'other.txt']);
        self::assertSame('private body', file_get_contents($this->workspace . '/scratch/other.txt'));
        $client->files('rename_node', $item+['text'=>'later.txt']);
        foreach (['recent','bookmarks'] as $section) {
            $row = $this->read($client,$section)['rows'][0];
            self::assertSame('scratch/later.txt', $row['path']);
            self::assertSame(1, $row['starred']);
        }
        $client->request('?route=download&id=scratch/later.txt');
        $deleted = $client->files('delete_node', ['id'=>'scratch/later.txt']);
        self::assertSame([], $this->read($client,'bookmarks')['rows']);
        self::assertSame(1, $this->read($client,'storage')['trash']);
        $client->request('?route=activity', ['action'=>'purge','id'=>$deleted['recovery']]);
        self::assertSame([], $this->read($client,'trash')['rows']);
        $rows = $this->read($client,'activity',['q'=>'LATER', 'action'=>'download'])['rows'];
        self::assertSame('scratch/later.txt', $rows[0]['path']);
        self::assertNotEmpty($this->read($client,'errors')['rows']);
        self::assertSame([], $this->read($client,'activity',['from'=>time()+3600])['rows']);
        $logs = json_encode($this->read($client,'activity'));
        foreach ([$csrf,$this->password,'private body',base64_encode('private body')] as $secret) {
            self::assertStringNotContainsString($secret, $logs);
        }
        $db = $this->sqlite();
        self::assertSame(4, $db->query('PRAGMA user_version')->fetchColumn());
        self::assertSame(1, $db->query("SELECT count(*) FROM sqlite_master WHERE type='index' AND name='activity_errors'")->fetchColumn());
        self::assertSame(0, fileperms($this->home . '/state/system.sqlite') & 0077);
        $db->exec('UPDATE activity_logs SET at=1');
        $client->request('?route=activity', ['action'=>'retention','days'=>0],400);
        $client->request('?route=activity', ['action'=>'retention','days'=>7]);
        self::assertSame(7, $this->read($client,'storage')['days']);
        self::assertSame(0, $db->query('SELECT count(*) FROM activity_logs WHERE at=1')->fetchColumn());
    }

    public function testErrorIndexUpgradePreservesSessionAndBookmarks(): void
    {
        $this->requireDriver();
        $client = $this->signedIn();
        $client->request('?route=activity', ['action'=>'bookmark','id'=>'scratch']);
        $db = $this->sqlite();
        $db->exec('DROP INDEX activity_errors; DROP INDEX activity_time; DELETE FROM schema_migrations WHERE version>=3; PRAGMA user_version=2');
        $users = new PDO('sqlite:' . $this->home . '/state/users.sqlite');
        $users->exec('DROP INDEX history_time; DROP INDEX history_lookup;
            CREATE INDEX history_lookup ON history(scope,action,at); PRAGMA user_version=2');
        self::assertSame('scratch', $this->read($client, 'bookmarks')['rows'][0]['path']);
        self::assertSame(4, $db->query('PRAGMA user_version')->fetchColumn());
        self::assertSame(3, $users->query('PRAGMA user_version')->fetchColumn());
        self::assertSame(1, $users->query("SELECT count(*) FROM sqlite_master WHERE type='index' AND name='history_time'")->fetchColumn());
        self::assertSame(1, $db->query("SELECT count(*) FROM sqlite_master WHERE type='index' AND name='activity_time'")->fetchColumn());
        self::assertSame(1, $db->query("SELECT count(*) FROM sqlite_master WHERE type='index' AND name='activity_errors'")->fetchColumn());
    }

    public function testSessionRevocationAndModeSwitch(): void
    {
        $this->requireDriver();
        $one = $this->signedIn();
        $two = $this->signedIn();
        $sessions = $this->read($one,'sessions')['rows'];
        self::assertCount(2, $sessions);
        foreach ($sessions as $row) {
            self::assertArrayNotHasKey('token', $row);
            if (!$row['current']) $one->request('?route=activity', ['action'=>'revoke','id'=>$row['id']]);
        }
        $two->request(status:302);
        $off = $this->server(['FM_SQLITE'=>'0']);
        $off->cookie = $one->cookie;
        $off->request(status:302);
        $off->login($this->password);
        $off->files('get_node', ['id'=>'#']);
    }
}
