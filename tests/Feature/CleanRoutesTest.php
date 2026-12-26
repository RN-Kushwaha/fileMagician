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
        $page = $site->request('login');
        self::assertStringContainsString('action="' . $prefix . '/login"', $page);
        $home = $site->login($this->password, 'login');
        self::assertStringContainsString('data-clean-routes="1"', $home);
        self::assertStringContainsString('data-route-base="' . $prefix . '/"', $home);
        self::assertStringContainsString('action="' . $prefix . '/logout"', $home);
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
        $back = $prefix . '/' . $path;
        $site->request($path . '&password=ignored', status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('id="workspaceDatabase"', $site->request($path));
    }
    #[DataProvider('prefixes')]
    public function testDatabaseRowActionLinkSurvivesSignIn(string $prefix): void
    {
        $app = $this->unpack(rawurldecode(ltrim($prefix, '/')));
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>$prefix],
            prefix:ltrim($prefix, '/') . ($prefix ? '/' : ''), router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $id = rawurlencode('["North & West","9007199254740999"]');
        $path = 'database?db=site_db&table=users&id=' . $id . '&action=edit';
        $back = $prefix . '/' . $path;
        $site->request($path, status:302);
        self::assertSame($prefix . '/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('id="dbRowDialog"', $site->request($path));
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
            $target = $prefix . '/?panel=source';
            $site->request('?panel=source', status:302);
            self::assertSame($prefix . ($clean ? '/login?back=' : '/?route=login&back=') . rawurlencode($target), $site->headers['location']);
            $site->signIn($this->password, ['back'=>$target], $clean ? 'login' : '?route=login');
            self::assertSame($target, $site->headers['location']);
            foreach (['bookmarks', 'terminal'] as $panel) {
                $back = $prefix . '/?panel=' . $panel;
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
