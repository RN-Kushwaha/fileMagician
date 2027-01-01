<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class CleanRoutesBrowserTest extends SiteTest
{
    public static function folders(): array { return [['manager', 'manager'], ['manager space', 'manager%20space'], ['mé', 'm%c3%a9']]; }

    public function testWorkspacePanelsAndSettingsKeepTheirLinks(): void
    {
        $app = $this->unpack();
        $site = $this->server(['FM_TEST_ROOT'=>$app], router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $page = $driver->chromium()->launch()->newPage();
            $page->goto($site->url . '?panel=bookmarks');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#bookmarkPanel:visible');
            self::assertSame($site->url . 'bookmarks', $page->url());
            $page->click('#settingsHandler');
            $page->waitForSelector('#settings[data-ready=true]');
            self::assertSame($site->url . 'bookmarks?settings=editor', $page->url());
            $page->reload();
            $page->waitForSelector('#bookmarkPanel:visible');
            $page->waitForSelector('#settings[data-ready=true]');
            $page->click('#settingsDrawer [data-close]');
            $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
            self::assertSame($site->url . 'bookmarks', $page->url());
            $page->click('#sidebarSource');
            self::assertSame($site->url . 'source', $page->url());
            $page->reload();
            $page->waitForSelector('#sourcePanel:visible');
            $page->click('#sidebarExplorer');
            self::assertSame($site->url, $page->url());
            $page->click('#consoleButton');
            $page->waitForSelector('#transcript .xterm');
            self::assertSame($site->url . 'terminal', $page->url());
            $page->click('#consoleButton');
            $page->click('#settingsHandler');
            $page->click('#settingsDrawer [data-settings=appearance]');
            $page->waitForSelector('#settingsDrawer [data-settings=appearance][aria-current=page]');
            self::assertSame($site->url . 'settings/appearance', $page->url());
            $page->reload();
            $page->waitForSelector('#settingsDrawer [data-settings=appearance][aria-current=page]');
            $page->click('#settingsDrawer [data-close]');
            $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
            self::assertSame($site->url, $page->url());
            self::assertSame([], $page->pageErrors());
        } finally { $driver->close(); }
    }

    public function testFallbackRequestsFromPrettyDatabaseAndNestedImagePages(): void
    {
        $app = $this->unpack('manager space/');
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/scratch/logo.png');
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager%20space',
            'FM_TEST_NO_REWRITE_FLAG'=>'1', 'FM_SQLITE'=>'0'], prefix:'manager%20space/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url . 'database');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->locator('[name=signin]')->click();
            $page->waitForSelector('#dbEmptyStatus:has-text("No database connections yet")');
            $page->goto($site->url . 'database');
            $page->waitForSelector('#dbEmptyStatus:has-text("No database connections yet")');
            self::assertTrue($page->locator('#dbNewQuery')->isDisabled());
            $page->goto($site->url . 'image/scratch/logo.png');
            $page->waitForSelector('#tools:not([disabled])');
            Expect::locator($page->locator('#imageName'))->toHaveText('scratch/logo.png');
            $page->reload();
            $page->waitForSelector('#tools:not([disabled])');
            $urls = $page->evaluate('performance.getEntriesByType("resource").map(entry => entry.name)');
            self::assertNotEmpty(array_filter($urls, fn($url) => str_contains($url, '/manager%20space/?route=files&')));
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    #[DataProvider('folders')]
    public function testBrowserRequestsUseCleanPathsAndFallback(string $folder, string $prefix): void
    {
        $canonicalPrefix = rawurlencode($folder);
        file_put_contents($this->workspace . '/example #%.php', '<?php echo 42;');
        $app = $this->unpack($folder . '/');
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/logo #.png');
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/scratch/图 + %.png');
        $clean = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/' . $prefix], prefix:$prefix . '/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $fallback = $this->server(prefix:$prefix . '/');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000));
        try {
            foreach ([[$clean, true], [$fallback, false]] as [$site, $pretty]) {
                $browser = $driver->chromium()->launch();
                $page = $browser->newPage();
                $page->goto($site->url);
                $page->locator('#inputEmail')->fill(self::EMAIL);
                $page->locator('#inputPassword')->fill($this->password);
                $page->locator('[name=signin]')->click();
                $page->waitForSelector('#fileTree .entry-name');
                $page->locator('#fileTree .entry-name[aria-label="example #%.php"]')->click();
                $page->waitForSelector('.tab.active .open[title="example #%.php"]');
                $urls = $page->evaluate('performance.getEntriesByType("resource").map(entry => entry.name)');
                $matching = array_filter($urls, fn($url) => str_contains($url, $pretty ? '/' . $canonicalPrefix . '/api/files/node' : '?route=files&operation=get_node'));
                self::assertNotEmpty($matching, implode("\n", $urls));
                $content = array_filter($urls, fn($url) => str_contains($url, $pretty ? '/' . $canonicalPrefix . '/api/files/content/example%20%23%25.php' : 'operation=get_content&id=example%20%23%25.php'));
                self::assertNotEmpty($content, implode("\n", $urls));
                $page->click('#consoleButton');
                $page->waitForSelector('#transcript .xterm');
                $page->keyboard()->type('ls');
                $page->keyboard()->press('Enter');
                $page->waitForSelector('.workspaceScreen[aria-busy=false]');
                Expect::locator($page->locator('#transcript'))->toContainText('example #%.php');
                $page->click('#consoleButton');
                $page->locator('#fileTree .entry-name[aria-label="logo #.png"]')->click();
                $page->waitForSelector('#imageEditor:not([hidden])');
                $editUrl = $page->evaluate('document.querySelector("#editImage").href');
                self::assertStringContainsString($pretty ? '/' . $canonicalPrefix . '/image/logo%20%23.png' : '?route=image&image=', $editUrl);
                $page->goto($editUrl);
                Expect::locator($page->locator('#imageName'))->toHaveText('logo #.png');
                $page->reload();
                Expect::locator($page->locator('#imageName'))->toHaveText('logo #.png');
                self::assertSame('/' . $canonicalPrefix . '/', $page->locator('.topbar #sidebarExplorer')->getAttribute('href'));
                if ($pretty && $prefix !== $canonicalPrefix) {
                    $page->goto(str_replace('/' . $canonicalPrefix . '/', '/' . $prefix . '/', $editUrl));
                    Expect::locator($page->locator('#imageName'))->toHaveText('logo #.png');
                    $page->goto($site->url . 'files/example%20%23%25.php');
                    $page->waitForSelector('.tab.active .open[title="example #%.php"]');
                    $page->reload();
                    $page->waitForSelector('.tab.active .open[title="example #%.php"]');
                }
                $nested = $site->url . ($pretty ? 'image/scratch/%E5%9B%BE%20%2B%20%25.png' : '?route=image&image=scratch%2F%E5%9B%BE%20%2B%20%25.png');
                $page->goto($nested);
                Expect::locator($page->locator('#imageName'))->toHaveText('scratch/图 + %.png');
                $page->reload();
                Expect::locator($page->locator('#imageName'))->toHaveText('scratch/图 + %.png');
                $browser->close();
            }
        } finally {
            $driver->close();
        }
    }
}
