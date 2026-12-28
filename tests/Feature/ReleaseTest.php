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
        foreach (['index.php','.htaccess','LICENSE.txt','THIRD-PARTY-LICENSES.txt','favicon.ico',$assetDirectory . 'img/logo.png',$assetDirectory . 'js/manager.js',$assetDirectory . 'css/style.css',$assetDirectory . 'js/image.js'] as $file) {
            self::assertFileExists($app . $file);
        }
        self::assertFileEquals(self::PROJECT . '/LICENSE.txt', $app . 'LICENSE.txt');
        self::assertFileEquals(self::PROJECT . '/public/favicon.ico', $app . 'favicon.ico');
        $program = file_get_contents($app . 'index.php');
        self::assertStringNotContainsString('FM_MEDIA_PRESETS', $program);
        self::assertStringNotContainsString('animated-svg-hero-waves.svg', $program);
        self::assertFileDoesNotExist($app . 'library/presets.json');
        self::assertStringNotContainsString('WebAuthn', $program);
        self::assertFileDoesNotExist($app . $assetDirectory . 'js/passkeys.js');
        foreach (['renderPageHead','renderPagebar','renderNotesDrawer','renderStatusBar'] as $function) {
            self::assertSame(1, preg_match_all('/\bfunction\s+' . $function . '\s*\(/', $program), $function);
        }
        foreach (['NotesController', 'DraftController'] as $controller) {
            self::assertSame(1, preg_match_all('/\bclass\s+' . $controller . '\b/', $program), $controller);
        }
        self::assertSame(1, substr_count($program, 'id="notesPanel"'));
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
        $client->request('?route=passkeys', status:404);
        $expectedTag = getenv('FM_EXPECT_RELEASE_TAG');
        if ($expectedTag !== false) {
            $version = preg_quote('v' . ltrim($expectedTag, 'v'), '~');
            $releaseUrl = preg_quote('https://github.com/RN-Kushwaha/fileMagician/releases/tag/' . rawurlencode($expectedTag), '~');
            foreach (['', '?route=database', '?route=server'] as $path) {
                self::assertMatchesRegularExpression(
                    '~<a class="appVersion" data-build-kind="tag" href="' . $releaseUrl . '"[^>]*>' . $version . '</a>~',
                    $client->request($path),
                );
            }
        }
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
        $client->request('?route=image', status:302);
        foreach (['', '?route=imageNew', '?route=builder', '?route=uploads', '?route=files&operation=get_node&id=%23'] as $path) {
            $body = $client->request($path);
            self::assertStringNotContainsString('.php', $body);
            self::assertArrayNotHasKey('x-powered-by', $client->headers);
        }
    }

    public function testPackagedTemplatesWorkWithoutNativeInflate(): void
    {
        $this->unpack();
        $ini = $this->home . '/php.ini';
        file_put_contents($ini,"disable_functions=gzinflate\n");
        $router = $this->home . '/no-inflate.php';
        file_put_contents($router, <<<'PHP'
            <?php
            if (function_exists('gzinflate')) throw new RuntimeException('Expected fallback decoder.');
            return false;
            PHP);
        $client = $this->server(['PHPRC'=>$ini],router:$router);
        $home = $client->login($this->password);
        self::assertStringContainsString('id="imageEditor"',$home);
        self::assertStringContainsString('id="builderPageWorkspace"',$client->request('?route=builder'));
        self::assertStringContainsString('id="libraryAdd"',$client->request('?route=imageNew'));
    }

    public function testThirdPartyNoticesOnlyInRelease(): void
    {
        self::assertDirectoryDoesNotExist(self::PROJECT . '/public/assets/licenses');
        self::assertFileDoesNotExist(self::PROJECT . '/public/THIRD-PARTY-LICENSES.txt');
        $app = $this->unpack();
        $notices = file_get_contents($app . 'THIRD-PARTY-LICENSES.txt');
        $manifest = json_decode(file_get_contents(self::PROJECT . '/package.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($manifest['dependencies'] as $name => $version) {
            $path = self::PROJECT . "/node_modules/$name/LICENSE";
            $text = file_get_contents(is_file($path) ? $path : $path . '.txt');
            self::assertNotEmpty($text);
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
        self::assertSame(['css','img','js'], array_map('basename', glob($assets . '*')));
        self::assertStringContainsString('public, max-age=31536000, immutable', file_get_contents($assets . '.htaccess'));
        self::assertStringNotContainsString('immutable', file_get_contents($app . '.htaccess'));
        self::assertSame(['style.css'], array_map('basename', glob($assets . 'css/*')));
        self::assertFileExists(self::PROJECT . '/public/assets/js/not-found.js');
        self::assertFileDoesNotExist($assets . 'js/not-found.js');
        self::assertDirectoryDoesNotExist($app . 'images');
        self::assertFileEquals(self::PROJECT . '/public/images/logo.png', $assets . 'img/logo.png');
        self::assertCount(4, glob($assets . 'img/*'));
        self::assertDirectoryDoesNotExist($assets . 'video');
        self::assertDirectoryDoesNotExist($app . 'library/builtin');
        self::assertFileEquals(self::PROJECT . '/tools/library.htaccess', $app . 'library/.htaccess');
        $files = glob(self::PROJECT . '/library/builtin/*/*.*');
        self::assertNotEmpty($files);
        foreach ($files as $source) {
            $relative = substr($source,strlen(self::PROJECT . '/library/builtin/'));
            self::assertFileEquals($source, $app . 'library/' . $relative);
            self::assertFileDoesNotExist($assets . 'img/' . basename($source));
        }
        self::assertSame([], glob($assets . 'img/stitch-*'));
        foreach (['favicon-32x32.png','favicon-512x512.png','apple-touch-icon.png'] as $path) {
            self::assertFileDoesNotExist($app . $path);
            self::assertFileEquals(self::PROJECT . '/public/' . $path, $assets . 'img/' . $path);
        }
        $client = $this->signedIn();
        $manager = $client->request();
        self::assertStringContainsString($assetDirectory . 'js/manager.js', $manager);
        self::assertStringContainsString('no-store', $client->headers['cache-control']);
        $client->request('?route=uploads');
        self::assertStringContainsString('no-store', $client->headers['cache-control']);
        file_put_contents($this->workspace . '/sample.txt', 'private file');
        $client->request('?route=download&id=sample.txt');
        self::assertStringContainsString('no-store', $client->headers['cache-control']);
        self::assertFileEquals(self::PROJECT . '/public/favicon.ico', $app . 'favicon.ico');
        self::assertSame([
            'ace-code.js','ace-loader.js','ace-php.js','ace-web.js','ace.js','activity.js','api.js','appearance.js','assistant.js','builder-preview.js','builder-runtime.js','clipboard.js','database-workspace.js','design-library.js','diff.js','download.js','editor-preferences.js','editorSidebars.js','ext-prompt.js','formReceiver.js','icons.js','image.js','keybindings.js','loading.js','mail.js','manager.js','office-worker.js','page-builder.js','panels.js','preferences.js','project-notes.js','releases.js','screen.js','settings.js','shared.js','sidebar-width.js','sidebarResize.js','system.js','systemView.js','toast.js',
            'worker-css.js','worker-html.js','worker-javascript.js','worker-json.js','worker-php.js','worker-xml.js','worker-yaml.js','workspace-picker.js',
        ], array_map('basename', glob($assets . 'js/*')));
        foreach (['css/style.css','js/manager.js','js/page-builder.js','js/ace-loader.js',
            'img/logo.png','img/favicon-32x32.png','img/favicon-512x512.png','img/apple-touch-icon.png'] as $path) {
            self::assertSame(file_get_contents($assets . $path), $client->request($assetDirectory . $path));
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
        self::assertSame('/manager/?route=login&back=' . rawurlencode('/manager/' . $image), $site->headers['location']);

        $login = '?route=login&back=' . rawurlencode('/manager/' . $image . '&ignored=1');
        $form = $site->request($login);
        self::assertStringContainsString('name="back" value="' . htmlspecialchars('/manager/' . $image) . '"', $form);
        self::assertStringNotContainsString('ignored', $form);
        $site->signIn($this->password, ['back'=>'/manager/' . $image]);
        self::assertSame('/manager/' . $image, $site->headers['location']);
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
        self::assertStringContainsString('href="/' . $folder . $this->assetDirectory($app) . 'img/favicon-32x32.png"', $page);
        self::assertSame(file_get_contents(self::PROJECT . '/public/favicon.ico'), $first->request('favicon.ico'));
        $path = glob($this->home . '/filemagician-*/state/setup-code-*.txt')[0];
        $state = dirname($path);
        self::assertStringContainsString(htmlspecialchars(dirname($state) . '/filemagician.ini'), $page);
        $account = $state . '/account.json';
        $code = file_get_contents($path);
        self::assertStringNotContainsString($code, $page);
        self::assertStringContainsString('Create your account', $page);
        self::assertMatchesRegularExpression('/^setup-code-[a-f0-9]{32}\.txt$/D', basename($path));
        self::assertStringContainsString(substr($state, strlen($this->home) + 1), $page);
        self::assertStringNotContainsString(basename($path), $page);
        $first->request('state/' . basename($path), status:404);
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
        self::assertFileDoesNotExist($path);
        $path = glob($state . '/setup-code-*.txt')[0];
        $form['code'] = file_get_contents($path);
        self::assertNotSame($code, $form['code']);
        $token = $this->token($second->request($login));
        self::assertSame([201,409], Client::race(
            $first->prepare($login, $form),
            $second->prepare($login, ['token'=>$token] + $form)
        ));
        clearstatcache();
        self::assertFileDoesNotExist($path);
        $saved = file_get_contents($account);
        self::assertStringNotContainsString($this->password, $saved);
        self::assertSame(['email','hash','backupCodes'], array_keys(json_decode($saved, true)));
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
            $first->files('delete_node', ['id'=>'library/.htaccess'], 403);
            self::assertContains('library', $items);
            $first->files('create_node', ['id'=>'library','text'=>'Extra photos','type'=>'folder']);
            self::assertDirectoryExists($app . 'library/Extra photos');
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
            if (in_array($entry->getFilename(), ['account.json','setup-code.txt'], true) || str_starts_with($entry->getFilename(), 'setup-code-')) {
                self::fail('Private data appeared in the document root');
            }
        }
        file_put_contents($account, '{}');
        $first->cookie = '';
        self::assertStringNotContainsString('setupCode', $first->request($login, status:503));
        self::assertFileDoesNotExist($path);
    }

    public function testPrivateIniAndEnvironmentOverrides(): void
    {
        $app = $this->unpack('manager');
        $private = $this->home . '/filemagician-' . substr(hash('sha256', realpath($app)), 0, 12);
        mkdir($private, 0700);
        $ini = $private . '/filemagician.ini';
        $hash = password_hash($this->password, PASSWORD_DEFAULT);
        file_put_contents($ini, "FILEMAGICIAN_ROOT=\"{$this->workspace}\"\nFILEMAGICIAN_STATE=\"{$this->home}/configured-state\"\n");
        chmod($ini, 0600);
        file_put_contents($this->workspace . '/ini-workspace.txt', 'INI workspace');
        $site = $this->server(hosting:true, prefix:'manager/');
        self::assertStringContainsString(htmlspecialchars($this->home . '/configured-state'), $site->request('?route=login'));
        file_put_contents($ini, "FILEMAGICIAN_EMAIL=\"" . self::EMAIL . "\"\nFILEMAGICIAN_PASSWORD_HASH=\"$hash\"\n", FILE_APPEND);
        $site->login($this->password);
        $items = array_column($site->files('get_node', ['id'=>'/']), 'id');
        self::assertContains('ini-workspace.txt', $items);
        self::assertDirectoryExists($this->home . '/configured-state');
        self::assertStringNotContainsString($hash, $site->request());

        $override = $this->server(['FILEMAGICIAN_ROOT'=>$this->root], hosting:true, prefix:'manager/');
        $override->login($this->password);
        self::assertNotContains('ini-workspace.txt', array_column($override->files('get_node', ['id'=>'/']), 'id'));

        $badTimezone = $this->server(['FILEMAGICIAN_TIMEZONE'=>'invalid-timezone'], hosting:true, prefix:'manager/');
        self::assertSame('Check the private fileMagician configuration file and its permissions.',
            $badTimezone->request('?route=login', status:503));

        unlink($ini);
        $publicIni = $this->root . '/fake.ini';
        file_put_contents($publicIni, "FILEMAGICIAN_EMAIL=untrusted@example.test\n");
        symlink($publicIni, $ini);
        $site->request('?route=login', status:503);
        unlink($ini);
        file_put_contents($ini, "FILEMAGICIAN_ROOT[]=invalid\n");
        $site->request('?route=login', status:503);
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
        $code = glob($this->home . '/filemagician-*/state/setup-code-*.txt')[0];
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
        $site->request('?route=login', ['workspaceFolder'=>'blog'] + $form, 201);
        $site->login($this->password);
        self::assertSame(['articles', 'post.txt'], array_column($site->files('get_node', ['id'=>'/']), 'id'));
    }

    public function testBackupCodesAreShownOnceAndConsumedByPasswordReset(): void
    {
        $this->unpack('manager/');
        $site = $this->server(hosting:true,prefix:'manager/');
        $invalidState = $this->root . '/state';
        $misconfigured = $this->server(['FILEMAGICIAN_STATE'=>$invalidState],hosting:true,prefix:'manager/');
        $misconfigured->request('?route=login',status:503);
        self::assertDirectoryDoesNotExist($invalidState);

        $login = '?route=login';
        $page = $site->request($login);
        $path = glob($this->home . '/filemagician-*/state/setup-code-*.txt')[0];
        $created = $site->request($login, ['create'=>1,'email'=>self::EMAIL,'password'=>$this->password,
            'confirm'=>$this->password,'token'=>$this->token($page),'code'=>file_get_contents($path)],201);
        self::assertSame('no-store',$site->headers['cache-control']);
        self::assertSame(1,preg_match('/id="setupBackupCodes"[^>]*>([^<]+)<\/textarea>/', $created, $match));
        $codes = explode("\n",trim($match[1]));
        self::assertCount(8,array_unique($codes));
        $accountPath = dirname($path) . '/account.json';
        $account = file_get_contents($accountPath);
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{8}(?:-[a-f0-9]{8}){3}$/D',$code);
            self::assertStringNotContainsString($code,$account);
            self::assertStringNotContainsString(str_replace('-','',$code),$account);
        }
        self::assertStringNotContainsString($codes[0],$site->request($login));
        $site->login($this->password);
        $recover = $this->server(hosting:true,prefix:'manager/');
        $url = '?route=login&recover=1';
        $token = $this->token($recover->request($url));
        $password = 'replacement-passphrase-for-test';
        $form = ['reset'=>1,'password'=>$password,'confirm'=>$password,'token'=>$token,'code'=>$codes[0]];
        $recover->request($url,['confirm'=>'wrong'] + $form,422);
        $recover->request($url,$form,303);
        $site->request(status:302);
        self::assertCount(7,json_decode(file_get_contents($accountPath),true,flags:JSON_THROW_ON_ERROR)['backupCodes']);
        $recover->request($url,['token'=>$this->token($recover->request($url))] + $form,403);
        $recover->login($password);
    }

    public function testExistingAccountCanGenerateAndReplaceBackupCodesAfterSigningInAgain(): void
    {
        $this->unpack();
        $state = $this->home . '/state';
        mkdir($state,0700);
        $path = $state . '/account.json';
        file_put_contents($path,json_encode(['email'=>self::EMAIL,
            'hash'=>$this->env['FILEMAGICIAN_PASSWORD_HASH']],JSON_THROW_ON_ERROR));
        $options = ['FILEMAGICIAN_STATE'=>$state,'FILEMAGICIAN_ROOT'=>$this->workspace,'FILEMAGICIAN_SQLITE'=>'0'];
        $site = $this->server($options,hosting:true);
        $route = '?route=settings&section=backup';
        $drawerRequest = static function (Client $client, ?array $fields = null, int $status = 200) use ($route): string {
            $request = $client->prepare($route, $fields);
            $view = $fields === null ? 'workspace' : 'backup-codes';
            curl_setopt($request, CURLOPT_HTTPHEADER, ['X-FileMagician-View: ' . $view, 'X-CSRF-Token: ' . $client->csrf]);
            $body = curl_exec($request);
            self::assertSame($status, curl_getinfo($request, CURLINFO_RESPONSE_CODE));
            return $body;
        };
        $site->request($route,status:302);
        $site->login($this->password);
        $site->request($route, ['action'=>'replace'], 404);
        $revision = static function (string $page): string {
            self::assertSame(1,preg_match('/name="revision" value="([a-f0-9]{64})"/',$page,$match));
            return $match[1];
        };
        $page = $drawerRequest($site);
        self::assertStringContainsString('0 codes remaining',$page);
        $form = ['action'=>'replace','revision'=>$revision($page)];
        $csrf = $site->csrf;
        $site->csrf = 'invalid';
        $drawerRequest($site, $form, 403);
        $site->csrf = $csrf;
        $session = $this->home . '/sess_' . explode('=',$site->cookie,2)[1];
        $started = time() - 301;
        file_put_contents($session,preg_replace('/started\|i:\d+;/',"started|i:$started;",file_get_contents($session)));
        $drawerRequest($site, $form, 403);
        self::assertStringContainsString('Sign in again to manage backup codes',$drawerRequest($site));

        $returnTo = '/?settings=backup';
        $reauth = '?route=login&reauth=1&back=' . rawurlencode($returnTo);
        $site->signIn($this->password,['back'=>$returnTo],path:$reauth);
        self::assertSame($returnTo,$site->headers['location']);
        $manager = $site->request();
        self::assertSame(1,preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$manager,$token));
        $site->csrf = $token[1];
        self::assertSame($form['revision'], $revision($drawerRequest($site)));
        $shown = $drawerRequest($site, $form);
        self::assertSame('backup-codes', $site->headers['x-filemagician-view']);
        self::assertStringNotContainsString('<!doctype html>', $shown);
        self::assertSame(1,preg_match('/id="setupBackupCodes"[^>]*>([^<]+)<\/textarea>/',$shown,$match));
        $oldCodes = explode("\n",trim($match[1]));
        self::assertCount(8,$oldCodes);
        self::assertSame('no-store',$site->headers['cache-control']);
        $drawerRequest($site, $form, 409);
        $page = $drawerRequest($site);
        self::assertStringContainsString('8 codes remaining',$page);
        self::assertStringNotContainsString($oldCodes[0],$page);
        $shown = $drawerRequest($site, ['revision'=>$revision($page)] + $form);
        self::assertSame(1,preg_match('/id="setupBackupCodes"[^>]*>([^<]+)<\/textarea>/',$shown,$match));
        $codes = explode("\n",trim($match[1]));
        self::assertCount(8,array_unique($codes));
        self::assertSame([],array_intersect($oldCodes,$codes));
        self::assertStringNotContainsString($codes[0],file_get_contents($path));
        $site->request();

        $recover = $this->server($options,hosting:true);
        $url = '?route=login&recover=1';
        $password = 'new-password-after-rotation';
        $reset = ['reset'=>1,'password'=>$password,'confirm'=>$password,'token'=>$this->token($recover->request($url))];
        $recover->request($url,['code'=>$oldCodes[0]] + $reset,403);
        $recover->request($url,['code'=>$codes[0]] + $reset,303);
        self::assertStringContainsString('Profile → Backup codes',$recover->request('?route=login'));
        $recover->login($password);
        self::assertStringContainsString('7 codes remaining',$drawerRequest($recover));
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
        self::assertSame(['location'=>'/manager/'],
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
