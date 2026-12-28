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
        $buildInfo = FileMagician\Modules\Server\Services\BuildInfo::describe($embeddedVersion[1], $embeddedKind[1], $embeddedId[1]);
        // A host variable must never change the version embedded at build time.
        $this->env['FM_VERSION'] = '98.76.54-host';
        $site = $clean
            ? $this->server(['FM_SQLITE'=>$indexed ? '1' : '0', 'FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/', router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'))
            : $this->server(['FM_SQLITE'=>'0'], prefix:'manager/');
        $site->login($this->password);
        $site->request($clean ? 'settings' : '?route=settings', status:404);
        if ($clean) $site->request('settings/image', status:404);
        $html = $site->request($clean ? 'server' : '?route=server');
        self::assertMatchesRegularExpression('~id="sidebarServer"[^>]*aria-current="page"[^>]*><svg\b~', $html);
        self::assertMatchesRegularExpression('~id="toggleExplorer"[^>]*>\s*<svg\b~', $html);
        self::assertMatchesRegularExpression('~id="profileButton"[^>]*>\s*<svg\b~', $html);
        $id = 'scratch/story.txt';
        $site->files('save_content', ['newfile'=>1, 'content'=>base64_encode('Old text'), 'id'=>$id]);
        $file = $site->files('get_content', ['id'=>$id]);
        $site->files('save_content', ['revision'=>$file['info']['revision'], 'content'=>base64_encode('Current text'), 'id'=>$id]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree');
            $page->click('[data-path="scratch"]')->click('[data-path="scratch/story.txt"]');
            $page->waitForSelector('.tab.active');
            self::assertSame(0, $page->locator('.topbar #activityButton')->count());
            $workspaceUrl = $page->url();
            $server = $page->waitForPopup(fn() => $page->keyboard()->press('Control+Shift+h'));
            $server->waitForSelector('.systemNav [data-system-view=history][aria-current=page]');
            $serverPath = $clean ? 'server/' : '?route=server&view=';
            self::assertSame($site->url . $serverPath . 'history', $server->url());
            $server->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $server->click('.systemNav [data-system-view=server]');
            $server->locator('#serverSearch')->fill('memory_limit');
            $server->click('.serverInfoSearch button');
            Expect::locator($server->locator('.serverSetting input[aria-label="Value for memory_limit"]'))->toBeVisible();
            $server->setViewportSize(390, 844);
            $server->click('.systemNav [data-system-view=versions]');
            Expect::locator($server->locator('.topbar #workspacePageHeading'))->toHaveText('Versions');
            self::assertSame($site->url . $serverPath . 'versions', $server->url());
            $server->goBack();
            $server->waitForSelector('#serverReport');
            $server->goForward();
            $server->waitForSelector('#activity[data-activity-view=versions]');
            self::assertSame(0, $server->locator('iframe:visible')->count());
            $server->close();
            self::assertSame($workspaceUrl, $page->url());
            $page->waitForSelector('.editor:visible');
            $page->setViewportSize(1280, 800);
            if ($clean) {
                $page->click('#settingsHandler');
                $page->click('#settingsDrawer [data-settings=image]');
                $page->waitForSelector('#settings[data-ready=true]');
                $drawerUrl = $workspaceUrl . '?settings=image';
                self::assertSame($drawerUrl, $page->url());
                $page->reload();
                $page->waitForSelector('#settingsDrawer [data-settings=image][aria-current=page]');
                $page->waitForSelector('.tab.active .open[title="scratch/story.txt"]');
                self::assertSame($drawerUrl, $page->url());
                $page->click('#settingsDrawer [data-close]');
                $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
                self::assertSame($workspaceUrl, $page->url());
            }
            $page = $page->waitForPopup(fn() => $page->click('#sidebarServer'));
            $page->waitForSelector('#serverReport:visible');
            self::assertSame(1, $page->locator('.topbar')->count());
            $serverUrl = $page->url();
            $page->evaluate('window.originalReport = document.getElementById("serverReport")');
            $page->setViewportSize(390, 844);
            $page->waitForSelector('.sidebarTabs #sidebarServer[aria-current=page]:visible');
            $page->click('.topbar > #settingsHandler');
            $page->waitForSelector('#settingsDrawer #settings[data-ready=true]');
            $page->click('#settingsDrawer [data-settings=appearance]');
            $page->waitForSelector('#settingsDrawer #appearanceMode');
            $drawerUrl = $serverUrl . ($clean ? '?' : '&') . 'settings=appearance';
            self::assertSame($drawerUrl, $page->url());
            self::assertSame(1, $page->locator('#systemSidebar')->count());
            self::assertSame(0, $page->locator('#settingsDrawer iframe')->count());
            $page->keyboard()->press('Escape');
            $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
            self::assertTrue($page->evaluate('window.originalReport === document.getElementById("serverReport")'));
            self::assertSame($serverUrl, $page->url());
            $page->goto($drawerUrl);
            $page->waitForSelector('#settingsDrawer #appearanceMode');
            $page->reload();
            $page->waitForSelector('#settingsDrawer #appearanceMode');
            self::assertSame($drawerUrl, $page->url());
            $page->keyboard()->press('Escape');
            $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
            $page->setViewportSize(1280, 800);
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
