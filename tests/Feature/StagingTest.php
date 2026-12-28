<?php
declare(strict_types=1);

use Tests\Client;
use Tests\SiteTest;

final class StagingTest extends SiteTest
{
    private function api(Client $site, string $action, array $fields = [], int $status = 200, string $suffix = ''): array
    {
        $body = $site->request('?route=releaseApi' . $suffix, ['action'=>$action] + $fields, $status);
        return json_decode($body, true, flags:JSON_THROW_ON_ERROR);
    }

    private function stage(Client $site, string $suffix = ''): array
    {
        $plan = $this->api($site, 'plan', suffix:$suffix);
        $fields = ['id'=>$plan['id'],'revision'=>$plan['revision'],'name'=>'Spring'];
        $this->api($site, 'create', $fields, suffix:$suffix);
        return $this->api($site, 'list', suffix:$suffix)['stages'][0];
    }

    public function testSharedSiteStageOmitsManagerAssetsButCopiesSiteAssets(): void
    {
        $app = $this->unpack();
        $site = $this->server(['FM_ROOT'=>rtrim($app,'/')]);
        $site->login($this->password);
        $script = 'assets/js/site.0123456789abcdef.js';
        file_put_contents($app . $script, 'console.log(1);');
        $stage = $this->stage($site);
        $root = $stage['path'] . '/';
        self::assertFileEquals($app . $script, $root . $script);
        self::assertFileDoesNotExist($root . 'assets/.htaccess');
        self::assertSame([], glob($root . 'assets/{js,css,img}/fm-*', GLOB_BRACE));
    }

