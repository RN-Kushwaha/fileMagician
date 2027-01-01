<?php
declare(strict_types=1);

use Tests\SiteTest;

final class ProjectsTest extends SiteTest
{
    public function testWorkspaceErrorsRequireAnActiveSession(): void
    {
        $site = $this->server(['FM_PROJECTS'=>json_encode(['Site'=>$this->workspace], JSON_THROW_ON_ERROR)]);
        $check = static function () use ($site) {
            foreach (['site', 'missing', 'site&stage=' . str_repeat('a', 32)] as $scope) {
                $site->request('?project=' . $scope, status:302);
                self::assertStringContainsString('login', $site->headers['location']);
                $site->request('?route=session&project=' . $scope, status:401);
            }
        };
        $check();
        $site->signIn($this->password);
        $site->request('?project=missing', status:404);
        $db = new PDO('sqlite:' . $this->env['FM_STATE'] . '/system.sqlite');
        $db->exec('DELETE FROM sessions');
        $site->request('?project=missing', status:302);
        $check();
    }

    public function testPasswordChangeLimitIsSharedAcrossProjects(): void
    {
        $dir = $this->env['FM_STATE'];
        mkdir($dir, 0700);
        file_put_contents($dir . '/account.json', json_encode(['email'=>self::EMAIL, 'hash'=>$this->env['FM_PASSWORD_HASH']]));
        $roots = ['One'=>$this->workspace . '/scratch', 'Two'=>$this->workspace . '/second'];
        mkdir($roots['Two']);
        $site = $this->server(['FM_STATE'=>$dir, 'FM_ROOT'=>$this->workspace,
            'FM_PROJECTS'=>json_encode($roots, JSON_THROW_ON_ERROR)], hosting:true);
        $site->signIn($this->password);
        foreach (['one'=>5, 'two'=>1] as $project=>$attempts) {
            $site->csrf = json_decode($site->request('?route=session&project=' . $project), true)['csrf'];
            for ($i = 0; $i < $attempts; ++$i) {
                $site->request('?route=activity&project=' . $project, ['action'=>'account', 'current'=>'wrong'],
                    $project === 'one' ? 403 : 429);
            }
        }
    }

