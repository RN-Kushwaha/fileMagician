<?php
declare(strict_types=1);

/**
 * Exercise account configuration, transport policy, session expiry, throttling and
 * request authorization through the public entry point.
 */
use Tests\SiteTest;
use Tests\Client;

final class AuthenticationTest extends SiteTest
{
    public function testDevelopmentRouterServesPublicLogo(): void
    {
        $router = getenv('FM_TEST_RELEASE') === '1' ? null : realpath(self::PROJECT . '/tools/dev-router.php');
        $client = $this->server(router:$router);
        $logo = $this->assetPath($this->root,'img/logo.png');
        self::assertSame(file_get_contents(self::PROJECT . '/public/images/logo.png'), $client->request($logo));
        $client->request(dirname($logo) . '/missing.png', status:404);
    }

    public function testServerInformationRequiresSignInAndSupportsSearch(): void
    {
        $client = $this->server();
        $client->request('?route=server', status:302);
        $client->login($this->password);
        $page = $client->request('?route=server');
        self::assertStringContainsString('Server information', $page);
        self::assertStringContainsString(PHP_VERSION, $page);
        self::assertStringContainsString('Loaded extensions', $page);
        self::assertStringContainsString('memory_limit', $page);
        $filtered = $client->request('?route=server&q=memory_limit');
        self::assertStringContainsString('memory_limit', $filtered);
        self::assertStringNotContainsString('<strong>session</strong>', $filtered);
        $client->request('?route=server&q%5B%5D=x', status:400);
        self::assertStringContainsString('does not support per-directory configuration', $page);
        $token = $client->csrf;
        $client->csrf = '';
        $client->request('?route=server', ['directive'=>'memory_limit','value'=>'128M','action'=>'save'], 403);
        $client->csrf = $token;
        $client->request('?route=server', ['directive'=>'memory_limit','value'=>'128M','action'=>'save'], 400);
    }

    public function testBackRejectsExternalAndNonPageDestinations(): void
    {
        $client = $this->server();
        $client->login($this->password);
        foreach ([
            'https://example.invalid/', '//example.invalid/', '/\\example.invalid/',
            'javascript:alert(1)', '%2f%2fexample.invalid', '/elsewhere/',
            './../', "./\r\nLocation: https://example.invalid",
            './?route=logout', './?route=download&id=private.txt', './?route=files&operation=get_node',
            './?route=image&image[]=scratch/test.png', './?route=image&image=../private.png',
            './?route=image&image=name%0D%0Aheader.png', str_repeat('x', 8193),
        ] as $back) {
            $client->request('?route=login&back=' . rawurlencode($back), status:302);
            self::assertSame('./', $client->headers['location']);
        }
        $client->request('?route=login&back[]=invalid', status:302);
        self::assertSame('./', $client->headers['location']);

        $client->cookie = '';
        $client->signIn($this->password, ['back'=>'//example.invalid/']);
        self::assertSame('./', $client->headers['location']);
        $client->cookie = '';
        $client->request('?route=files&operation=save_content', ['id'=>'private.txt'], 302);
        self::assertSame('/?route=login', $client->headers['location']);
    }
    public function testRememberedSessionSurvivesIdleTimeout(): void
    {
        $client = $this->server();
        $client->signIn($this->password, ['remember'=>'1']);
        self::assertSame(1, preg_match('/Max-Age=(\d+)/', $client->headers['set-cookie'], $match));
        self::assertGreaterThanOrEqual(86395, (int)$match[1]);
        self::assertLessThanOrEqual(86400, (int)$match[1]);
        $client->request();
        $file = $this->home . '/sess_' . explode('=', $client->cookie)[1];
        $session = file_get_contents($file);
        file_put_contents($file, preg_replace('/last\|i:\d+;/', 'last|i:1;', $session));
        $client->request();
        file_put_contents($file, preg_replace('/started\|i:\d+;/', 'started|i:1;', $session));
        $client->request(status:302);
    }

