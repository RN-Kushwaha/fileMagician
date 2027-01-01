<?php
declare(strict_types=1);

/** Exercise local URL routing without relying on the optional system terminal. */
use Tests\SiteTest;

final class AuthenticationRoutesTest extends SiteTest
{
    public function testNewCanvasLinkSurvivesSignIn(): void
    {
        $site = $this->server(router:realpath(self::PROJECT . '/tools/dev-router.php'));
        $site->request('image/new', status:302);
        self::assertSame('/login?back=' . rawurlencode('/image/new'), $site->headers['location']);
        $site->signIn($this->password, ['back'=>'/image/new'], 'login');
        self::assertSame('/image/new', $site->headers['location']);
        self::assertStringContainsString('id="newCanvasForm"', $site->request('image/new'));
        $site->request('image?directory=%2F', status:302);
        self::assertSame('/image/new', $site->headers['location']);
    }

    public function testLocalFirstRunAndRecoveryUsePersistentAccount(): void
    {
        $state = $this->home . '/state';
        $options = ['FM_STATE'=>$state, 'FM_DEV_HOME'=>$this->home];
        $router = realpath(self::PROJECT . '/tools/dev-router.php');
        $site = $this->server($options, hosting:true, router:$router);
        $token = static function (string $form): string {
            self::assertSame(1, preg_match('/name="token" value="([a-f0-9]+)"/', $form, $match));
            return $match[1];
        };
        $firstRun = $site->request('login');
        self::assertStringContainsString('Create your account', $firstRun);
        self::assertStringNotContainsString('id="setupCode"', $firstRun);
        self::assertSame([], glob($state . '/setup-code-*.txt'));
        $fields = ['create'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password, 'confirm'=>$this->password,
            'workspaceMode'=>'folder', 'workspaceFolder'=>'workspace'];
        $site->request('login', $fields, 403);
        $setupToken = $token($firstRun);
        $folders = $site->request('login', ['token'=>$setupToken, 'browseWorkspace'=>'1', 'workspaceFolder'=>'']);
        self::assertContains('workspace', json_decode($folders, true, flags:JSON_THROW_ON_ERROR)['folders']);
        $created = $site->request('login', ['token'=>$setupToken] + $fields, 201);
        self::assertSame(1, preg_match('/id="setupBackupCodes"[^>]*>([^<]+)<\/textarea>/', $created, $codes));
        self::assertFileDoesNotExist($state . '/account.json');
        self::assertFileExists($state . '/users.sqlite');

        $restarted = $this->server($options, hosting:true, router:$router);
        $login = $restarted->request('login');
        self::assertStringContainsString('name="signin"', $login);
        self::assertStringNotContainsString('id="setupCode"', $login);
        $restarted->login($this->password, 'login');
        $restarted->request('logout', [], 302);

        $useBackup = 'replacement-password-for-backup-test';
        $restarted->request('forgot-password', [
            'reset'=>'y', 'token'=>$token($restarted->request('forgot-password')),
            'code'=>explode("\n", trim($codes[1]))[0], 'password'=>$useBackup, 'confirm'=>$useBackup,
        ], 303);
        $restarted->login($useBackup, 'login');
        $restarted->request('logout', [], 302);

        $recoveryForm = $restarted->request('forgot-password');
        self::assertStringContainsString(htmlspecialchars(realpath($state)), $recoveryForm);
        $codeFile = glob($state . '/recovery-code-*.txt')[0];
        $temporaryPassword = 'replacement-password-for-file-test';
        $restarted->request('forgot-password', [
            'reset'=>'y', 'token'=>$token($recoveryForm), 'code'=>strtok(file_get_contents($codeFile), "\n"),
            'password'=>$temporaryPassword, 'confirm'=>$temporaryPassword,
        ], 303);
        self::assertFileDoesNotExist($codeFile);
        $restarted->login($temporaryPassword, 'login');
    }

    public function testLocalWorkspaceDefaultsToDocumentRoot(): void
    {
        $site = $this->server(['FM_ROOT'=>''], router:realpath(self::PROJECT . '/tools/dev-router.php'));
        $page = $site->login($this->password, 'login');
        self::assertStringContainsString('data-workspace-root="' . htmlspecialchars(realpath($this->root)) . '"', $page);
        self::assertContains('images', array_column($site->files('get_node', ['id'=>'/']), 'id'));
        $site->request('logout', [], 302);
    }

    public function testCleanLoginRecoveryAndLogoutPaths(): void
    {
        $site = $this->server(['FM_TERMINAL_URL'=>''], router: realpath(self::PROJECT . '/tools/dev-router.php'));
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
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        $site->request($image, status:302);
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('Image editor', $site->request(ltrim($back, '/')));
        self::assertStringContainsString('Image editor', $site->request('image/scratch/Edited%20%2B%20copy.png'));
    }

    public function testSettingsDrawerKeepsItsDestinationAfterSignIn(): void
    {
        foreach (['?settings=json'=>'settings/json', 'files/scratch/readme.txt?settings=image'=>'files/scratch/readme.txt?settings=image', 'server/history?settings=shortcuts'=>'server/history?settings=shortcuts'] as $path => $destination) {
            $site = $this->server(router: realpath(self::PROJECT . '/tools/dev-router.php'));
            $site->request($path, status: 302);
            self::assertSame('/login?back=' . rawurlencode('/' . $destination), $site->headers['location']);
            $site->signIn($this->password, ['back'=>'/' . $destination], 'login');
            self::assertSame('/' . $destination, $site->headers['location']);
            if ($path !== $destination) {
                $site->request($path, status:302);
                self::assertSame('/' . $destination, $site->headers['location']);
            }
            self::assertStringContainsString('id="settingsDrawer"', $site->request($destination));
        }
    }

    public function testReviewLinkSurvivesSignIn(): void
    {
        $site = $this->server(router:realpath(self::PROJECT . '/tools/dev-router.php'));
        $checkpoint = str_repeat('a', 32);
        $site->request('review/scratch%2Fnotes.js?checkpoint=' . $checkpoint . '&line=123', status:302);
        $back = '/review/scratch/notes.js?checkpoint=' . $checkpoint . '&line=123';
        self::assertSame('/login?back=' . rawurlencode($back), $site->headers['location']);
        $site->signIn($this->password, ['back'=>$back], 'login');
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
        $site->signIn($this->password, ['back'=>$back], 'login');
        self::assertSame($back, $site->headers['location']);
        self::assertStringContainsString('src="/assets/js/manager.js"', $site->request($path));
    }
}