    public function testProjectModesEnforceWritesAndStageLiveUploads(): void
    {
        $this->unpack();
        $paths = [];
        foreach (['Readonly'=>'readonly','Live site'=>'live','Dev'=>'local'] as $name => $mode) {
            $directory = $this->workspace . '/' . $mode;
            mkdir($directory);
            file_put_contents($directory . '/notes.txt','original');
            $paths[$name] = ['root'=>$directory,'mode'=>$mode];
        }
        $site = $this->server(['FM_PROJECTS'=>json_encode($paths, JSON_THROW_ON_ERROR)]);
        $site->signIn($this->password);
        $list = $site->request('?route=projects');
        preg_match_all('/href="\/(\?project=([a-z0-9-]+))" target="_blank"/',$list,$links);
        self::assertCount(3,$links[2]);
        [$dev,$live,$read] = $links[2];
        $route = '?route=files&operation=';
        $fields = ['id'=>'notes.txt','revision'=>hash('sha256','original'),'content'=>base64_encode('changed')];
        foreach ([$dev=>'immediate',$live=>'review',$read=>'readonly'] as $id => $setting) {
            $page = $site->request('?project=' . $id);
            self::assertStringContainsString('data-save-mode="' . $setting . '"',$page);
            preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$page,$token);
            $site->csrf = $token[1];
            $suffix = '&project=' . $id;
            $site->request($route . 'save_content' . $suffix,$fields,$id === $dev ? 200 : 403);
            if ($id === $read) {
                $site->request($route . 'stage_content' . $suffix,$fields,403);
                $site->request('?route=activity' . $suffix,['operation'=>'restore'],403);
                $site->request($route . 'search_workspace' . $suffix,['q'=>'notes','kind'=>'paths']);
            }
            if ($id === $live) {
                $site->request($route . 'stage_content' . $suffix,$fields);
                $upload = json_decode($site->request('?route=uploads' . $suffix,
                    ['files[]'=>new CURLStringFile('queued','upload.txt')]),true,flags:JSON_THROW_ON_ERROR);
                self::assertSame(1,$upload['staged']);
                self::assertFileDoesNotExist($this->workspace . '/live/upload.txt');
            }
        }
        self::assertSame('changed',file_get_contents($this->workspace . '/local/notes.txt'));
        self::assertSame('original',file_get_contents($this->workspace . '/readonly/notes.txt'));
        self::assertSame('original',file_get_contents($this->workspace . '/live/notes.txt'));
    }

    public function testApprovedRootsRemainIndependentAndRevocationClosesOldLinks(): void
    {
        $this->unpack();
        foreach (['alpha', 'beta', 'unapproved'] as $folder) mkdir($this->workspace . '/' . $folder);
        foreach (['alpha', 'beta'] as $folder) file_put_contents($this->workspace . '/' . $folder . '/notes.txt', 'original');
        $site = $this->signedIn();
        $originalToken = $site->csrf;
        $picker = '?route=projects';
        symlink($this->home, $this->workspace . '/linked');
        file_put_contents($this->workspace . '/loose.txt', 'not a folder');
        $listFolders = ['browseWorkspace'=>'1', 'workspaceFolder'=>''];
        $site->csrf = 'invalid';
        $site->request($picker, $listFolders, 403);
        $site->csrf = $originalToken;
        self::assertSame(['folders'=>['alpha', 'beta', 'scratch', 'unapproved']], json_decode($site->request($picker, $listFolders), true));
        $site->request($picker, ['workspaceFolder'=>'../'] + $listFolders, 400);
        $site->request($picker, ['workspaceFolder'=>'linked'] + $listFolders, 400);
        self::assertStringContainsString('No approved projects yet', $site->request($picker));
        $site->request($picker, ['action'=>'add', 'name'=>'Outside', 'folder'=>'../outside'], 400);
        $site->request($picker, ['action'=>'add', 'name'=>'Linked', 'folder'=>'linked'], 400);
        $site->request($picker, ['action'=>'add', 'name'=>'Alpha', 'folder'=>'alpha'], 303);
        $site->request($picker, ['action'=>'add', 'name'=>'Beta', 'folder'=>'beta'], 303);
        self::assertStringContainsString('data-page="database"', $site->request('?route=database'));
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/logo.png');
        self::assertStringContainsString('Image editor', $site->request('?route=image&image=logo.png'));
        self::assertStringContainsString('data-save-mode="immediate"', $site->request());
        $site->request('?route=files&operation=save_content', [
            'id'=>'loose.txt', 'revision'=>hash('sha256', 'not a folder'), 'content'=>base64_encode('saved in default workspace'),
        ]);
        self::assertSame('saved in default workspace', file_get_contents($this->workspace . '/loose.txt'));
        $list = $site->request($picker);
        self::assertStringNotContainsString('unapproved', $list);
        preg_match_all('/href="\/(\?project=([a-z0-9-]+))" target="_blank"/', $list, $links);
        self::assertCount(2, $links[2]);
        [$alpha, $beta] = $links[2];
        self::assertSame('alpha', $alpha);
        $registry = json_decode((new PDO('sqlite:' . $this->home . '/state/system.sqlite'))
            ->query("SELECT value FROM settings WHERE name='config.projects'")->fetchColumn(), true, flags:JSON_THROW_ON_ERROR);
        $legacyId = array_search($alpha, array_map(static fn(array $project): string => $project['slug'], $registry), true);
        self::assertIsString($legacyId);
        $tokenFor = function (string $id) use ($site): string {
            $html = $site->request('?project=' . $id);
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $html, $token));
            return $token[1];
        };
        $alphaToken = $tokenFor($alpha);
        $betaToken = $tokenFor($beta);
        self::assertNotSame($alphaToken, $betaToken);
        self::assertSame($alphaToken, $tokenFor($legacyId));
        $tree = $site->request('?route=files&operation=get_node&id=%23&project=' . $alpha);
        self::assertStringContainsString('notes.txt', $tree);
        self::assertStringNotContainsString('unapproved', $tree);
        self::assertStringNotContainsString('beta', $tree);

        $fields = ['id'=>'notes.txt', 'revision'=>hash('sha256', 'original'), 'content'=>base64_encode('alpha change')];
        $save = '?route=files&operation=save_content';
        $site->csrf = $alphaToken;
        $site->request($save . '&project=' . $beta, $fields, 403);
        $site->request($save, $fields, 403);
        $site->request($save . '&project=' . $alpha, $fields);
        self::assertSame('alpha change', file_get_contents($this->workspace . '/alpha/notes.txt'));
        self::assertSame('original', file_get_contents($this->workspace . '/beta/notes.txt'));

        $site->csrf = $betaToken;
        $fields['content'] = base64_encode('beta change');
        $site->request($save . '&project=' . $beta, $fields);
        self::assertSame('beta change', file_get_contents($this->workspace . '/beta/notes.txt'));
        rename($this->workspace . '/beta', $this->workspace . '/beta-original');
        mkdir($this->workspace . '/beta');
        file_put_contents($this->workspace . '/beta/notes.txt', 'replacement');
        $site->request($save . '&project=' . $beta, $fields, 409);
        self::assertSame('replacement', file_get_contents($this->workspace . '/beta/notes.txt'));

        $site->csrf = $originalToken;
        copy(self::PROJECT . '/public/favicon-32x32.png', $this->workspace . '/alpha/logo.png');
        $thumbnail = '?route=download&id=logo.png&thumbnail=1&project=' . $alpha;
        self::assertNotFalse(getimagesizefromstring($site->request($thumbnail)));
        $site->request($picker, ['action'=>'remove', 'id'=>$alpha], 303);
        $site->request($thumbnail, status:404);
        $site->request('?project=' . $alpha, status:404);
        $site->request('?project=' . $legacyId, status:404);
        self::assertSame('alpha change', file_get_contents($this->workspace . '/alpha/notes.txt'));
        $site->request($picker, ['action'=>'remove', 'id'=>$beta], 303);
        self::assertStringContainsString('data-save-mode="immediate"', $site->request());
        self::assertStringContainsString('No approved projects yet', $site->request($picker));
    }

    public function testProjectSlugsOnlyUseNumbersForCollisionsAndKeepOldLinks(): void
    {
        $this->unpack();
        foreach (['first', 'second'] as $folder) mkdir($this->workspace . '/' . $folder);
        $site = $this->server(['FM_SQLITE'=>'0']);
        $site->login($this->password);
        $picker = '?route=projects';
        $site->request($picker, ['action'=>'add', 'name'=>'Test Repo', 'folder'=>'first'], 303);

        $path = $this->home . '/state/projects.json';
        $projects = json_decode(file_get_contents($path), true, flags:JSON_THROW_ON_ERROR);
        $id = array_key_first($projects);
        $oldSlug = 'test-repo-' . substr($id, 2, 8);
        $projects[$id]['slug'] = $oldSlug;
        file_put_contents($path, json_encode($projects, JSON_THROW_ON_ERROR));

        self::assertStringContainsString('href="/?project=test-repo"', $site->request($picker));
        $site->request($picker, ['action'=>'add', 'name'=>'Test-Repo', 'folder'=>'second'], 303);
        $list = $site->request($picker);
        self::assertStringContainsString('href="/?project=test-repo"', $list);
        self::assertStringContainsString('href="/?project=test-repo-2"', $list);
        foreach (['test-repo', $oldSlug, $id] as $reference) {
            self::assertStringContainsString('data-project-name="Test Repo"', $site->request('?project=' . $reference));
        }
        self::assertStringContainsString('data-project-name="Test-Repo"', $site->request('?project=test-repo-2'));
    }

    public function testDefaultWorkspaceUsesReadOnlyPolicyForAnOverlappingProject(): void
    {
        $this->unpack();
        mkdir($this->workspace . '/protected');
        file_put_contents($this->workspace . '/protected/notes.txt', 'original');
        $site = $this->signedIn();
        $site->request('?route=projects', ['action'=>'add', 'name'=>'Protected', 'folder'=>'protected', 'mode'=>'readonly'], 303);
        self::assertStringContainsString('data-save-mode="readonly"', $site->request());
        self::assertStringNotContainsString('route=releases', $site->request('?route=projects&from=protected'));
        self::assertStringNotContainsString('route=releases', $site->request('?route=projects'));
        $site->request('?route=releases&project=protected', status:403);
        $site->request('?route=releases', status:403);
        $site->request('?route=files&operation=save_content', [
            'id'=>'protected/notes.txt', 'revision'=>hash('sha256', 'original'), 'content'=>base64_encode('changed'),
        ], 403);
        self::assertSame('original', file_get_contents($this->workspace . '/protected/notes.txt'));
    }

    public function testHostingConfigurationCanApproveSiblingRootsWithoutEnablingBrowserApprovals(): void
    {
        $this->unpack();
        $siteRoot = $this->home . '/site';
        mkdir($siteRoot);
        file_put_contents($siteRoot . '/home.txt', 'from the approved sibling');
        $site = $this->server(['FM_PROJECTS'=>json_encode(['Main site'=>$siteRoot], JSON_THROW_ON_ERROR)]);
        $site->signIn($this->password);
        $site->request('?route=database', status:302);
        self::assertStringContainsString('route=projects', $site->headers['location']);
        $list = $site->request('?route=projects');
        self::assertStringNotContainsString('Add project', $list);
        self::assertSame(1, preg_match('/href="\/(\?project=([a-z0-9-]+))"/', $list, $link));
        self::assertStringContainsString('from the approved sibling', base64_decode(json_decode(
            $site->request('?route=files&operation=get_content&id=home.txt&project=' . $link[2]), true, flags:JSON_THROW_ON_ERROR
        )['content']));
        self::assertSame(1, preg_match('/name="csrf" value="([a-f0-9]+)"/', $list, $token));
        $site->csrf = $token[1];
        $site->request('?route=projects', ['action'=>'add', 'name'=>'Another', 'folder'=>'.'], 403);
        $site->request('?route=projects', ['browseWorkspace'=>'1'], 403);
        $site->request('?route=projects', ['action'=>'update', 'id'=>$link[2], 'name'=>'Another', 'folder'=>'.'], 403);
    }

    public function testEditingPreservesLinksAndInvalidatesOldTabsOnlyAfterRootChanges(): void
    {
        $this->unpack();
        foreach (['first', 'second'] as $folder) {
            mkdir($this->workspace . '/' . $folder);
            file_put_contents($this->workspace . '/' . $folder . '/notes.txt', 'same contents');
        }
        $site = $this->signedIn();
        $pickerToken = $site->csrf;
        $picker = '?route=projects';
        $site->request($picker, ['action'=>'add', 'name'=>'First', 'folder'=>'first'], 303);
        self::assertSame(1, preg_match('/href="\/(\?project=([a-z0-9-]+))"/', $site->request($picker), $link));
        $id = $link[2];
        $revision = function (string $name, string $folder) use ($site, $picker, $id): string {
            $form = $site->request($picker . '&edit=' . $id);
            self::assertStringContainsString('name="name" maxlength="80" required value="' . $name . '"', $form);
            self::assertStringContainsString('placeholder="sites/example" value="' . $folder . '"', $form);
            self::assertSame(1, preg_match('/name="revision" value="([a-f0-9]{64})"/', $form, $match));
            return $match[1];
        };
        $token = function () use ($site, $link): string {
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $site->request($link[1]), $match));
            return $match[1];
        };
        $originalToken = $token();
        $originalRevision = $revision('First', 'first');
        $update = function (string $name, string $folder, string $revision, int $status = 303) use ($site, $pickerToken, $picker, $id): void {
            $site->csrf = $pickerToken;
            $site->request($picker, ['action'=>'update', 'id'=>$id] + compact('name', 'folder', 'revision'), $status);
        };
        $update('Renamed', 'first', $originalRevision);
        self::assertSame($originalToken, $token());
        $update('Stale edit', 'second', $originalRevision, 409);
        $renamedRevision = $revision('Renamed', 'first');
        $update('Renamed', '../outside', $renamedRevision, 400);
        self::assertSame($originalToken, $token());

        $status = '?route=session&project=' . $id;
        $before = json_decode($site->request($status), true, flags:JSON_THROW_ON_ERROR);
        $save = '?route=files&operation=save_content&project=' . $id;
        $fields = ['id'=>'notes.txt', 'revision'=>hash('sha256', 'same contents'), 'content'=>base64_encode('saved')];
        $update('Renamed', 'second', $renamedRevision);
        $site->csrf = $originalToken;
        $site->request($save, $fields, 403);
        self::assertSame('same contents', file_get_contents($this->workspace . '/second/notes.txt'));
        $after = json_decode($site->request($status), true, flags:JSON_THROW_ON_ERROR);
        self::assertNotSame($before['scope'], $after['scope']);
        $secondToken = $token();
        self::assertNotSame($originalToken, $secondToken);

        $update('Renamed', 'first', $revision('Renamed', 'second'));
        $site->csrf = $originalToken;
        $site->request($save, $fields, 403);
        self::assertSame('same contents', file_get_contents($this->workspace . '/first/notes.txt'));
        $site->csrf = $token();
        $site->request($save, $fields);
        self::assertSame('saved', file_get_contents($this->workspace . '/first/notes.txt'));
        self::assertSame('same contents', file_get_contents($this->workspace . '/second/notes.txt'));
    }
}