    public function testSessionStatusChecksWithoutRenewingAndKeepAliveRequiresCsrf(): void
    {
        $route = '?route=session';
        $client = $this->signedIn();
        $now = time();
        $seen = $now - 1800;
        $file = $this->home . '/sess_' . explode('=', $client->cookie)[1];
        $session = preg_replace('/last\|i:\d+;/', "last|i:$seen;", file_get_contents($file));
        file_put_contents($file, $session);
        if (is_file($this->home . '/state/system.sqlite')) {
            $db = new PDO('sqlite:' . $this->home . '/state/system.sqlite');
            $db->exec("UPDATE sessions SET seen=$seen");
        }

        $before = json_decode($client->request($route), true);
        self::assertSame($seen + 3600, $before['deadline']);
        self::assertTrue($before['renewable']);
        self::assertSame($client->csrf, $before['csrf']);
        $csrf = $client->csrf;
        $path = $this->workspace . '/draft.txt';
        file_put_contents($path, 'original');
        foreach (['', 'invalid'] as $invalidToken) {
            $client->csrf = $invalidToken;
            $client->request($route, ['keep'=>'1'], 403);
            $client->request('?route=files&operation=save_content', [
                'id'=>'draft.txt', 'content'=>base64_encode('changed'), 'revision'=>hash_file('sha256', $path),
            ], 403);
            self::assertSame('original', file_get_contents($path));
            self::assertSame($before['deadline'], json_decode($client->request($route), true)['deadline']);
        }
        $client->csrf = $csrf;
        $after = json_decode($client->request($route, ['keep'=>'1']), true);
        self::assertSame($after['serverTime'] + 3600, $after['deadline']);

        $started = $now - 28700;
        file_put_contents($file, preg_replace('/started\|i:\d+;/', "started|i:$started;", file_get_contents($file)));
        if (isset($db)) $db->exec("UPDATE sessions SET started=$started");
        $capped = json_decode($client->request($route, ['keep'=>'1']), true);
        self::assertFalse($capped['renewable']);
        self::assertSame($started + 28800, $capped['deadline']);
        $started -= 101;
        file_put_contents($file, preg_replace('/started\|i:\d+;/', "started|i:$started;", file_get_contents($file)));
        if (isset($db)) $db->exec("UPDATE sessions SET started=$started");
        $client->request($route, ['keep'=>'1'], 401);
    }

    public function testEnvironmentAccountCanFindBackupCodeGuidance(): void
    {
        $client = $this->signedIn();
        self::assertStringContainsString('>Backup codes</a>', $client->request());
        $client->request('?route=backupCodes', status:404);
        $client->request('backup-codes', status:404);
        $route = '?route=settings&section=backup';
        $drawer = $client->prepare($route, null);
        curl_setopt($drawer, CURLOPT_HTTPHEADER, ['X-FM-View: workspace']);
        $page = curl_exec($drawer);
        self::assertSame(200, curl_getinfo($drawer, CURLINFO_RESPONSE_CODE));
        self::assertStringContainsString('This sign-in uses credentials from the server configuration.', $page);
        self::assertStringNotContainsString('Generate backup codes', $page);
        $write = $client->prepare($route, ['action'=>'replace']);
        curl_setopt($write, CURLOPT_HTTPHEADER, ['X-FM-View: backup-codes', 'X-CSRF-Token: ' . $client->csrf]);
        curl_exec($write);
        self::assertSame(403, curl_getinfo($write, CURLINFO_RESPONSE_CODE));
    }

