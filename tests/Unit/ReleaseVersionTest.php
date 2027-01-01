<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/release-notes.php';

final class ReleaseVersionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/fm-version-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        if (releaseGit(['--version'], $this->directory) === null) self::markTestSkipped('Git is not installed.');
    }

    private function git(string ...$arguments): void
    {
        self::assertNotNull(releaseGit($arguments, $this->directory), 'Git command failed: ' . implode(' ', $arguments));
    }

    public function testSemanticVersionsAreValidated(): void
    {
        foreach (['v1.2.3'=>'1.2.3', '1.2.3-rc.1+build.7'=>'1.2.3-rc.1+build.7', 'v0.0.0'=>'0.0.0'] as $tag => $version) {
            self::assertSame($version, normalizeReleaseVersion($tag));
        }
        foreach (['01.2.3', '1.2.3-01', '1.2.3+', '1.2.3-rc..1', 'v1.2', '1.2.3-'] as $tag) {
            self::assertNull(normalizeReleaseVersion($tag), $tag);
        }
    }

    public function testChangelogUsesPublishedHistoryAndProtectsCustomNotes(): void
    {
        $repo = 'https://github.com/example/project';
        $this->git('init', '-q');
        foreach (['Earlier beta', 'Included in next beta', 'Add [editor] @user <tag>'] as $patch => $subject) {
            $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '--allow-empty', '-qm', $subject);
            $this->git('tag', "v0.1.$patch");
        }
        $notes = betaReleaseNotes($this->directory, $repo, 'v0.1.2', ['v0.1.0','v0.1.2']);
        self::assertStringContainsString("## What's Changed", $notes);
        self::assertStringNotContainsString('Earlier beta', $notes);
        self::assertStringContainsString('Included in next beta', $notes);
        self::assertStringContainsString('Add &#91;editor&#93; &#64;user &lt;tag&gt;', $notes);
        self::assertStringContainsString("$repo/compare/v0.1.0...v0.1.2", $notes);
        self::assertSame(2, substr_count($notes, "$repo/commit/"));
        self::assertStringContainsString("$repo/blob/v0.1.2/DEPLOY.md", $notes);
        self::assertStringContainsString("$repo/commits/v0.1.0", betaReleaseNotes($this->directory, $repo, 'v0.1.0', []));

        $existing = ['tagName'=>'v0.1.2', 'author'=>['login'=>'github-actions[bot]'], 'isDraft'=>false,
            'body'=>explode("## Installation\n\n", $notes)[1]];
        self::assertSame($notes, betaReleaseNotes($this->directory, $repo, 'v0.1.2', ['v0.1.0'], $existing));
        foreach ([['author'=>['login'=>'publisher']], ['body'=>'Handwritten'], ['body'=>$notes], ['isDraft'=>true]] as $override) {
            try {
                betaReleaseNotes($this->directory, $repo, 'v0.1.2', [], $override + $existing);
                self::fail('Unexpected overwrite of an existing release.');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('original installation text', $error->getMessage());
            }
        }
    }

    public function testDevelopmentCheckoutRecognizesOnlyTagsInItsOwnHistory(): void
    {
        $this->git('init', '-q');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '--allow-empty', '-qm', 'Release');
        $this->git('tag', 'v0.1.3');
        self::assertTrue(releaseIncludesTag($this->directory, 'v0.1.3'));
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '--allow-empty', '-qm', 'Development');
        $this->git('tag', 'v0.1.4');
        file_put_contents($this->directory . '/local.txt', 'local edits');
        self::assertTrue(releaseIncludesTag($this->directory, 'v0.1.3'));
        self::assertFalse(releaseIncludesTag($this->directory, 'v0.1.5'));
        self::assertFalse(releaseIncludesTag($this->directory, 'v0.1.4~1'));
        $this->git('checkout', '-q', '--detach', 'v0.1.3');
        self::assertFalse(releaseIncludesTag($this->directory, 'v0.1.4'));
    }

    public function testExactTagsRequireACleanCheckout(): void
    {
        self::assertNull(releaseGitTag($this->directory));
        $this->git('init', '-q');
        file_put_contents($this->directory . '/source.txt', 'original');
        $this->git('add', 'source.txt');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '-qm', 'Initial');
        self::assertNull(releaseGitTag($this->directory));
        $this->git('tag', 'v1.2.3');
        self::assertSame('v1.2.3', releaseGitTag($this->directory));
        file_put_contents($this->directory . '/.git/info/exclude', "archive/\n", FILE_APPEND);
        mkdir($this->directory . '/archive');
        self::assertNull(releaseGitTag($this->directory . '/archive'));
        rmdir($this->directory . '/archive');
        file_put_contents($this->directory . '/source.txt', 'changed');
        self::assertNull(releaseGitTag($this->directory));
        $this->git('add', 'source.txt');
        self::assertNull(releaseGitTag($this->directory));
        $this->git('reset', '-q', 'HEAD', '--', 'source.txt');
        $this->git('checkout', '--', 'source.txt');
        $this->git('update-index', '--assume-unchanged', 'source.txt');
        file_put_contents($this->directory . '/source.txt', 'hidden change');
        self::assertNull(releaseGitTag($this->directory));
        $this->git('update-index', '--no-assume-unchanged', 'source.txt');
        $this->git('checkout', '--', 'source.txt');
        $this->git('update-index', '--skip-worktree', 'source.txt');
        self::assertNull(releaseGitTag($this->directory));
        $this->git('update-index', '--no-skip-worktree', 'source.txt');
        file_put_contents($this->directory . '/untracked.txt', 'new');
        self::assertNull(releaseGitTag($this->directory));
        unlink($this->directory . '/untracked.txt');
        $this->git('tag', '1.2.3');
        self::assertSame('v1.2.3', releaseGitTag($this->directory));
        $this->git('tag', '-d', 'v1.2.3');
        self::assertSame('1.2.3', releaseGitTag($this->directory));
        $this->git('tag', 'v2.0.0');
        self::assertNull(releaseGitTag($this->directory));
        $this->git('tag', '-d', '1.2.3', 'v2.0.0');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'tag', '-a', 'v3.0.0-rc.1', '-m', 'Release');
        self::assertSame('v3.0.0-rc.1', releaseGitTag($this->directory));
        $this->git('tag', '-d', 'v3.0.0-rc.1');
        $this->git('tag', 'not-a-version');
        self::assertNull(releaseGitTag($this->directory));
        file_put_contents($this->directory . '/source.txt', 'next commit');
        $this->git('add', 'source.txt');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '-qm', 'Next');
        self::assertNull(releaseGitTag($this->directory));
    }

    public function testReleaseEmbedsTagAndDirtyBuildIdentifier(): void
    {
        $root = realpath(__DIR__ . '/../..');
        foreach (['src', 'public', 'tools', 'library', 'vendor/php'] as $folder) {
            $source = $root . '/' . $folder;
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $item) {
                $target = $this->directory . '/' . $folder . substr($item->getPathname(), strlen($source));
                if ($item->isDir()) { if (!is_dir($target)) mkdir($target, 0700, true); }
                else { if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true); copy($item->getPathname(), $target); }
            }
        }
        foreach (['LICENSE.txt', 'package.json'] as $file) {
            copy($root . '/' . $file, $this->directory . '/' . $file);
        }
        $manifest = json_decode(file_get_contents($root . '/package.json'), true, flags:JSON_THROW_ON_ERROR);
        foreach (array_keys($manifest['dependencies']) as $name) {
            $license = 'node_modules/' . $name . '/LICENSE';
            if (!is_file($root . '/' . $license)) $license .= '.txt';
            $target = $this->directory . '/' . $license;
            if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
            copy($root . '/' . $license, $target);
        }
        file_put_contents($this->directory . '/.gitignore', "/node_modules/\n/vendor/\n/public/assets/\n/dist/\n");
        file_put_contents($this->directory . '/tools/update-keys.json', "null\n");
        $recovery = $this->directory . '.seed';
        $seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
        $public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
        try {
            $this->runTool(['create-update-key.php', $recovery]);
            $first = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
            $this->runTool(['authorize-update-key.php', $recovery, base64_encode($first)]);
            $this->runTool(['authorize-update-key.php', $recovery, base64_encode($public)]);
            $this->runTool(['authorize-update-key.php', $recovery, base64_encode($public)], success:false);
            $keys = json_decode(file_get_contents($this->directory . '/tools/update-keys.json'), true);
            self::assertSame(2, $keys['generation']);
            self::assertSame(base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(
                base64_decode(file_get_contents($recovery))
            ))), $keys['recovery']);
        } finally {
            if (is_file($recovery)) unlink($recovery);
        }
        $this->git('init', '-q');
        $this->git('add', '.');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.test', 'commit', '-qm', 'Release');
        $this->git('tag', 'v1.2.3');
        $assetNames = [];
        $build = function (bool $gitAvailable = true, ?string $override = null) use (&$assetNames): string {
            $env = getenv();
            unset($env['FM_VERSION'], $env['GIT_DIR'], $env['GIT_WORK_TREE']);
            foreach (array_keys($env) as $name) if (str_starts_with($name, 'GIT_CONFIG_')) unset($env[$name]);
            if (!$gitAvailable) $env['PATH'] = '/nonexistent';
            if ($override !== null) $env['FM_VERSION'] = $override;
            $process = proc_open([PHP_BINARY, 'tools/release.php'], [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes, $this->directory, $env);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output);
            $zip = new ZipArchive();
            self::assertTrue($zip->open($this->directory . '/dist/fileMagician.zip') === true);
            $program = $zip->getFromName('index.php');
            $assetNames = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = $zip->getNameIndex($i);
                if (str_starts_with($name,'assets/')) $assetNames[] = $name;
            }
            sort($assetNames);
            $zip->close();
            return $program;
        };
        self::assertSame('v1.2.3', releaseGitTag($this->directory), 'Status before build: ' . releaseGit(['status', '--porcelain', '--untracked-files=normal'], $this->directory));
        $program = $build();
        self::assertStringContainsString("const FM_UPDATE_KEY='" . base64_encode($public) . "';", substr($program,0,512));
        self::assertStringNotContainsString(base64_encode($seed), $program);
        self::assertStringContainsString("const FM_RECOVERY_KEY='" . $keys['recovery'] . "';const FM_KEY_GENERATION=2;", substr($program,0,512));
        $zip = $this->directory . '/dist/fileMagician.zip';
        $this->runTool(['sign-release.php', 'v1.2.3'], ['FM_UPDATE_SIGNING_SEED'=>''], false);
        $this->runTool(['sign-release.php', 'v1.2.3'], ['FM_UPDATE_SIGNING_SEED'=>base64_encode(random_bytes(32))], false);
        $this->runTool(['sign-release.php', 'v1.2.4'], ['FM_UPDATE_SIGNING_SEED'=>base64_encode($seed)], false);
        self::assertFileDoesNotExist($zip . '.sig');
        $this->runTool(['sign-release.php', 'v1.2.3'], ['FM_UPDATE_SIGNING_SEED'=>base64_encode($seed)]);
        $message = FileMagician\Modules\Server\Services\UpdatePackage::message('v1.2.3', $zip);
        $envelope = json_decode(file_get_contents($zip . '.sig'), true);
        self::assertTrue(sodium_crypto_sign_verify_detached(base64_decode($envelope['signature']),$message,$public));
        unset($envelope['signature']);
        self::assertSame($keys, $envelope);
        $originalAssets = $assetNames;
        preg_match("/const FM_VERSION='([^']+)'/", $program, $match);
        self::assertSame('1.2.3', $match[1] ?? '', 'Status after build: ' . releaseGit(['status', '--porcelain', '--untracked-files=normal'], $this->directory));
        self::assertStringContainsString("const FM_BUILD_KIND='tag';", substr($program, 0, 200));
        self::assertStringContainsString("const FM_BUILD_KIND='tag';", substr($build(true, 'v1.2.3'), 0, 200));
        self::assertStringContainsString("const FM_BUILD_KIND='override';", substr($build(false, '1.2.3-rc.1+build.7'), 0, 200));
        self::assertStringContainsString("const FM_RELEASE_TAG='v1.2.3';", substr($program, 0, 250));
        $withoutGit = $build(false);
        self::assertStringContainsString("const FM_RELEASE_TAG='';", substr($withoutGit, 0, 250));
        self::assertMatchesRegularExpression("/const FM_VERSION='dev-[a-f0-9]{12}';const FM_BUILD_KIND='development';/", substr($withoutGit, 0, 200));
        file_put_contents($this->directory . '/src/Modules/Files/Views/index.php', "<div>Updated PHP template</div>", FILE_APPEND);
        self::assertStringContainsString("const FM_BUILD_KIND='override';", substr($build(true, '1.2.3'), 0, 200));
        $dirty = $build();
        self::assertSame($originalAssets,$assetNames,'PHP-only changes must keep all asset URLs stable');
        preg_match("/const FM_BUILD_ID='([a-f0-9]+)'/",$program,$id);
        self::assertStringNotContainsString($id[0],$dirty);
        preg_match("/const FM_VERSION='(dev-[a-f0-9]{12})'/", $dirty, $dirtyVersion);
        self::assertNotEmpty($dirtyVersion[1] ?? null);
        self::assertStringContainsString("const FM_VERSION='" . $dirtyVersion[1] . "';", substr($build(), 0, 140));

        $assets = $this->directory . '/public/assets/';
        file_put_contents($assets . 'js/manager.js',"\nvoid 0;",FILE_APPEND);
        $inventory = json_decode(file_get_contents($assets . '.build.json'),true,flags:JSON_THROW_ON_ERROR);
        $inventory['js/manager.js'] = hash_file('sha256',$assets . 'js/manager.js');
        file_put_contents($assets . '.build.json',json_encode($inventory,JSON_THROW_ON_ERROR));
        $updated = $build();
        $previous = array_values(array_diff($originalAssets,$assetNames));
        self::assertCount(1,$previous);
        $manager = 'assets/js/fm-manager.' . substr($inventory['js/manager.js'],0,16) . '.js';
        self::assertSame([$manager],array_values(array_diff($assetNames,$originalAssets)));
        self::assertStringContainsString($previous[0],$dirty);
        self::assertStringNotContainsString($previous[0],$updated);
        self::assertStringContainsString($manager,$updated);
    }

    private function runTool(array $args, array $env = [], bool $success = true): void
    {
        $process = proc_open([PHP_BINARY, ...$args], [['file','/dev/null','r'],['pipe','w'],['pipe','w']],
            $pipes, $this->directory . '/tools', $env + getenv());
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        self::assertSame($success, proc_close($process) === 0, $output);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->directory)) return;
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        rmdir($this->directory);
    }
}
