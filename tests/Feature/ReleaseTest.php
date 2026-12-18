<?php
declare(strict_types=1);

/**
 * Inspect the packaged PHP and static assets, then exercise first-run setup at the site
 * root and in a subfolder with isolated private state.
 */
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Client;
use Tests\SiteTest;

final class ReleaseTest extends SiteTest
{
    public function testArchiveContentsAndRoutes(): void
    {
        self::assertSame(hash_file('sha256', self::ZIP), explode(' ', file_get_contents(self::ZIP . '.sha256'))[0]);
        $app = $this->unpack();
        foreach (['index.php','.htaccess','LICENSE.txt','THIRD-PARTY-LICENSES.txt','favicon.ico','assets/images/logo.png','assets/js/manager.js','assets/css/style.css','assets/js/image.js'] as $file) {
            self::assertFileExists($app . $file);
        }
        self::assertFileEquals(self::PROJECT . '/LICENSE.txt', $app . 'LICENSE.txt');
        self::assertFileEquals(self::PROJECT . '/public/favicon.ico', $app . 'favicon.ico');
        $program = file_get_contents($app . 'index.php');
        self::assertMatchesRegularExpression("/const FM_VERSION='(?:dev-[a-f0-9]{12}|[0-9]+\\.[0-9]+\\.[0-9]+[0-9A-Za-z.+-]*)'/", $program);
        self::assertMatchesRegularExpression("/const FM_BUILD_KIND='(?:tag|override|development)';const FM_BUILD_ID='[a-f0-9]{12}';/", $program);
        $ids = array_column(PhpToken::tokenize($program, TOKEN_PARSE), 'id');
        foreach ([T_COMMENT, T_DOC_COMMENT, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL] as $token) {
            self::assertNotContains($token, $ids, token_name($token));
        }
        self::assertStringNotContainsString(realpath(self::PROJECT), $program);
        self::assertSame([$app . 'index.php'], glob($app . '*.php'));
        self::assertSame([realpath(self::PROJECT) . '/public/index.php'], glob(realpath(self::PROJECT) . '/public/*.php'));
        foreach (['storage','tests','public','node_modules','src','tools','vendor','lib','DEPLOY.md','README.md','AUDIT.md'] as $file) {
            self::assertFileDoesNotExist($app . $file);
        }
        $client = $this->signedIn();
        foreach (['entry','login','logout','handler','file','uploadHandler','imageEditor'] as $removed) {
            $client->request($removed . '.php', status:404);
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app)) as $entry) {
            if ($entry->getExtension() !== 'php') continue;
            $path = substr($entry->getPathname(), strlen($app));
            self::assertSame('index.php', $path);
            self::assertSame('', $client->request($path, status:404));
            self::assertArrayNotHasKey('x-powered-by', $client->headers);
        }
        foreach (['', '?route=image', '?route=uploads', '?route=files&operation=get_node&id=%23'] as $path) {
            $body = $client->request($path);
            self::assertStringNotContainsString('.php', $body);
            self::assertArrayNotHasKey('x-powered-by', $client->headers);
        }
    }

    public function testThirdPartyNoticesOnlyInRelease(): void
    {
        self::assertDirectoryDoesNotExist(self::PROJECT . '/public/assets/licenses');
        self::assertFileDoesNotExist(self::PROJECT . '/public/THIRD-PARTY-LICENSES.txt');
        $app = $this->unpack();
        $notices = file_get_contents($app . 'THIRD-PARTY-LICENSES.txt');
        $manifest = json_decode(file_get_contents(self::PROJECT . '/package.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['dependencies'] as $name => $version) {
            $text = file_get_contents(self::PROJECT . "/node_modules/$name/LICENSE");
            self::assertStringContainsString("$name $version\n\n$text", $notices);
        }
    }

    public function testStaticAssetLayout(): void
    {
        $app = $this->unpack();
        $assets = $app . 'assets/';
        self::assertSame(['css','images','js'], array_map('basename', glob($assets . '*')));
        self::assertSame(['style.css'], array_map('basename', glob($assets . 'css/*')));
        self::assertSame(['logo.png'], array_map('basename', glob($assets . 'images/*')));
        self::assertSame([
            'ace-code.js','ace-php.js','ace-web.js','ace.js','activity.js','api.js','appearance.js','editor-preferences.js','ext-prompt.js','icons.js','image.js','loading.js','manager.js','not-found.js','office-worker.js','overlay-motion.js','panels.js','preferences.js','preload-helper.js','screen.js','settings.js','shared.js','sidebar-width.js','system.js',
            'worker-css.js','worker-html.js','worker-javascript.js','worker-json.js','worker-php.js','worker-xml.js','worker-yaml.js',
        ], array_map('basename', glob($assets . 'js/*')));
        foreach (['css','images','js'] as $dir) {
            foreach (glob(self::PROJECT . "/public/assets/$dir/*") as $source) {
                self::assertFileEquals($source, $assets . $dir . '/' . basename($source));
            }
        }
    }

    public static function locations(): iterable
    {
        yield 'web root' => [''];
        yield 'subfolder' => ['manager/'];
    }

    public function testReturnFromLoginStaysInsideSubfolder(): void
    {
        $this->unpack('manager/');
        $site = $this->server(prefix:'manager/');
        $image = '?route=image&image=' . rawurlencode('scratch/drawing #1.png');
        $site->request($image, status:302);
        self::assertSame('?route=login&back=' . rawurlencode('./' . $image), $site->headers['location']);

        $login = '?route=login&back=' . rawurlencode('/manager/' . $image . '&ignored=1');
        $form = $site->request($login);
        self::assertStringContainsString('name="back" value="' . htmlspecialchars('./' . $image) . '"', $form);
        self::assertStringNotContainsString('ignored', $form);
        $site->request('?route=login', ['signin'=>'y', 'email'=>self::EMAIL, 'password'=>$this->password,
            'back'=>'/manager/' . $image], 302);
        self::assertSame('./' . $image, $site->headers['location']);
    }

    #[DataProvider('locations')]
    public function testOneTimeSetup(string $folder): void
    {
        $this->unpack($folder);
        $first = $this->server(hosting:true, prefix:$folder);
        $second = $this->server(hosting:true, prefix:$folder);
        $login = '?route=login';
        $first->request(status:302);
        $page = $first->request($login);
        self::assertStringContainsString('href="favicon.ico"', $page);
        self::assertSame(file_get_contents(self::PROJECT . '/public/favicon.ico'), $first->request('favicon.ico'));
        $path = glob($this->home . '/filemagician-*/state/setup-code.txt')[0];
        $state = dirname($path);
        $account = $state . '/account.json';
        $code = file_get_contents($path);
        self::assertStringNotContainsString($code, $page);
        self::assertStringContainsString('Create your account', $page);
        self::assertStringContainsString(substr($path, strlen($this->home) + 1), $page);
        self::assertSame(0, fileperms($path) & 0077);
        $first->request('state/setup-code.txt', status:404);
        $form = ['create'=>1, 'email'=>self::EMAIL, 'password'=>$this->password, 'confirm'=>$this->password,
            'token'=>$this->token($page), 'code'=>$code];
        $first->request($login, ['token'=>''] + $form, 403);
        $first->request($login, ['code'=>'wrong'] + $form, 403);
        $first->request($login, ['email'=>'invalid'] + $form, 422);
        $first->request($login, ['password'=>'short','confirm'=>'short'] + $form, 422);
        $first->request($login, ['confirm'=>'different'] + $form, 422);
        touch($path, 1);
        $first->request($login, $form, 403);
        self::assertFileDoesNotExist($account);
        $form['code'] = file_get_contents($path);
        self::assertNotSame($code, $form['code']);
        $token = $this->token($second->request($login));
        self::assertSame([303,409], Client::race(
            $first->prepare($login, $form),
            $second->prepare($login, ['token'=>$token] + $form)
        ));
        clearstatcache();
        self::assertFileDoesNotExist($path);
        $saved = file_get_contents($account);
        self::assertStringNotContainsString($this->password, $saved);
        self::assertSame(['email','hash'], array_keys(json_decode($saved, true)));
        self::assertSame(0, fileperms($account) & 0077);
        $first->request($login, ['email'=>'other@example.test'] + $form, 409);
        self::assertSame($saved, file_get_contents($account));
        self::assertStringNotContainsString('setupCode', $first->request($login));
        $first->login($this->password);
        $first->files('create_node', ['id'=>'/', 'text'=>'sample.txt', 'type'=>'file']);
        self::assertFileExists(dirname($state) . '/files/sample.txt');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root)) as $entry) {
            if (in_array($entry->getFilename(), ['account.json','setup-code.txt','sample.txt'], true)) {
                self::fail('Private data appeared in the document root');
            }
        }
        file_put_contents($account, '{}');
        $first->cookie = '';
        self::assertStringNotContainsString('setupCode', $first->request($login, status:503));
        self::assertFileDoesNotExist($path);
    }

    private function token(string $page): string
    {
        self::assertSame(1, preg_match('/name="token" value="([a-f0-9]+)"/', $page, $matches));
        return $matches[1];
    }
}
