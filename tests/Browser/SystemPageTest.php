<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class SystemPageTest extends SiteTest
{
    public static function modes(): iterable
    {
        yield 'fallback file-only' => [false, false];
        yield 'clean file-only' => [true, false];
        yield 'clean indexed' => [true, true];
    }

    #[DataProvider('modes')]
    public function testSystemPage(bool $clean, bool $indexed): void
    {
        if ($indexed && !extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
        $app = $this->unpack('manager/');
        preg_match("/const FM_VERSION='([^']+)'/", file_get_contents($app . 'index.php'), $embeddedVersion);
        preg_match("/const FM_BUILD_KIND='([^']+)'/", file_get_contents($app . 'index.php'), $embeddedKind);
        preg_match("/const FM_BUILD_ID='([^']+)'/", file_get_contents($app . 'index.php'), $embeddedId);
        $buildInfo = FileMagician\Server\BuildInfo::describe($embeddedVersion[1], $embeddedKind[1], $embeddedId[1]);
        $site = $clean
            ? $this->server(['FILEMAGICIAN_SQLITE'=>$indexed ? '1' : '0', 'FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/', router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'))
            : $this->server(['FILEMAGICIAN_SQLITE'=>'0'], prefix:'manager/');
        $site->login($this->password);
        $id = 'scratch/story.txt';
        $site->files('save_content', ['newfile'=>1, 'content'=>base64_encode('Old text'), 'id'=>$id]);
        $file = $site->files('get_content', ['id'=>$id]);
        $site->files('save_content', ['revision'=>$file['info']['revision'], 'content'=>base64_encode('Current text'), 'id'=>$id]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $tools = $page->frameLocator('#workspacePage');
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree');
            $page->click('[data-path="scratch"]')->click('[data-path="scratch/story.txt"]');
            $page->waitForSelector('.tab.active');
            self::assertSame(0, $page->locator('.topbar #activityButton')->count());
            $page->keyboard()->press('Control+Shift+h');
            $tools->locator('.systemNav [data-system-view=history][aria-current=page]')->waitFor();
            $serverPath = $clean ? 'server/' : '?route=server&view=';
            self::assertSame($site->url . $serverPath . 'history', $page->url());

            $tools->locator('#activityResults .activityRecord strong:has-text("story.txt")')->waitFor();
            $tools->locator('.systemNav [data-system-view=server]')->click();
            $tools->locator('#serverSearch')->fill('memory_limit');
            $tools->locator('.serverInfoSearch button')->click();
            Expect::locator($tools->locator('.serverSetting input[aria-label="Value for memory_limit"]'))->toBeVisible();
            $page->setViewportSize(390, 844);
            $tools->locator('.systemNav [data-system-view=versions]')->click();
            Expect::locator($page->locator('.topbar #workspacePageHeading'))->toHaveText('Versions');
            self::assertSame($site->url . $serverPath . 'versions', $page->url());
            $page->goBack();
            $page->waitForSelector('.editor:visible');
            $page->goForward();
            $tools->locator('#activity[data-activity-view=versions]')->waitFor();
            $page->setViewportSize(1280, 800);
            if ($clean) {
                $page->click('#settingsHandler');
                $tools->locator('[data-settings=image]')->click();
                $tools->locator('#settings[data-ready=true]')->waitFor();
                self::assertSame($site->url . 'settings/image', $page->url());
            }
            $page->click('#sidebarExplorer');
            $page->goto($site->url . ($clean ? 'server' : '?route=server'));
            $page->waitForSelector('#serverReport:visible');
            self::assertSame($buildInfo['version'], $page->locator('#buildVersion')->textContent());
            self::assertSame($buildInfo['buildId'], $page->locator('#buildId')->textContent());
            self::assertSame($buildInfo['status'], $page->locator('#buildVerification')->textContent());
            $page->evaluate(<<<'JS'
() => Object.defineProperty(navigator, 'clipboard', {configurable:true, value:{writeText:async text => { window.copiedBuild = text; }}})
JS);
            $page->click('#copyBuildInfo');
            $page->waitForFunction('() => !!window.copiedBuild');
            self::assertSame("fileMagician version: " . $buildInfo['version'] . "\nBuild ID: " . $buildInfo['buildId'] . "\nVerification: " . $buildInfo['status'], $page->evaluate('window.copiedBuild'));
            $page->evaluate(<<<'JS'
() => {
 Object.defineProperty(navigator, 'clipboard', {configurable:true, value:{writeText:async () => { throw new Error('unavailable'); }}});
 document.execCommand = command => { window.fallbackBuild = window.getSelection().toString(); return command === 'copy'; };
}
JS);
            $page->click('#copyBuildInfo');
            $page->waitForFunction('() => !!window.fallbackBuild');
            self::assertSame($page->evaluate('window.copiedBuild'), $page->evaluate('window.fallbackBuild'));
            self::assertStringContainsString('PHP configuration', $page->locator('#serverReport')->textContent());
            $page->click('.systemNav [data-system-view="history"]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $page->click('#activityResults button[aria-label="Compare"]');
            $page->waitForSelector('#activityResults pre:has-text("Old text")');
            $page->click('.systemNav [data-system-view="recent"]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            if (!$indexed) $page->waitForSelector('#shortcutNotice:has-text("Clearing site data")');
            $page->click('#activityResults button[aria-label="Bookmark"]');
            $page->click('.systemNav [data-system-view="bookmarks"]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $page->click('#activityResults button[aria-label="Open"]');
            $page->waitForSelector('.tab.active .open[title="scratch/story.txt"]');
            $page->goto($site->url . $serverPath . 'bookmarks');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $page->click('#activityResults button[aria-label="Unbookmark"]');
            $page->waitForSelector('#activityResults .activityEmpty');
            $page->setViewportSize(390, 844);
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
