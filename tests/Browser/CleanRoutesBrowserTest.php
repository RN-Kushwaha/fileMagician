<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class CleanRoutesBrowserTest extends SiteTest
{
    public static function folders(): array { return [['manager', 'manager'], ['manager space', 'manager%20space']]; }

    #[DataProvider('folders')]
    public function testBrowserRequestsUseCleanPathsAndFallback(string $folder, string $prefix): void
    {
        file_put_contents($this->workspace . '/example #%.php', '<?php echo 42;');
        $app = $this->unpack($folder . '/');
        copy($app . 'assets/images/logo.png', $this->workspace . '/logo #.png');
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
                $matching = array_filter($urls, fn($url) => str_contains($url, $pretty ? '/' . $prefix . '/api/files/node' : '?route=files&operation=get_node'));
                self::assertNotEmpty($matching, implode("\n", $urls));
                $content = array_filter($urls, fn($url) => str_contains($url, $pretty ? '/' . $prefix . '/api/files/content/example%20%23%25.php' : 'operation=get_content&id=example%20%23%25.php'));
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
                self::assertStringContainsString($pretty ? '/' . $prefix . '/image?image=' : '?route=image&image=', $editUrl);
                $page->goto($editUrl);
                Expect::locator($page->locator('#imageName'))->toHaveText('logo #.png');
                self::assertSame($pretty ? '/' . $prefix . '/' : './', $page->locator('.studioBrand')->getAttribute('href'));
                $browser->close();
            }
        } finally {
            $driver->close();
        }
    }
}
