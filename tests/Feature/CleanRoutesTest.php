<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

final class CleanRoutesTest extends SiteTest
{
    public static function prefixes(): array { return [[''], ['/manager'], ['/manager%20space']]; }

    #[DataProvider('prefixes')]
    public function testCleanRoutesAndQueryFallback(string $prefix): void
    {
        file_put_contents($this->workspace . '/scratch/example #%.php', '<?php echo 42;');
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix], prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''),
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $site->request('image?image=scratch%2Ftest.png', status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($prefix . '/image/scratch/test.png'), $site->headers['location']);
        $site->request('mail/test?folder=scratch', status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($prefix . '/mail/test?folder=scratch'), $site->headers['location']);
        $id = str_repeat('b',32);
        $options = 'folder=scratch&panel=testing&mode=source&preview=mobile';
        $editor = "mail/templates/edit/$id?$options";
        $bookmark = "mail/templates?template=$id&$options";
        $back = $prefix . '/' . $editor;
        foreach ([$editor, $bookmark] as $link) {
            $site->request($link . '&recipient=private', status:302);
            self::assertSame($prefix . '/login?back=' . rawurlencode($back), $site->headers['location']);
        }
        $site->request('mail/templates/edit/invalid', status:404);
        $site->request("mail/templates/edit/$id/extra", status:404);
        $site->request('mail/templates?template=../private&panel=settings&preview=mobile', status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($prefix . '/mail/templates'), $site->headers['location']);
        $workspace = '?workspace=' . str_repeat('a', 32);
        $site->request('releases' . $workspace, status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($prefix . '/projects/releases/workspace/' . str_repeat('a',32)), $site->headers['location']);
        $page = $site->request('login');
        self::assertStringContainsString('action="' . $prefix . '/login"', $page);
        $home = $site->login($this->password, 'login');
        $site->request($bookmark, status:302);
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('id="workspacePageHeading">Email templates</h1>', $site->request($editor . '&view=test&template=new'));
        self::assertStringContainsString('data-clean-routes="1"', $home);
        self::assertStringContainsString('data-route-base="' . $prefix . '/"', $home);
        self::assertStringContainsString('action="' . $prefix . '/logout"', $home);
        $mail = $site->request('mail/test?folder=scratch');
        self::assertStringContainsString('href="' . $prefix . '/mail/conversations?folder=scratch"', $mail);
        self::assertStringContainsString('id="workspacePageHeading">Transport test</h1>', $mail);
        self::assertStringNotContainsString('Site overview', $mail);
        self::assertStringContainsString('href="' . $prefix . '/mail/settings?folder=scratch"', $mail);
        self::assertStringContainsString('id="workspacePageHeading">Mail settings</h1>', $site->request('mail/defaults'));
        $project = $site->request('projects/new');
        self::assertStringContainsString('id="projectApproval"', $project);
        self::assertStringNotContainsString('class="projectsCatalog"', $project);
        foreach (['releases' . $workspace, '?route=releases&' . substr($workspace, 1)] as $bookmark) {
            $site->request($bookmark, status:302);
            self::assertSame($prefix . '/projects/releases/workspace/' . str_repeat('a',32), $site->headers['location']);
        }
        $releases = $site->request('projects/releases');
        self::assertStringContainsString('data-page="projects"', $releases);
        self::assertStringContainsString('Default workspace', $releases);
        self::assertStringContainsString('id="stageList"', $releases);
        $site->request('projects/releases/unknown', status:404);
        $site->request('projects/releases/invalid%2Fslug', status:404);
        $site->request('mail/unknown', status:404);
        $site->request('projects/unknown', status:404);
        $server = $site->request('server');
        self::assertStringContainsString('method="get" action="' . $prefix . '/server"', $server);
        self::assertStringNotContainsString('name="route" value="server"', $server);
        $uploads = json_decode($site->request('api/uploads?directory=scratch'), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame($prefix . '/api/download?id=scratch%2Fexample%20%23%25.php', $uploads['files'][0]['url']);
        $clean = json_decode($site->request('api/files/get_node?id=%23'), true, flags:JSON_THROW_ON_ERROR);
        $legacy = json_decode($site->request('?route=files&operation=get_node&id=%23'), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame($legacy, $clean);
        $root = json_decode($site->request('api/files/node'), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame($legacy, $root);
        $children = json_decode($site->request('api/files/get_node?id=%2F'), true, flags:JSON_THROW_ON_ERROR);
        $legacyChildren = json_decode($site->request('?route=files&operation=get_node&id=%2F'), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame($legacyChildren, $children);
        self::assertContains('scratch', array_column($children, 'text'));
        $folder = json_decode($site->request('api/files/node/scratch?id=ignored'), true, flags:JSON_THROW_ON_ERROR);
        $queryFolder = json_decode($site->request('?route=files&operation=get_node&id=scratch'), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame($queryFolder, $folder);
        $content = json_decode($site->request('api/files/content/scratch/example%20%23%25.php?id=ignored'), true, flags:JSON_THROW_ON_ERROR);
        $queryContent = json_decode($site->request('?route=files&operation=get_content&id=scratch%2Fexample%20%23%25.php'), true, flags:JSON_THROW_ON_ERROR);
        unset($content['info']['accessed'], $queryContent['info']['accessed'], $content['info']['accessedAt'], $queryContent['info']['accessedAt']);
        self::assertSame($queryContent, $content);
        self::assertSame('<?php echo 42;', base64_decode($content['content']));
        $site->request('api/files/content/scratch/missing.php', status:404);

        $site->request('api/files/get_node?route=logout&id=%23');
        $site->request('api/files/get_node/extra', status:404);
        $site->request('logout', [], 302);
        self::assertSame($prefix . '/login', $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
    }
    public function testPageDestinationsPreserveContextAndRejectInvalidSegments(): void
    {
        $app = $this->unpack('app/');
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/app'], prefix:'app/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $id = str_repeat('c',32);
        $submission = '1234567890-' . str_repeat('a',24);
        $links = [
            "builder?scope=account&site=$id&page=contact-us"=>"builder/account/sites/$id/pages/contact-us",
            'mail/templates?template=new'=>'mail/templates/new',
            'mail/templates?template=starter-form-notification'=>'mail/templates/starter-form-notification',
            "mail?submission=$submission"=>"mail/history/$submission",
            '?settings=appearance'=>'settings/appearance',
            '?settings=updates'=>'settings/updates',
            'database?db=demo&table=records&action=edit&id=23'=>'database/db/demo/tables/records/rows/23/edit',
            'database?db=demo&view=query&query=2'=>'database/db/demo/query/tabs/2',
            '?route=server&view=history'=>'server/history',
        ];
        foreach ($links as $old=>$path) {
            $site->request($old, status:302);
            self::assertSame('/app/login?back=' . rawurlencode('/app/' . $path), $site->headers['location']);
        }
        $site->signIn($this->password, ['back'=>"/app/builder/account/sites/$id/pages/contact-us?page=other"], 'login');
        self::assertSame("/app/builder/account/sites/$id/pages/contact-us", $site->headers['location']);
        foreach ($links as $old=>$path) {
            $site->request($old, status:302);
            self::assertSame('/app/' . $path, $site->headers['location']);
            $site->request($path);
        }
        foreach (['builder/pages/invalid%2Fname','builder/sites/invalid','database/db/%2E%2E','database/db/a%5Cb',
            'database/db/a%2Fb','database/db/bad%ZZ','mail/history/invalid','project/site/api/files','stage/invalid'] as $bad) {
            $site->request($bad, status:404);
        }
    }

    public function testSavedProjectReleaseBookmarksKeepTheProjectAndStagingCopy(): void
    {
        $app = $this->unpack('editor/');
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/editor',
            'FM_PROJECTS'=>json_encode(['My site'=>$this->workspace], JSON_THROW_ON_ERROR)],
            prefix:'editor/', router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $workspace = 'workspace=' . str_repeat('d', 32);
        $bookmark = 'releases?project=my-site&' . $workspace;
        $back = '/editor/projects/releases/my-site/workspace/' . str_repeat('d',32);
        $site->request($bookmark, status:302);
        self::assertSame('/editor/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        $site->request($bookmark, status:302);
        self::assertSame($back, $site->headers['location']);
        $site->request('projects/releases', status:302);
        self::assertSame('/editor/projects', $site->headers['location']);
        $site->request('projects/releases/unknown?project=my-site', status:404);
        $page = $site->request('projects/releases/my-site?project=unknown');
        self::assertStringContainsString('href="/editor/projects?from=my-site"', $page);
        self::assertStringNotContainsString('Default workspace', $page);
    }

    #[DataProvider('prefixes')]
    public function testImagePathSurvivesSignInAndRejectsInvalidPaths(string $prefix): void
    {
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix, 'FM_TEST_REJECT_ENCODED_SLASH'=>'1'],
            prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''), router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $path = 'image/scratch/Edited%20%2B%20%23%25.png';
        $back = $prefix . '/' . $path . '?settings=image';
        $site->request($path . '?settings=image&image=ignored.png', status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('Image editor', $site->request($path));
        $handle = $site->prepare('image/scratch/%2e%2e/test.png', null);
        curl_setopt($handle, CURLOPT_PATH_AS_IS, true);
        curl_exec($handle);
        self::assertSame(404, curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
        $site->request('image/scratch/bad%2Fname.png', status:404);
        $site->request('image/scratch/bad%ZZ.png', status:404);
    }
    #[DataProvider('prefixes')]
    public function testDatabaseLinkSurvivesSignIn(string $prefix): void
    {
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix],
            prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''), router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $path = 'database?db=site_db&table=Sales%20%26%20Orders&sort=Order%20ID&page=2&view=columns&dir=desc&settings=editor';
        $canonical = 'database/db/site_db/tables/Sales%20%26%20Orders/columns?sort=Order%20ID&page=2&dir=desc&settings=editor';
        $back = $prefix . '/' . $canonical;
        $site->request($path . '&password=ignored', status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        $site->request($path, status:302);
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('id="workspaceDatabase"', $site->request($canonical));
    }
    #[DataProvider('prefixes')]
    public function testDatabaseRowActionLinkSurvivesSignIn(string $prefix): void
    {
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix],
            prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''), router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $id = rawurlencode('["North & West","9007199254740999"]');
        $path = 'database?db=site_db&table=users&id=' . $id . '&action=edit';
        $canonical = 'database/db/site_db/tables/users/edit?id=' . $id;
        $back = $prefix . '/' . $canonical;
        $site->request($path, status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('id="dbRowDialog"', $site->request($canonical));
    }
    #[DataProvider('prefixes')]
    public function testReviewSignInKeepsPathAndCheckpointPair(string $prefix): void
    {
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix], prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''),
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $from = str_repeat('a', 32); $to = str_repeat('b', 40);
        $query = 'from=' . $from . '&to=' . $to . '&line=321';
        $site->request('review/scratch%2Fexample%20%23%25.php?' . $query, status:302);
        $back = $prefix . '/review/scratch/example%20%23%25.php?' . $query;
        self::assertSame($prefix . '/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('data-route-config=', $site->request('review/scratch/example%20%23%25.php?' . $query));
        $site->request('review/scratch%2F%2E%2E%2Fexample.php', status:404);
    }

    public function testQueryReviewSignInKeepsPosition(): void
    {
        $this->unpack('manager space');
        $site = $this->server(prefix:'manager%20space/');
        $query = '?review=scratch%2Fexample%20%23.php&line=123';
        $site->request($query, status:302);
        $back = '/manager%20space/' . $query;
        self::assertSame('/manager%20space/?route=login&back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], '?route=login');
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('data-clean-routes="0"', $site->request($query));
    }

    public function testEncodedSubfolderWorksWithoutRewrites(): void
    {
        $this->unpack('manager space');
        $site = $this->server(prefix:'manager%20space/');
        $site->request(status:302);
        self::assertSame('/manager%20space/?route=login&back=.%2F', $site->headers['location']);
        $site->login($this->password);
        $body = $site->request('?route=files&operation=get_node&id=%2F');
        self::assertContains('scratch', array_column(json_decode($body, true, flags:JSON_THROW_ON_ERROR), 'text'));
    }

    #[DataProvider('prefixes')]
    public function testWorkspacePanelSurvivesSignIn(string $prefix): void
    {
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        foreach ([false, true] as $clean) {
            $settings = ['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix];
            if (!$clean) $settings['FM_TEST_NO_REWRITE_FLAG'] = '1';
            $site = $this->server($settings, prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''),
                router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
            $target = $prefix . ($clean ? '/source' : '/?panel=source');
            $site->request('?panel=source', status:302);
            self::assertSame($prefix . ($clean ? '/login?back=' : '/?route=login&back=') . rawurlencode($target), $site->headers['location']);
            $site->signIn($this->password, ['back'=>$target], $clean ? 'login' : '?route=login');
            self::assertSame($target, $site->headers['location']);
            foreach (['bookmarks', 'terminal'] as $panel) {
                $back = $prefix . ($clean ? '/' : '/?panel=') . $panel;
                $site->request(($clean ? 'login' : '?route=login') . ($clean ? '?' : '&') . 'back=' . rawurlencode($back), status:302);
                self::assertSame($back, $site->headers['location']);
            }
        }
    }

    #[DataProvider('prefixes')]
    public function testPrettyServerSectionBackIsCanonicalizedWhenUsingFallback(string $prefix): void
    {
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix, 'FM_TEST_NO_REWRITE_FLAG'=>'1'],
            prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''), router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $back = $prefix . '/server/history?settings=shortcuts';
        $target = $prefix . '/?route=server&view=history&settings=shortcuts';
        $form = $site->request('?route=login&back=' . rawurlencode($back));
        self::assertStringContainsString('name="back" value="' . htmlspecialchars($target) . '"', $form);
        $site->signIn($this->password, ['back'=>$back]);
        self::assertSame($target, $site->headers['location']);
        self::assertStringContainsString('data-activity-view="history"', $site->request('?route=server&view=history'));
    }

    public function testEquivalentPercentEncodingInSubfolder(): void
    {
        $app = $this->unpack('mé');
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/m%c3%a9'], prefix:'m%c3%a9/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $site->request(status:302);
        self::assertSame('/m%C3%A9/login?back=.%2F', $site->headers['location']);
        $back = '/m%c3%a9/image/scratch/test.png?settings=image';
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame('/m%C3%A9/image/scratch/test.png?settings=image', $site->headers['location']);
    }

}
