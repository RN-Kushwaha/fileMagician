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
        $assetDirectory = $this->assetDirectory($app);
        foreach (['index.php','.htaccess','LICENSE.txt','THIRD-PARTY-LICENSES.txt','favicon.ico','favicon-32x32.png','favicon-512x512.png','apple-touch-icon.png','images/logo.png',$assetDirectory . 'js/manager.js',$assetDirectory . 'css/style.css',$assetDirectory . 'js/image.js'] as $file) {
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
        $assetDirectory = $this->assetDirectory($app);
        self::assertMatchesRegularExpression('~^assets/[a-f0-9]{12}/$~', $assetDirectory);
        $assets = $app . $assetDirectory;
        self::assertSame([$assets], glob($app . 'assets/*', GLOB_ONLYDIR | GLOB_MARK));
        self::assertSame(['apple-touch-icon.png','css','favicon-32x32.png','favicon-512x512.png','images','js'], array_map('basename', glob($assets . '*')));
        self::assertStringContainsString('public, max-age=31536000, immutable', file_get_contents($assets . '.htaccess'));
        self::assertStringNotContainsString('immutable', file_get_contents($app . '.htaccess'));
        self::assertSame(['style.css'], array_map('basename', glob($assets . 'css/*')));
        self::assertFileEquals(self::PROJECT . '/public/images/logo.png', $app . 'images/logo.png');
        foreach (['images/logo.png','favicon-32x32.png','favicon-512x512.png','apple-touch-icon.png'] as $path) {
            self::assertFileEquals($app . $path, $assets . $path);
        }
        $client = $this->signedIn();
        $manager = $client->request();
        self::assertStringContainsString($assetDirectory . 'js/manager.js', $manager);
        self::assertStringContainsString('no-store', $client->headers['cache-control']);
        self::assertFileEquals($assets . 'css/style.css', self::PROJECT . '/public/assets/css/style.css');
        $client->request('?route=uploads');
        self::assertStringContainsString('no-store', $client->headers['cache-control']);
        file_put_contents($this->workspace . '/sample.txt', 'private file');
        $client->request('?route=download&id=sample.txt');
        self::assertStringContainsString('no-store', $client->headers['cache-control']);
        foreach (['favicon.ico','favicon-32x32.png','favicon-512x512.png','apple-touch-icon.png'] as $icon) {
            self::assertFileEquals(self::PROJECT . '/public/' . $icon, $app . $icon);
        }
        self::assertSame([
            'ace-code.js','ace-php.js','ace-web.js','ace.js','activity.js','api.js','appearance.js','database-workspace.js','editor-preferences.js','ext-prompt.js','icons.js','image.js','keybindings.js','loading.js','manager.js','not-found.js','office-worker.js','overlay-motion.js','panels.js','preferences.js','screen.js','settings.js','shared.js','sidebar-width.js','sidebarResize.js','system.js','systemView.js',
            'worker-css.js','worker-html.js','worker-javascript.js','worker-json.js','worker-php.js','worker-xml.js','worker-yaml.js','workspace-picker.js',
        ], array_map('basename', glob($assets . 'js/*')));
        foreach (['css','js'] as $dir) {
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
        $app = $this->unpack($folder);
        file_put_contents($this->root . '/existing.txt', 'Existing site content');
        $first = $this->server(hosting:true, prefix:$folder);
        $second = $this->server(hosting:true, prefix:$folder);
        $login = '?route=login';
        $first->request(status:302);
        $page = $first->request($login);
        self::assertStringContainsString('href="/' . $folder . $this->assetDirectory($app) . 'favicon-32x32.png"', $page);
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
        $items = array_column($first->files('get_node', ['id'=>'/']), 'id');
        self::assertContains('existing.txt', $items);
        $protected = $folder !== '' ? rtrim($folder, '/') : 'index.php';
        self::assertNotContains($protected, $items);
        $first->files('get_content', ['id'=>$protected], 403);
        $first->files('delete_node', ['id'=>$protected], 403);
        if ($folder === '') {
            $first->files('delete_node', ['id'=>'assets'], 403);
            self::assertFileExists($app . $this->assetDirectory($app) . 'css/style.css');
        }
        $existing = $first->files('get_content', ['id'=>'existing.txt']);
        self::assertSame('Existing site content', base64_decode($existing['content']));
        $first->files('save_content', [
            'id'=>'existing.txt', 'content'=>base64_encode('Updated in place'),
            'revision'=>$existing['info']['revision'],
        ]);
        self::assertSame('Updated in place', file_get_contents($this->root . '/existing.txt'));
        $first->files('create_node', ['id'=>'/', 'text'=>'sample.txt', 'type'=>'file']);
        self::assertFileExists($this->root . '/sample.txt');
        mkdir($this->root . '/site-content');
        $upload = new CURLStringFile('Uploaded to the site', 'uploaded.txt', 'text/plain');
        $first->request('?route=uploads&directory=site-content', ['files[]'=>$upload]);
        self::assertSame('Uploaded to the site', file_get_contents($this->root . '/site-content/uploaded.txt'));
        self::assertDirectoryDoesNotExist(dirname($state) . '/files');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root)) as $entry) {
            if (in_array($entry->getFilename(), ['account.json','setup-code.txt'], true)) {
                self::fail('Private data appeared in the document root');
            }
        }
        file_put_contents($account, '{}');
        $first->cookie = '';
        self::assertStringNotContainsString('setupCode', $first->request($login, status:503));
        self::assertFileDoesNotExist($path);
    }

    public function testAddonDomainDefaultsToItsOwnDocumentRoot(): void
    {
        $app = $this->unpack('addon/tools/manager/');
        file_put_contents($this->root . '/main-site.txt', 'Main site');
        $this->root .= '/addon';
        file_put_contents($this->root . '/addon-site.txt', 'Addon site');
        $base = $this->home . '/filemagician-' . substr(hash('sha256', realpath($app)), 0, 12);
        $site = $this->server(['FILEMAGICIAN_ROOT'=>'', 'FILEMAGICIAN_STATE'=>''], prefix:'tools/manager/');
        $site->login($this->password);
        self::assertSame(['addon-site.txt', 'tools'], array_column($site->files('get_node', ['id'=>'/']), 'id'));
        self::assertSame([], $site->files('get_node', ['id'=>'tools']));
        $site->files('rename_node', ['id'=>'tools', 'text'=>'renamed'], 403);
        $site->files('delete_node', ['id'=>'tools'], 403);
        self::assertDirectoryExists($base . '/state');
    }

    public function testUpgradeKeepsThePreviousPrivateWorkspace(): void
    {
        $app = $this->unpack('manager/');
        $base = $this->home . '/filemagician-' . substr(hash('sha256', realpath($app)), 0, 12);
        mkdir($base . '/files', 0700, true);
        file_put_contents($base . '/files/previous.txt', 'Private workspace');
        $site = $this->server(['FILEMAGICIAN_ROOT'=>'', 'FILEMAGICIAN_STATE'=>''], prefix:'manager/');
        $site->login($this->password);
        self::assertSame(['previous.txt'], array_column($site->files('get_node', ['id'=>'/']), 'id'));
        file_put_contents($this->root . '/live.txt', 'Live website');
        file_put_contents($base . '/state/workspace.txt', $this->root);
        self::assertSame(['live.txt'], array_column($site->files('get_node', ['id'=>'/']), 'id'));
        self::assertFileExists($base . '/files/previous.txt');
    }

    public function testSetupCanChooseAnExistingSiteFolder(): void
    {
        $this->unpack('manager/');
        mkdir($this->root . '/blog');
        mkdir($this->root . '/blog/articles');
        file_put_contents($this->root . '/blog/post.txt', 'Blog content');
        symlink($this->workspace, $this->root . '/linked');
        $site = $this->server(hosting:true, prefix:'manager/');
        $page = $site->request('?route=login');
        self::assertMatchesRegularExpression('/value="site"\s+selected/', $page);
        $code = glob($this->home . '/filemagician-*/state/setup-code.txt')[0];
        $browse = ['browseWorkspace'=>1, 'token'=>$this->token($page), 'code'=>file_get_contents($code)];
        $site->request('?route=login', ['code'=>'wrong'] + $browse, 403);
        self::assertSame(['folders'=>['blog']], json_decode($site->request('?route=login', $browse), true));
        self::assertSame(['folders'=>['articles']], json_decode($site->request('?route=login',
            ['workspaceFolder'=>'blog'] + $browse), true));
        $site->request('?route=login', ['workspaceFolder'=>'linked'] + $browse, 400);
        $site->request('?route=login', ['workspaceFolder'=>'manager'] + $browse, 400);
        $form = ['create'=>1, 'email'=>self::EMAIL, 'password'=>$this->password, 'confirm'=>$this->password,
            'token'=>$this->token($page), 'code'=>file_get_contents($code), 'workspaceMode'=>'folder'];
        $site->request('?route=login', ['workspaceFolder'=>'manager'] + $form, 422);
        $site->request('?route=login', ['workspaceFolder'=>'missing'] + $form, 422);
        self::assertFileDoesNotExist(dirname($code) . '/workspace.json');
        $site->request('?route=login', ['workspaceFolder'=>'blog'] + $form, 303);
        $site->login($this->password);
        self::assertSame(['articles', 'post.txt'], array_column($site->files('get_node', ['id'=>'/']), 'id'));
    }

    public function testSettingsSwitchLegacyPathAndRejectStaleWrites(): void
    {
        $this->unpack('manager/');
        mkdir($this->home . '/state', 0700);
        $legacy = $this->home . '/state/workspace.txt';
        file_put_contents($legacy, $this->workspace);
        file_put_contents($this->root . '/live.txt', 'Live website');
        symlink($this->workspace, $this->root . '/linked');
        $site = $this->server(['FILEMAGICIAN_ROOT'=>''], prefix:'manager/');
        $other = $this->server(['FILEMAGICIAN_ROOT'=>''], prefix:'manager/');
        $site->login($this->password);
        $other->login($this->password);
        $settings = '?route=settings';
        $site->request($settings, ['workspaceMode'=>'folder', 'workspaceFolder'=>'..'], 400);
        $site->request($settings, ['workspaceMode'=>'folder', 'workspaceFolder'=>'linked'], 400);
        $other->files('create_node', ['id'=>'/', 'text'=>'live.txt', 'type'=>'file']);
        self::assertSame(['location'=>'./'],
            json_decode($site->request($settings, ['workspaceMode'=>'site']), true, flags:JSON_THROW_ON_ERROR));
        self::assertSame($this->workspace, file_get_contents($legacy));
        $other->request('?route=files&operation=delete_node', ['id'=>'live.txt'], 403);
        self::assertSame('Live website', file_get_contents($this->root . '/live.txt'));
        self::assertFileExists($this->workspace . '/live.txt');
        $site->login($this->password);
        self::assertContains('live.txt', array_column($site->files('get_node', ['id'=>'/']), 'id'));
    }

    private function token(string $page): string
    {
        self::assertSame(1, preg_match('/name="token" value="([a-f0-9]+)"/', $page, $matches));
        return $matches[1];
    }
}