    public function testIsolatedEditorHistoryAndTrashWithoutSQLite(): void
    {
        $site = $this->server(['FM_SQLITE'=>'0']);
        $site->login($this->password);
        file_put_contents($this->workspace . '/index.html', 'live');
        $stage = $this->stage($site);
        $liveToken = $site->csrf;
        $suffix = '&stage=' . $stage['id'];
        $page = $site->request('?route=manager' . $suffix);
        self::assertStringContainsString('Staging · Spring', $page);
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $page, $match);
        self::assertNotSame($liveToken, $match[1]);
        $save = ['id'=>'index.html','revision'=>hash('sha256','live'),'content'=>base64_encode('draft')];
        $site->request('?route=files&operation=save_content' . $suffix, $save, 403);
        $site->csrf = $match[1];
        $site->request('?route=files&operation=save_content' . $suffix, $save);
        $site->request('?route=files&operation=save_content', $save, 403);
        $initial = json_decode($site->request('?route=source' . $suffix),true);
        $site->request('?route=source' . $suffix, ['head'=>$initial['head'], 'message'=>'Draft checkpoint', 'files'=>json_encode($initial['changes'])]);
        self::assertNotSame(json_decode($site->request('?route=source'),true)['head'],
            json_decode($site->request('?route=source' . $suffix),true)['head']);
        $deleted = json_decode($site->request('?route=files&operation=delete_node' . $suffix, ['id'=>'index.html']), true);
        $restore = ['action'=>'restore','id'=>$deleted['recovery']];
        $site->csrf = $liveToken;
        $site->request('?route=activity', $restore, 404);
        $site->csrf = $match[1];
        $site->request('?route=activity' . $suffix, $restore);
        self::assertSame('draft', file_get_contents($stage['path'].'/index.html'));
        self::assertSame('live', file_get_contents($this->workspace.'/index.html'));
        $site->csrf = $liveToken;
        $this->api($site,'remove',['id'=>$stage['id'],'confirm'=>$stage['id']]);
        $site->request('?route=manager' . $suffix, status:404);
        self::assertDirectoryDoesNotExist($stage['path']);
    }

    public function testReviewPublishRecoveryAndLiveDrift(): void
    {
        $site = $this->signedIn();
        $live = $this->workspace;
        file_put_contents("$live/page.html", 'old');
        file_put_contents("$live/obsolete.txt", 'restore');
        file_put_contents("$live/.env", 'private');
        mkdir("$live/uploads");
        file_put_contents("$live/uploads/a", 'data');
        $stage = $this->stage($site);
        $root = $stage['path'];
        self::assertFileDoesNotExist("$root/.env");
        self::assertDirectoryDoesNotExist("$root/uploads");
        $key = ['id'=>$stage['id']];
        $this->api($site, 'diff', $key + ['path'=>'.env'], 409);
        file_put_contents("$root/page.html", 'new');
        file_put_contents("$root/scratch/new.txt", 'added');
        unlink("$root/obsolete.txt");
        $first = $this->api($site,'compare',$key);
        self::assertSame(3, $first['count']);
        $confirm = ['confirm'=>$stage['id']] + $key;
        $this->api($site,'publish',$key + ['revision'=>$first['revision']],400);
        file_put_contents("$live/external.txt",'live only');
        $this->api($site,'publish',$confirm + ['revision'=>$first['revision']],409);
        $review = $this->api($site,'compare',$key);
        self::assertContains('Live only', array_column($review['rows'],'kind'));
        self::assertSame(['base'=>'old','live'=>'old','stage'=>'new'],$this->api($site,'diff',$key + ['path'=>'page.html']));
        $release = $this->api($site,'publish',$confirm + ['revision'=>$review['revision']]);
        self::assertSame('new',file_get_contents("$live/page.html"));
        self::assertFileDoesNotExist("$live/obsolete.txt");
        self::assertSame('added',file_get_contents("$live/scratch/new.txt"));
        self::assertSame('data',file_get_contents("$live/uploads/a"));
        $undo = $release + ['confirm'=>$release['id']];
        file_put_contents("$live/page.html",'later');
        $this->api($site,'rollback',$undo,409);
        self::assertFileDoesNotExist("$live/obsolete.txt");
        file_put_contents("$live/page.html",'new');
        $this->api($site,'rollback',$undo);
        self::assertSame('old',file_get_contents("$live/page.html"));
        self::assertSame('restore',file_get_contents("$live/obsolete.txt"));
        self::assertSame('live only',file_get_contents("$live/external.txt"));
        self::assertFileDoesNotExist("$live/scratch/new.txt");
        self::assertSame('rolled back', $this->api($site,'list')['releases'][0]['status']);
    }

    public function testPlanLimitsAndConflicts(): void
    {
        $site = $this->signedIn();
        $live = $this->workspace;
        file_put_contents("$live/a",'before');
        $plan = $this->api($site,'plan');
        file_put_contents("$live/a",'later');
        $this->api($site,'create',['id'=>$plan['id'],'revision'=>$plan['revision'],'name'=>'stale'],409);
        $stage = $this->stage($site);
        $key = ['id'=>$stage['id']];
        file_put_contents($stage['path'].'/a','draft');
        file_put_contents("$live/a",'external');
        $review = $this->api($site,'compare',$key);
        self::assertSame(1,$review['conflicts']);
        $this->api($site,'publish',$key + ['confirm'=>$stage['id'],'revision'=>$review['revision']],409);
        self::assertSame('external',file_get_contents("$live/a"));
        symlink($live,$stage['path'].'/shortcut');
        $this->api($site,'compare',$key,409);
        $small = $this->server(['FM_QUOTA_BYTES'=>'5']);
        $small->login($this->password);
        $this->api($small,'plan',[],507);
    }

    public function testStaticDirectorySwitchAndRollback(): void
    {
        $parent = realpath($this->home) . '/host';
        $old = "$parent/versions/start";
        mkdir($old,0700,true);
        file_put_contents("$old/index.html",'first');
        chmod("$old/index.html",0640);
        mkdir("$old/empty",0700);
        symlink($old,"$parent/current");
        $site = $this->server(['FM_ROOT'=>"$parent/current",'FM_RELEASE_LINK'=>"$parent/current"]);
        $site->login($this->password);
        $initialToken = $site->csrf;
        $stage = $this->stage($site);
        $id = $stage['id'];
        file_put_contents($stage['path'].'/index.html','second');
        file_put_contents($stage['path'].'/test.php','unavailable');
        $key = compact('id') + ['method'=>'directory','confirm'=>$id];
        $review = $this->api($site,'compare',$key);
        self::assertFalse($review['directory']);
        self::assertStringContainsString('static', $review['reason']);
        $this->api($site,'publish',$key+['revision'=>$review['revision']],409);
        unlink($stage['path'].'/test.php');
        self::assertTrue($this->api($site,'compare',$key)['directory']);
        $review = $this->api($site,'compare',$key);
        $release = $this->api($site,'publish',$key+['revision'=>$review['revision']]);
        clearstatcache(true);
        self::assertSame('second',file_get_contents("$parent/current/index.html"));
        self::assertSame('first',file_get_contents("$old/index.html"));
        self::assertSame(0640,fileperms("$parent/current/index.html") & 0777);
        self::assertSame(0700,fileperms("$parent/current") & 0777);
        self::assertDirectoryExists("$parent/current/empty");
        self::assertSame(0700,fileperms("$parent/current/empty") & 0777);
        $site->request('?route=releaseApi',['action'=>'list'],403);
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$site->request('?route=releases'),$match);
        $site->csrf = $match[1];
        $undo = ['id'=>$release['id'],'confirm'=>$release['id']];
        file_put_contents("$old/index.html",'drift');
        $this->api($site,'rollback',$undo,409);
        file_put_contents("$old/index.html",'first');
        $this->api($site,'rollback',$undo);
        clearstatcache(true);
        self::assertSame($old,realpath("$parent/current"));
        $site->csrf = $initialToken;
        $site->request('?route=releaseApi',['action'=>'list'],403);
    }

    public function testProjectBoundariesCsrfAndPreviewChallenge(): void
    {
        $paths = [];
        foreach (['alpha','beta','locked'] as $name) {
            mkdir($this->workspace . '/' . $name);
            $paths[$name] = ['root'=>$this->workspace . '/' . $name,'mode'=>$name === 'locked' ? 'readonly' : 'live'];
        }
        $site = $this->server(['FM_PROJECTS'=>json_encode($paths, JSON_THROW_ON_ERROR)]);
        $site->signIn($this->password);
        $select = static function (string $name) use ($site) {
            preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$site->request('?project=' . $name),$match);
            $site->csrf = $match[1];
        };
        $select('locked');
        $this->api($site,'plan',[],403,'&project=locked');
        $select('alpha');
        $stage = $this->stage($site,'&project=alpha');
        $id = $stage['id'];
        $key = ['id'=>$id,'confirm'=>$id];
        $this->api($site,'preview',$key+['url'=>'http://example.test'],400,'&project=alpha');
        $this->api($site,'preview',$key+['url'=>'https://preview.example.test/demo/'],200,'&project=alpha');
        $marker = glob($stage['path'] . '/fm-preview-*.txt')[0];
        $code = file_get_contents($marker);
        self::assertStringNotContainsString($code,json_encode($this->api($site,'list', suffix:'&project=alpha')));
        $this->api($site,'preview',$key+['code'=>'incorrect'],400,'&project=alpha');
        $this->api($site,'preview',$key+['code'=>$code],200,'&project=alpha');
        self::assertFileDoesNotExist($marker);
        $select('beta');
        $this->api($site,'compare',$key,404,'&project=beta');
        $site->request('?project=beta&stage='.$id,status:404);
        $site->csrf = '';
        $site->request('?route=releaseApi&project=beta',['action'=>'plan'],403);
    }

    public function testInterruptedReleaseCanRecoverAfterPartialReplacement(): void
    {
        $site = $this->signedIn();
        $live = $this->workspace;
        foreach (['one','two'] as $path) file_put_contents("$live/$path",'before');
        $stage = $this->stage($site);
        foreach (['one','two'] as $path) file_put_contents($stage['path'].'/'.$path,'after');
        $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
        $review = $this->api($site,'compare',$key);
        $release = $this->api($site,'publish',$key + ['revision'=>$review['revision']]);
        // Reproduce the persisted state of a process stopped between two replacements.
        $journal = glob($this->home . '/state/releases-*/release-*.json')[0];
        $data = json_decode(file_get_contents($journal),true);
        $data['status'] = 'publishing';
        file_put_contents($journal,json_encode($data,JSON_THROW_ON_ERROR));
        file_put_contents("$live/two",'before');
        self::assertSame($release['id'],$this->api($site,'list')['pending']);
        $this->api($site,'publish',$key + ['revision'=>$review['revision']],409);
        $this->api($site,'rollback',$release + ['confirm'=>$release['id']]);
        foreach (['one','two'] as $path) self::assertSame('before',file_get_contents("$live/$path"));
        self::assertNull($this->api($site,'list')['pending']);
    }

    public function testRetentionAndPrivateSettings(): void
    {
        $site = $this->server(['FM_RELEASE_KEEP'=>'1','FM_RELEASE_EXCLUDES'=>'scratch/custom']);
        $site->login($this->password);
        file_put_contents($this->workspace . '/scratch/custom','persistent');
        file_put_contents($this->workspace . '/index.php','original');
        $releases = [];
        foreach (['first','second'] as $value) {
            $stage = $this->stage($site);
            $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
            self::assertFileDoesNotExist($stage['path'] . '/scratch/custom');
            file_put_contents($stage['path'].'/index.php',$value);
            file_put_contents($stage['path'].'/.env','staging only');
            $review = $this->api($site,'compare',$key);
            self::assertSame(1,$review['count']);
            $this->api($site,'publish',$key + ['revision'=>$review['revision'],'method'=>'directory'],409);
            $releases[] = $this->api($site,'publish',$key + ['revision'=>$review['revision']])['id'];
            $this->api($site,'remove',$key);
        }
        self::assertSame([true,false],array_column($this->api($site,'list')['releases'],'retained'));
        self::assertFileDoesNotExist($this->workspace . '/.env');
        $this->api($site,'rollback',['id'=>$releases[0],'confirm'=>$releases[0]],409);
        $this->api($site,'rollback',['id'=>$releases[1],'confirm'=>$releases[1]]);
        self::assertSame('first',file_get_contents($this->workspace . '/index.php'));
        self::assertSame('persistent',file_get_contents($this->workspace . '/scratch/custom'));
    }

    public function testInterruptedCopyCleanupAndReplacementProtection(): void
    {
        $site = $this->signedIn();
        $stage = $this->stage($site);
        $id = $stage['id'];
        $key = compact('id') + ['confirm'=>$id];
        $path = $stage['path'];
        rename($path,$path.'.saved');
        mkdir($path);
        $this->api($site,'compare',$key,409);
        $this->api($site,'remove',$key,409);
        self::assertDirectoryExists($path);
        rmdir($path);
        rename($path.'.saved',$path);
        $file = glob($this->home.'/state/releases-*/stage-*.json')[0];
        $meta = json_decode(file_get_contents($file),true);
        $meta['status'] = 'copying';
        file_put_contents($file,json_encode($meta, JSON_THROW_ON_ERROR));
        $site->request('?stage='.$id,status:409);
        $this->api($site,'remove',$key);
        self::assertDirectoryDoesNotExist($path);
    }

    public function testCopyPlanIsBoundToTheReviewedDestinationAndConsumed(): void
    {
        $site = $this->signedIn();
        $plan = $this->api($site,'plan');
        $fields = ['id'=>$plan['id'],'name'=>'Draft','revision'=>$plan['revision']];
        $this->api($site,'create',['id'=>str_repeat('b',32)] + $fields,409);
        $this->api($site,'create',$fields);
        $this->api($site,'remove',$fields + ['confirm'=>$plan['id']]);
        $this->api($site,'create',$fields,409);
        self::assertDirectoryDoesNotExist($plan['destination']);
    }

    public function testRecoveryIgnoresUntouchedTailOfInterruptedRelease(): void
    {
        $site = $this->signedIn();
        $live = $this->workspace;
        foreach (['a','b','c'] as $file) file_put_contents("$live/$file",'before');
        $stage = $this->stage($site);
        foreach (['a','b','c'] as $file) file_put_contents($stage['path']."/$file",'after');
        $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
        $review = $this->api($site,'compare',$key);
        $release = $this->api($site,'publish',$key + ['revision'=>$review['revision']]);
        $file = glob($this->home.'/state/releases-*/release-*.json')[0];
        $log = json_decode(file_get_contents($file),true);
        self::assertSame(3,$log['attempted']);
        $log['status'] = 'publishing';
        $log['attempted'] = 1;
        file_put_contents($file,json_encode($log,JSON_THROW_ON_ERROR));
        file_put_contents("$live/b",'external');
        // An independent writer also created the same content as the planned third change.
        $this->api($site,'rollback',$release + ['confirm'=>$release['id']]);
        self::assertSame('before',file_get_contents("$live/a"));
        self::assertSame('external',file_get_contents("$live/b"));
        self::assertSame('after',file_get_contents("$live/c"));
        self::assertNull($this->api($site,'list')['pending']);
    }

    public function testStaticSwitchCannotRemoveDynamicCodeOrUndoFilesOnAnotherTarget(): void
    {
        $parent = realpath($this->home) . '/static';
        $old = "$parent/versions/start";
        $other = "$parent/versions/other";
        mkdir($old,0700,true);
        mkdir($other);
        symlink($old,"$parent/current");
        file_put_contents("$old/index.html",'old');
        file_put_contents("$old/server.php",'dynamic');
        $site = $this->server(['FM_ROOT'=>"$parent/current",'FM_RELEASE_LINK'=>"$parent/current"]);
        $site->login($this->password);
        $stage = $this->stage($site);
        $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
        unlink($stage['path'].'/server.php');
        file_put_contents($stage['path'].'/index.html','new');
        $review = $this->api($site,'compare',$key);
        self::assertFalse($review['directory']);
        $this->api($site,'publish',$key + ['revision'=>$review['revision'],'method'=>'directory'],409);
        $release = $this->api($site,'publish',$key + ['revision'=>$review['revision']]);
        file_put_contents("$other/index.html",'new');
        unlink("$parent/current");
        symlink($other,"$parent/current");
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$site->request('?route=releases'),$match);
        $site->csrf = $match[1];
        $this->api($site,'rollback',$release + ['confirm'=>$release['id']],409);
        self::assertSame('new',file_get_contents("$other/index.html"));
        self::assertFileDoesNotExist("$other/server.php");
    }

    public function testExcludedCredentialsAndReplacedPreviewMarker(): void
    {
        $site = $this->signedIn();
        $live = $this->workspace;
        foreach (['db.php','keys.jks','dump.sql.bz2','users.sqlite-journal'] as $file) file_put_contents("$live/$file",'private');
        file_put_contents("$live/page.txt",'Authorization: Bearer sample');
        $stage = $this->stage($site);
        foreach (['db.php','keys.jks','dump.sql.bz2','users.sqlite-journal'] as $file) self::assertFileDoesNotExist($stage['path']."/$file");
        $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
        $this->api($site,'diff',$key + ['path'=>'page.txt'],403);
        $this->api($site,'preview',$key + ['url'=>'https://preview.example.test/']);
        $marker = glob($stage['path'].'/fm-preview-*.txt')[0];
        $code = file_get_contents($marker);
        file_put_contents($marker,'replacement');
        $this->api($site,'preview',$key + ['code'=>$code],400);
        $this->api($site,'preview',$key + ['url'=>'https://new.example.test/']);
        self::assertSame('replacement',file_get_contents($marker));
    }

    public function testRemovalDropsOnlyStagingIndexesAndDoesNotFollowLinks(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('SQLite unavailable');
        $site = $this->signedIn();
        $stage = $this->stage($site);
        $db = new PDO('sqlite:' . $this->home . '/state/database.sqlite');
        $stageScope = hash('sha256',$stage['path']);
        $liveScope = hash('sha256',realpath($this->workspace));
        foreach ([$stageScope,$liveScope] as $scope) {
            $db->prepare('INSERT INTO bookmarks VALUES(?,?,?)')->execute([$scope,'index.html',time()]);
            $db->prepare('INSERT INTO recent_files VALUES(?,?,?)')->execute([$scope,'index.html',time()]);
            $db->prepare('INSERT INTO history VALUES(?,?,?,?,?)')->execute([$scope,'123','index.html','delete',time()]);
            $db->prepare('INSERT INTO settings VALUES(?,?)')->execute(['history-'.$scope,'stamp']);
        }
        file_put_contents($this->workspace.'/preserve','live');
        symlink($this->workspace,$stage['path'].'/shortcut');
        $this->api($site,'remove',['id'=>$stage['id'],'confirm'=>$stage['id']]);
        self::assertSame('live',file_get_contents($this->workspace.'/preserve'));
        foreach (['bookmarks','recent_files','history'] as $table) {
            self::assertSame([$liveScope], $db->query("SELECT scope FROM $table")->fetchAll(PDO::FETCH_COLUMN));
        }
        self::assertSame(['history-'.$liveScope], $db->query("SELECT name FROM settings WHERE name LIKE 'history-%'")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testRollbackIsNewestFirstAndRespectsPendingLiveEdits(): void
    {
        $site = $this->signedIn();
        $releases = [];
        foreach (['a','b'] as $file) {
            $stage = $this->stage($site);
            file_put_contents($stage['path']."/$file",'new');
            $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
            $review = $this->api($site,'compare',$key);
            $result = $this->api($site,'publish',$key + ['revision'=>$review['revision']]);
            $releases[] = $result + ['confirm'=>$result['id']];
        }
        $this->api($site,'rollback',$releases[0],409);
        $history = $this->home.'/state/history-'.hash('sha256',realpath($this->workspace));
        $path = $history.'/publishing';
        if (!is_dir($path)) mkdir($path,0700);
        file_put_contents("$path/state.json",json_encode(['queue'=>['b'=>['id'=>'b']],'history'=>[]],JSON_THROW_ON_ERROR));
        $this->api($site,'rollback',$releases[1],409);
        self::assertFileExists($this->workspace.'/b');
        unlink("$path/state.json");
        $this->api($site,'rollback',$releases[1]);
        self::assertFileExists($this->workspace.'/a');
        $this->api($site,'rollback',$releases[0]);
        self::assertFileDoesNotExist($this->workspace.'/a');
        self::assertFileDoesNotExist($this->workspace.'/b');
    }

    public function testPolicyChangesAndHardLinksFailClosed(): void
    {
        $site = $this->server(['FM_RELEASE_EXCLUDES'=>'scratch/local']);
        $site->login($this->password);
        $stage = $this->stage($site);
        file_put_contents($stage['path'].'/scratch/local','staging only');
        $key = ['id'=>$stage['id']];
        self::assertSame(0,$this->api($site,'compare',$key)['count']);
        $other = $this->signedIn();
        $this->api($other,'compare',$key,409);
        file_put_contents($this->workspace.'/original','source');
        link($this->workspace.'/original',$stage['path'].'/alias');
        $this->api($site,'compare',$key,409);
        $this->api($site,'diff',$key+['path'=>'alias'],409);
    }

    public function testKeepLiveSkipsConflictsAndDamagedBackupStopsRollbackBeforeAnyWrite(): void
    {
        $site = $this->signedIn();
        $live = $this->workspace;
        foreach (['a','b','conflict'] as $path) file_put_contents("$live/$path",'original');
        $stage = $this->stage($site);
        foreach (['a','b','conflict'] as $path) file_put_contents($stage['path']."/$path",'draft');
        file_put_contents("$live/conflict",'external');
        $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
        $review = $this->api($site,'compare',$key);
        self::assertSame(1,$review['conflicts']);
        $release = $this->api($site,'publish',$key + ['revision'=>$review['revision'],'keepLive'=>'1']);
        self::assertSame('external',file_get_contents("$live/conflict"));
        self::assertSame(['a','b'],array_column($this->api($site,'details',$release)['rows'],'path'));
        $backup = glob($this->home.'/state/releases-*/backup-'.$release['id'])[0].'/'.hash('sha256','b');
        file_put_contents($backup,'damaged');
        $undo = $release + ['confirm'=>$release['id']];
        $this->api($site,'rollback',$undo,409);
        foreach (['a','b'] as $path) self::assertSame('draft',file_get_contents("$live/$path"));
        file_put_contents($backup,'original');
        $this->api($site,'rollback',$undo);
        self::assertSame('external',file_get_contents("$live/conflict"));
    }

    public function testReadOnlyDatabaseIsolationChecksProtectPreview(): void
    {
        $site = $this->signedIn();
        $live = $this->workspace.'/.env';
        $content = "DB_HOST=db.example.test\nDB_DATABASE=customer_data\nDB_PASSWORD=private-value";
        file_put_contents($live,$content);
        $stage = $this->stage($site);
        $key = ['id'=>$stage['id'],'confirm'=>$stage['id']];
        self::assertStringContainsString('No staging database',$this->api($site,'isolation',$key)['message']);
        $draft = $stage['path'].'/wp-config.php';
        file_put_contents($draft,"<?php\ndefine('DB_NAME','customer_data');\ndefine('DB_HOST','db.example.test');\nthrow new Exception('never execute');");
        $result = $this->api($site,'isolation',$key);
        self::assertTrue($result['risk']);
        self::assertStringNotContainsString('customer_data',json_encode($result));
        self::assertStringNotContainsString('private-value',json_encode($result));
        $this->api($site,'preview',$key+['url'=>'https://example.test/'],409);
        self::assertTrue($this->api($site,'compare',$key)['isolation']['risk']);
        file_put_contents($draft,"<?php define('DB_NAME','customer_data'); define('DB_HOST', 'db.example.test:3306');");
        self::assertTrue($this->api($site,'isolation',$key)['risk']);
        unlink($draft);
        file_put_contents($stage['path'].'/.env','DATABASE_URL=mysql://staging:sample@db.example.test/customer_data');
        self::assertTrue($this->api($site,'isolation',$key)['risk']);
        file_put_contents($stage['path'].'/.env','DATABASE_URL=mysql://staging:sample@db.example.test/test_data');
        self::assertFalse($this->api($site,'isolation',$key)['risk']);
        $this->api($site,'preview',$key+['url'=>'https://example.test/']);
        self::assertSame($content,file_get_contents($live));
    }
}
