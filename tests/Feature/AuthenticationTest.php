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
        $client = $this->server(router:realpath(self::PROJECT . '/tools/dev-router.php'));
        self::assertSame(file_get_contents(self::PROJECT . '/public/images/logo.png'), $client->request('images/logo.png'));
        $client->request('images/missing.png', status:404);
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
        $client->request('?route=login', ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password,
            'back'=>'//example.invalid/'], 302);
        self::assertSame('./', $client->headers['location']);
        $client->cookie = '';
        $client->request('?route=files&operation=save_content', ['id'=>'private.txt'], 302);
        self::assertSame('?route=login', $client->headers['location']);
    }
    public function testRememberedSessionSurvivesIdleTimeout(): void
    {
        $client = $this->server();
        $client->request('?route=login',
            ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password, 'remember'=>'1'], 302);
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

    public function testPrivateRecoveryCodeResetsPasswordAndRevokesSession(): void
    {
        mkdir($this->home . '/state', 0700);
        file_put_contents($this->home . '/state/account.json',
            json_encode(['email'=>self::EMAIL, 'hash'=>password_hash($this->password, PASSWORD_DEFAULT)]));
        $client = $this->server(['FILEMAGICIAN_ROOT'=>$this->workspace, 'FILEMAGICIAN_STATE'=>$this->home . '/state'], hosting:true);
        $client->login($this->password);
        $recovery = new Client($client->url);
        $route = '?route=login&recover=1';
        $form = $recovery->request($route);
        self::assertSame(1, preg_match('/name="token" value="([a-f0-9]{64})"/', $form, $match));
        $path = $this->home . '/state/recovery-code.txt';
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
        foreach ([null, 'http://shell.example.test/', 'https://user@console.example.test/',
            'https://shell.example.test/?token=secret', 'https://127.0.0.1:9443/', 'https://127.1/',
            "https://shell.example.test/; script-src *", 'javascript:alert(1)'] as $url) {
            $client = $this->server($url === null ? [] : ['FILEMAGICIAN_TERMINAL_URL'=>$url]);
            $home = $client->login($this->password);
            self::assertStringNotContainsString('id="systemMode"', $home);
            self::assertStringContainsString("frame-src 'self';", $client->headers['content-security-policy']);
        }
        $url = 'https://shell.example.test:8443/terminal/';
        $client = $this->server(['FILEMAGICIAN_TERMINAL_URL'=>$url]);
        self::assertStringNotContainsString($url, $client->request('?route=login'));
        self::assertStringContainsString("frame-src 'self';", $client->headers['content-security-policy']);
        $home = $client->login($this->password);
        self::assertStringContainsString('id="systemMode"', $home);
        self::assertStringContainsString('href="' . $url . '"', $home);
        self::assertStringContainsString("frame-src 'self' https://shell.example.test:8443;", $client->headers['content-security-policy']);
        $client->request('?route=terminal', status:404);
    }

    public function testIncompleteSettingsDisableLoginAndSetup(): void
    {
        $hash = $this->env['FILEMAGICIAN_PASSWORD_HASH'];
        foreach ([['',''], ['', $hash], ['bad',$hash], [self::EMAIL,''], [self::EMAIL,'invalid']] as [$email,$value]) {
            $client = $this->server(['FILEMAGICIAN_EMAIL'=>$email,'FILEMAGICIAN_PASSWORD_HASH'=>$value]);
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
        foreach (['','?route=files&operation=get_node','?route=uploads','?route=image','?route=download&id=private.txt'] as $path) {
            $client->request($path, status:302);
            self::assertSame($path === '' ? '?route=login&back=.%2F' : '?route=login', $client->headers['location']);
        }
        $guest = $client->cookie;
        $login = $client->request('?route=login');
        $assets = $this->assetDirectory($this->root);
        $icons = $assets === 'assets/' ? '' : $assets;
        self::assertStringContainsString($assets . 'css/style.css', $login);
        self::assertMatchesRegularExpression('~href="/?' . preg_quote($icons, '~') . 'favicon-32x32\.png"~', $login);
        self::assertStringNotContainsString('.php', $login);
        foreach ([[self::EMAIL, 'wrong'], ['other@example.test', $this->password]] as [$email, $password]) {
            $result = $client->request('?route=login', ['signin'=>'y','email'=>$email,'password'=>$password]);
            self::assertStringContainsString('Invalid email or password', $result);
            $client->request(status:302);
        }
        $home = $client->login($this->password);
        self::assertNotSame($guest, $client->cookie);
        self::assertStringContainsString('id="fileTree"', $home);
        self::assertMatchesRegularExpression('~href="/?' . preg_quote($icons, '~') . 'favicon-32x32\.png"~', $home);
        self::assertMatchesRegularExpression('~href="/?' . preg_quote($icons, '~') . 'favicon-32x32\.png"~', $client->request('?route=image'));
        self::assertStringNotContainsString('.php', $home);
        self::assertStringNotContainsString(PHP_VERSION, $home);
        foreach (['assets/css/style.css','assets/js/manager.js','assets/js/image.js','assets/js/ace.js',
            'assets/js/ace-web.js','assets/js/ace-php.js','assets/js/ace-code.js','favicon.ico','images/logo.png'] as $path) {
            if (str_starts_with($path, 'assets/')) $path = $assets . substr($path, 7);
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
        foreach ([['FILEMAGICIAN_EMAIL'=>'changed@example.test'], ['FILEMAGICIAN_PASSWORD_HASH'=>password_hash('changed',PASSWORD_DEFAULT)]] as $changed) {
            $session = $this->signedIn()->cookie;
            $same = $this->server();
            $same->cookie = $session;
            $same->request();
            $other = $this->server($changed);
            $other->cookie = $session;
            $other->request(status:302);
        }
    }

    public function testLoginLimitSpansCookiesAndExpires(): void
    {
        $client = $this->server();
        for ($i = 0; $i < 5; ++$i) {
            $client->cookie = '';
            $client->request('?route=login', ['signin'=>'y','email'=>self::EMAIL,'password'=>'invalid']);
        }
        $client->request('?route=login', ['signin'=>'y','email'=>self::EMAIL,'password'=>$this->password], 429);
        self::assertGreaterThan(0, (int)$client->headers['retry-after']);
        file_put_contents($this->home . '/state/login.json', '[1,2,3,4,5]');
        $client->login($this->password);
    }
}
