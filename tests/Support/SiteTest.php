<?php
declare(strict_types=1);

/**
 * Give each test a temporary workspace, credentials and local server. Release tests can
 * switch the document root to an extracted ZIP before startup.
 */
namespace Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

abstract class SiteTest extends TestCase
{
    public const EMAIL = 'dev@example.test';
    protected const PROJECT = __DIR__ . '/../..';
    protected const ZIP = self::PROJECT . '/dist/fileMagician.zip';
    protected string $home;
    protected string $root;
    protected string $workspace;
    protected string $password;
    protected array $env;
    private array $servers = [];

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/filemagician-' . bin2hex(random_bytes(10));
        $this->workspace = $this->home . '/workspace';
        mkdir($this->workspace . '/scratch', 0700, true);
        $this->root = self::PROJECT . '/public';
        $this->password = bin2hex(random_bytes(18));
        $this->env = [
            'FM_EMAIL' => self::EMAIL,
            'FM_PASSWORD_HASH' => password_hash($this->password, PASSWORD_DEFAULT),
            'FM_ROOT' => $this->workspace,
            'FM_STATE' => $this->home . '/state',
        ];
    }

    protected function browserEnvironment(string $engine): array
    {
        $env = [];
        if ($engine === 'firefox' && PHP_OS_FAMILY === 'Darwin') {
            $home = $this->home . '/firefox';
            mkdir($home . '/Library/Application Support/Firefox/Profiles', 0700, true);
            // macOS adds deny-delete ACLs when Firefox creates these folders itself.
            mkdir($home . '/Downloads', 0700);
            mkdir($home . '/Documents', 0700);
            $env = ['CFFIXED_USER_HOME'=>$home, 'PLAYWRIGHT_BROWSERS_PATH'=>getenv('PLAYWRIGHT_BROWSERS_PATH')
                ?: getenv('HOME') . '/Library/Caches/ms-playwright'];
        }
        return $env;
    }

    protected function unpack(string $folder = ''): string
    {
        $this->root = $this->home . '/public_html';
        $archive = new ZipArchive();
        self::assertTrue($archive->open(getenv('FM_BENCHMARK_ZIP') ?: self::ZIP, ZipArchive::RDONLY));
        self::assertTrue($archive->extractTo($this->root . '/' . $folder));
        $archive->close();
        return $this->root . '/' . $folder;
    }

    protected function assetPath(string $app, string $path): string
    {
        $base = 'assets/';
        if (rtrim($app,'/') === self::PROJECT . '/public') {
            if ($path === 'img/logo.png') return 'images/logo.png';
            if (str_starts_with($path,'img/')) return basename($path);
            if (is_file(rtrim($app,'/') . '/' . $base . $path)) return $base . $path;
        }
        $path = dirname($path) . '/fm-' . basename($path);
        $pattern = preg_replace('/\.(js|png|css)$/','.*.$1',$path);
        $root = rtrim($app,'/') . '/';
        $matches = glob($root . $base . $pattern);
        self::assertCount(1,$matches,$path);
        $file = substr($matches[0],strlen($root));
        self::assertSame($base . $path,preg_replace('/\.[a-f0-9]{16}\./','.',$file));
        return $file;
    }

    protected function server(array $settings = [], bool $hosting = false, string $prefix = '', ?string $router = null): Client
    {
        // Keep browser tests independent of GitHub. Hosted setup discovers its state directory later.
        if ((!$hosting || isset($settings['FM_STATE'])) && str_contains((new \ReflectionClass($this))->getFileName(), '/tests/Browser/')) {
            $this->seedUpdateCache($settings['FM_STATE'] ?? $this->env['FM_STATE']);
        }
        if (getenv('FM_TEST_RELEASE') === '1' && $this->root === self::PROJECT . '/public') {
            $this->unpack();
        }
        $env = array_filter(getenv(), fn($key) => !str_starts_with($key, 'FM_'), ARRAY_FILTER_USE_KEY);
        // proc_open drops empty environment values. Keep these distinct from an unset variable.
        $empty = array_keys($settings, '', true);
        $prefixArgs = $empty ? ['env', ...array_map(fn($key) => $key . '=', $empty)] : [];
        $cmd = [...$prefixArgs, PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-d', 'log_errors=1',
            '-d', 'session.save_path=' . $this->home, '-S', '127.0.0.1:0', '-t', $this->root];
        if ($router) $cmd[] = $router;
        return $this->launchServer($cmd, $settings + ($hosting ? [] : $this->env) + $env, $prefix);
    }

    protected function seedUpdateCache(string $state): void
    {
        if (!is_dir($state)) mkdir($state, 0700);
        $file = $state . '/update-check.json';
        if (is_file($file)) return;
        $now = time();
        file_put_contents($file, json_encode(['tag'=>'v0.0.0','checkedAt'=>$now,'attemptedAt'=>$now]));
    }

    protected function launchServer(array $cmd, array $env, string $prefix = ''): Client
    {
        $log = $this->home . '/php-' . count($this->servers) . '.log';
        $server = proc_open($cmd, [0=>['file','/dev/null','r'], 1=>['file',$log,'a'], 2=>['file',$log,'a']],
            $pipes, null, $env);
        if (!$server) throw new RuntimeException('Could not start PHP server.');
        $this->servers[] = [$server, $log];
        for ($i = 0; $i < 250; ++$i) {
            if (preg_match('~http://(?:127\.0\.0\.1|localhost):\d+~', file_get_contents($log), $matches)) {
                return new Client($matches[0] . '/' . $prefix);
            }
            if (!proc_get_status($server)['running']) break;
            usleep(20000);
        }
        throw new RuntimeException(file_get_contents($log));
    }

    protected function signedIn(): Client
    {
        $client = $this->server();
        $client->login($this->password);
        return $client;
    }

    protected function zip(string $path, array $files): void
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE));
        foreach ($files as $name => $bytes) self::assertTrue($zip->addFromString($name, $bytes));
        self::assertTrue($zip->close());
    }

    protected function tearDown(): void
    {
        $output = '';
        foreach ($this->servers as [$server, $log]) {
            proc_terminate($server);
            proc_close($server);
            $output .= file_get_contents($log);
        }
        $this->remove($this->home);
        self::assertDoesNotMatchRegularExpression('/Warning:|Deprecated:|Fatal error:|Notice:|Uncaught /', $output);
    }

    /** Stop only the most recent test-owned HTTP worker, without graceful shutdown. */
    protected function killLastServer(): void
    {
        [$server,$log] = array_pop($this->servers);
        self::assertTrue(proc_terminate($server,9));
        proc_close($server);
        self::assertDoesNotMatchRegularExpression('/Warning:|Deprecated:|Fatal error:|Notice:|Uncaught /',file_get_contents($log));
        unlink($log);
    }

    protected function remove(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            unlink($path);
            return;
        }
        foreach (new \FilesystemIterator($path) as $file) $this->remove($file->getPathname());
        rmdir($path);
    }
}