    public function testPrivateRecoveryCodeResetsPasswordAndRevokesSession(): void
    {
        mkdir($this->home . '/state', 0700);
        file_put_contents($this->home . '/state/account.json',
            json_encode(['email'=>self::EMAIL, 'hash'=>password_hash($this->password, PASSWORD_DEFAULT)]));
        $client = $this->server(['FM_ROOT'=>$this->workspace, 'FM_STATE'=>$this->home . '/state'], hosting:true);
        $client->login($this->password);
        $recovery = new Client($client->url);
        $route = '?route=login&recover=1';
        $form = $recovery->request($route);
        self::assertSame(1, preg_match('/name="token" value="([a-f0-9]{64})"/', $form, $match));
        $path = glob($this->home . '/state/recovery-code-*.txt')[0];
        self::assertMatchesRegularExpression('/^recovery-code-[a-f0-9]{32}\.txt$/D', basename($path));
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertStringNotContainsString(basename($path), $form);
        $recovery->request('state/' . basename($path), status:404);
        $code = explode("\n", file_get_contents($path))[0];
        self::assertStringNotContainsString($code, $form);
        $password = bin2hex(random_bytes(16));
        $fields = ['reset'=>'y', 'password'=>$password, 'confirm'=>$password, 'token'=>$match[1]];
        $recovery->request($route, $fields + ['code'=>'invalid'], 403);
        $recovery->request($route, $fields + ['code'=>$code], 303);
        self::assertFileDoesNotExist($path);
        $client->request(status:302);
        $recovery->request($route, $fields + ['code'=>$code], 403);
        $recovery->login($password);
    }
    public function testTerminalRequiresTrustedServerConfiguration(): void
    {
        $notesPlayers = ' https://www.youtube-nocookie.com https://player.vimeo.com';
        foreach ([null, 'http://shell.example.test/', 'https://user@console.example.test/',
            'https://shell.example.test/?token=secret', 'https://127.0.0.1:9443/', 'https://127.1/',
            "https://shell.example.test/; script-src *", 'javascript:alert(1)'] as $url) {
            $client = $this->server(['FM_TERMINAL_URL'=>$url ?? '']);
            $home = $client->login($this->password);
            self::assertStringNotContainsString('id="systemMode"', $home);
            self::assertStringContainsString("frame-src 'self'" . $notesPlayers . ';', $client->headers['content-security-policy']);
        }
        $url = 'https://shell.example.test:8443/terminal/';
        $client = $this->server(['FM_TERMINAL_URL'=>$url]);
        self::assertStringNotContainsString($url, $client->request('?route=login'));
        self::assertStringContainsString("frame-src 'self';", $client->headers['content-security-policy']);
        $home = $client->login($this->password);
        self::assertStringContainsString('id="systemMode"', $home);
        self::assertStringContainsString('href="' . $url . '"', $home);
        self::assertStringContainsString("frame-src 'self' https://shell.example.test:8443" . $notesPlayers . ';', $client->headers['content-security-policy']);
        $client->request('?route=terminal', status:404);
    }

    public function testIncompleteSettingsDisableLoginAndSetup(): void
    {
        $hash = $this->env['FM_PASSWORD_HASH'];
        foreach ([['',''], ['', $hash], ['bad',$hash], [self::EMAIL,''], [self::EMAIL,'invalid']] as [$email,$value]) {
            $client = $this->server(['FM_EMAIL'=>$email,'FM_PASSWORD_HASH'=>$value]);
            $body = $client->request('?route=login', ['signin'=>'y'], 503);
            self::assertStringContainsString('Sign-in is disabled', $body);
            self::assertStringNotContainsString('type="password"', $body);
        }
    }

    public function testHttpsAndCookies(): void
    {
        $router = $this->home . '/transport.php';
        file_put_contents($router, <<<'ROUTER'
<?php
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
if (isset($_GET['secure'])) $_SERVER['HTTPS'] = 'on';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
ROUTER);
        $client = $this->server(router: $router);
        $client->request('?route=login', status: 403);
        $client->request('?route=login&secure=1');
        foreach (['secure','httponly','samesite=strict'] as $flag) {
            self::assertStringContainsString($flag, strtolower($client->headers['set-cookie']));
        }
        self::assertArrayNotHasKey('x-powered-by', $client->headers);
        self::assertStringContainsString('no-store', $client->headers['cache-control']);
        self::assertStringContainsString("object-src 'none'", $client->headers['content-security-policy']);
    }

