<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class LargeFolderTest extends SiteTest
{
    public static function engines(): array
    {
        return [['chromium'], ['firefox'], ['webkit']];
    }

    #[DataProvider('engines')]
    public function testWindowedNavigationAndSelection(string $engine): void
    {
        $this->unpack();
        mkdir($this->workspace . '/large');
        for ($i = 0; $i < 10500; $i++) touch(sprintf('%s/large/entry-%05d.txt', $this->workspace, $i));
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000, env:$this->browserEnvironment($engine)));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $item = fn(string $name) => $page->locator('#fileLists .itemName[title="' . $name . '"]');
            $page->click('#fileTree [aria-label="Toggle large"]');
            $page->waitForSelector('#fileTree [data-path="large/entry-00000.txt"]');
            self::assertLessThan(180, $page->locator('#fileTree .entry')->count());
            $page->locator('#searchString')->fill('entry-10499');
            $page->waitForSelector('#fileTree mark:has-text("entry-10499")');
            $page->locator('#searchString')->fill('');
            $page->evaluate('document.querySelector("#explorer").scrollTop = 0');
            $page->click('#fileTree [data-path="large"]');
            $first = $item('entry-00000.txt');
            $last = $item('entry-10499.txt');
            $first->click();
            $first->focus();
            $page->keyboard()->press('End');
            $page->waitForSelector('#fileLists .itemName[title="entry-10499.txt"]:focus');
            $last->click(['modifiers'=>['Shift']]);
            self::assertSame('true', $page->locator('#selectAll')->getAttribute('aria-pressed'));
            foreach (['list', 'grid', 'columns'] as $mode) {
                $page->click('#folderViewButton')->click('#view-' . $mode);
                $page->evaluate('document.querySelector("#fileLists").scrollTop = 0');
                $page->waitForSelector('#fileLists .itemName[title="entry-00000.txt"][aria-pressed=true]');
                $page->evaluate('document.querySelector("#fileLists").scrollTop = 1e7');
                $page->waitForSelector('#fileLists .itemName[title="entry-10499.txt"][aria-pressed=true]');
                self::assertLessThan(250, $page->locator('#fileLists .folderItem')->count());
            }
            $page->click('#folderFind');
            $page->locator('#folderSearch')->fill('entry-00012');
            self::assertSame(1, $page->locator('#fileLists .selected')->count());
            self::assertSame('entry-00012.txt', $page->locator('#fileLists .selected .itemName')->textContent());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
