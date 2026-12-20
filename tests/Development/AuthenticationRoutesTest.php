<?php
declare(strict_types=1);

/** Exercise local URL routing without relying on the optional system terminal. */
use Tests\SiteTest;

final class AuthenticationRoutesTest extends SiteTest
{
    public function testLocalWorkspaceDefaultsToDocumentRoot(): void
    {
        $site = $this->server(['FILEMAGICIAN_ROOT'=>''], router:realpath(self::PROJECT . '/tools/dev-router.php'));
        $page = $site->login($this->password, 'login');
        self::assertStringContainsString('data-workspace-root="' . htmlspecialchars(realpath($this->root)) . '"', $page);
        self::assertContains('images', array_column($site->files('get_node', ['id'=>'/']), 'id'));
        $site->request('logout', [], 302);
    }

    public function testCleanLoginRecoveryAndLogoutPaths(): void
    {
        $site = $this->server(router: realpath(self::PROJECT . '/tools/dev-router.php'));
        $site->request(status: 302);
        self::assertSame('/login?back=.%2F', $site->headers['location']);

        $login = $site->request('login');
        self::assertStringContainsString('action="/login"', $login);
        self::assertStringContainsString('href="/forgot-password"', $login);
        $site->request('assets/css/style.css');
        $site->request('auth/login', status: 307);
        self::assertSame('/login', $site->headers['location']);
        foreach (['missing', 'some/nested/page', 'login.php', 'index.php', '?route=missing'] as $path) {
            $page = $site->request($path, status: 404);
            self::assertStringContainsString('<h1>Page not found</h1>', $page);
            self::assertStringContainsString('href="/assets/css/style.css"', $page);
            self::assertArrayNotHasKey('location', $site->headers);
            self::assertArrayNotHasKey('x-powered-by', $site->headers);
        }
        self::assertStringContainsString('action="/login"', $site->request('?route=login'));
        self::assertStringContainsString('href="/login"', $site->request('forgot-password'));
        foreach (['missing.png', 'missing.jpg', 'missing.js', 'missing.css', 'assets/missing'] as $path) {
            self::assertSame('', $site->request($path, status: 404));
            self::assertStringStartsWith('text/plain', $site->headers['content-type']);
        }
        $site->request('_dev/terminal-auth', [], 404);

        $home = $site->login($this->password, 'login');
        self::assertStringContainsString('action="/logout"', $home);
        self::assertStringNotContainsString('id="systemMode"', $home);
        $site->request('logout', status: 405);
        $csrf = $site->csrf;
        $site->csrf = '';
        $site->request('logout', [], 403);
        $site->csrf = $csrf;
        $site->request('?route=logout', [], 302);
        $site->login($this->password, 'login');
        $site->request();
        $site->request('logout', [], 302);
        self::assertSame('/login', $site->headers['location']);
    }

    public function testExpiredSessionReturnsToLocalImageEditor(): void
    {
        $site = $this->server(router: realpath(self::PROJECT . '/tools/dev-router.php'));
        $site->login($this->password, 'login');
        $session = $this->home . '/sess_' . explode('=', $site->cookie, 2)[1];
        file_put_contents($session,
            preg_replace('/last\|i:\d+;/', 'last|i:1;', file_get_contents($session)));

        $image = '?route=image&image=' . rawurlencode('scratch/Edited + copy.png') . '&settings=image';
        $back = '/image/scratch/Edited%20%2B%20copy.png?settings=image';
        $site->request($image . '&extra=discard', status: 302);
        self::assertSame('/login?back=' . rawurlencode($back), $site->headers['location']);
        $form = $site->request(ltrim($site->headers['location'], '/'));
        self::assertStringContainsString('name="back" value="' . htmlspecialchars($back) . '"', $form);
        $site->request('login', ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password, 'back'=>$back], 302);
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('Image editor', $site->request($image));
        self::assertStringContainsString('Image editor', $site->request('image/scratch/Edited%20%2B%20copy.png'));
    }

    public function testSettingsDrawerKeepsItsDestinationAfterSignIn(): void
    {
        foreach (['?settings=json'=>'?settings=json', 'files/scratch/readme.txt?settings=image'=>'files/scratch/readme.txt?settings=image', 'server/history?settings=shortcuts'=>'server/history?settings=shortcuts'] as $path => $destination) {
            $site = $this->server(router: realpath(self::PROJECT . '/tools/dev-router.php'));
            $site->request($path, status: 302);
            self::assertSame('/login?back=' . rawurlencode('/' . $destination), $site->headers['location']);
            $site->request('login', ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password, 'back'=>'/' . $destination], 302);
            self::assertSame('/' . $destination, $site->headers['location']);
            self::assertStringContainsString('id="settingsDrawer"', $site->request($path));
        }
    }

    public function testReviewLinkSurvivesSignIn(): void
    {
        $site = $this->server(router:realpath(self::PROJECT . '/tools/dev-router.php'));
        $checkpoint = str_repeat('a', 32);
        $site->request('review/scratch%2Fnotes.js?checkpoint=' . $checkpoint . '&line=123', status:302);
        $back = '/review/scratch/notes.js?checkpoint=' . $checkpoint . '&line=123';
        self::assertSame('/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->request('login', ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password, 'back'=>$back], 302);
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('src="/assets/js/manager.js"', $site->request('review/scratch%2Fnotes.js?line=123'));
        self::assertStringContainsString('src="/assets/js/manager.js"', $site->request('review/scratch/notes.js'));
        $site->request('review/%2E%2E%2Fnotes.js', status:404);
    }

    public function testWorkspaceItemLinkSurvivesSignIn(): void
    {
        $site = $this->server(router: realpath(self::PROJECT . '/tools/dev-router.php'));
        $path = 'files/scratch/' . rawurlencode('space + 日本語.txt');
        $site->request($path, status:302);
        $back = '/' . $path;
        self::assertSame('/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->request('login', ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password, 'back'=>$back], 302);
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('src="/assets/js/manager.js"', $site->request($path));
    }
}