    public function testRoutesAuthenticationAndCsrf(): void
    {
        $client = $this->server();
        foreach (['','?route=files&operation=get_node','?route=uploads','?route=image','?route=imageNew','?route=download&id=private.txt'] as $path) {
            $client->request($path, status:302);
            $back = match ($path) {
                '' => './',
                '?route=image', '?route=imageNew' => '/?route=imageNew',
                default => null,
            };
            self::assertSame('/?route=login' . ($back === null ? '' : '&back=' . rawurlencode($back)), $client->headers['location']);
        }
        $guest = $client->cookie;
        $login = $client->request('?route=login');
        $favicon = $this->assetPath($this->root,'img/favicon-32x32.png');
        self::assertStringContainsString($this->assetPath($this->root,'css/style.css'), $login);
        self::assertMatchesRegularExpression('~href="/?' . preg_quote($favicon, '~') . '"~', $login);
        self::assertStringNotContainsString('.php', $login);
        foreach ([[self::EMAIL, 'wrong'], ['other@example.test', $this->password]] as [$email, $password]) {
            $result = $client->signIn($password, ['email'=>$email], status:200);
            self::assertStringContainsString('Invalid email or password', $result);
            $client->request(status:302);
        }
        $home = $client->login($this->password);
        self::assertNotSame($guest, $client->cookie);
        self::assertStringContainsString('id="fileTree"', $home);
        self::assertMatchesRegularExpression('~href="/?' . preg_quote($favicon, '~') . '"~', $home);
        self::assertMatchesRegularExpression('~href="/?' . preg_quote($favicon, '~') . '"~', $client->request('?route=imageNew'));
        self::assertStringNotContainsString('.php', $home);
        self::assertStringNotContainsString(PHP_VERSION, $home);
        foreach (['assets/css/style.css','assets/js/manager.js','assets/js/image.js','assets/js/ace.js',
            'assets/js/ace-web.js','assets/js/ace-php.js','assets/js/ace-code.js','favicon.ico','images/logo.png'] as $path) {
            if (str_starts_with($path, 'assets/')) $path = $this->assetPath($this->root,substr($path,7));
            if ($path === 'images/logo.png') $path = $this->assetPath($this->root,'img/logo.png');
            self::assertSame(file_get_contents($this->root . '/' . $path), $client->request($path));
        }
        foreach (['index.php','login.php','git.php','file.php','?route=unknown','?route[]=files','scratch/hello.txt'] as $path) {
            $client->request($path, status:404);
        }
        $client->request('?route=files&operation=create_node', status:405);
        $client->request('?route=logout', status:405);
        $key = $client->csrf;
        $client->csrf = '';
        foreach (['files&operation=create_node','uploads','logout'] as $route) {
            $client->request('?route=' . $route, [], 403);
        }
        $client->csrf = $key;
        $cookie = $client->cookie;
        $client->request('?route=logout', [], 302);
        $client->cookie = $cookie;
        $client->request(status:302);
    }

    public function testExpiryAndCredentialChanges(): void
    {
        foreach (['last', 'started'] as $field) {
            $client = $this->signedIn();
            $file = $this->home . '/sess_' . explode('=', $client->cookie)[1];
            $session = preg_replace('/' . $field . '\|i:\d+;/', $field . '|i:1;', file_get_contents($file), -1, $count);
            self::assertSame(1, $count);
            file_put_contents($file, $session);
            $client->request(status:302);
        }
        foreach ([['FM_EMAIL'=>'changed@example.test'], ['FM_PASSWORD_HASH'=>password_hash('changed',PASSWORD_DEFAULT)]] as $changed) {
            $session = $this->signedIn()->cookie;
            $same = $this->server();
            $same->cookie = $session;
            $same->request();
            $other = $this->server($changed);
            $other->cookie = $session;
            $other->request(status:302);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['0'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['1'])]
    public function testLoginLimitSpansCookiesAndExpires(string $sqlite): void
    {
        $client = $this->server(['FM_SQLITE'=>$sqlite]);
        $login = $client->request('?route=login');
        self::assertSame(1, preg_match('/name="loginCsrf" value="([a-f0-9]+)"/', $login, $token));
        $client->cookie = '';
        $credentials = ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password];
        $client->request('?route=login', $credentials + ['loginCsrf'=>$token[1]], 403);
        $client->request('?route=login', $credentials, 403);
        for ($i = 0; $i < 5; ++$i) {
            $client->cookie = '';
            $client->signIn('invalid', status:200);
        }
        $client->signIn($this->password, status:429);
        self::assertGreaterThan(0, (int)$client->headers['retry-after']);
        if ($sqlite === '1') {
            self::assertFileDoesNotExist($this->home . '/state/login.json');
            $db = new PDO('sqlite:' . $this->home . '/state/system.sqlite');
            self::assertSame(1,$db->exec("UPDATE settings SET value='[1,2,3,4,5]' WHERE name='limits.login'"));
        } else {
            self::assertSame(0600, fileperms($this->home . '/state/login.json') & 0777);
            file_put_contents($this->home . '/state/login.json', '[1,2,3,4,5]');
        }
        $client->login($this->password);
    }
}
