<?php
declare(strict_types=1);

use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class StatusBarTest extends SiteTest
{
    public function testContextInformationFollowsWorkspace(): void
    {
        $app = $this->unpack();
        file_put_contents($this->workspace . '/sample.txt', "first\nsecond\n");
        for ($attempt = 0; $attempt < 3; $attempt++) {
            touch($this->workspace . '/sample.txt', time());
            clearstatcache(true, $this->workspace . '/sample.txt');
            if (filectime($this->workspace . '/sample.txt') === filemtime($this->workspace . '/sample.txt')) break;
        }
        self::assertSame(filectime($this->workspace . '/sample.txt'), filemtime($this->workspace . '/sample.txt'));
        file_put_contents($this->workspace . '/different.txt', 'different');
        touch($this->workspace . '/different.txt', 946684800);
        file_put_contents($this->workspace . '/sample.pdf', '%PDF-1.4');
        copy($app . 'images/logo.png', $this->workspace . '/sample.png');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileLists [title="sample.txt"]');
            self::assertSame(0, $page->locator('#metadata button, #metadata select')->count());
            self::assertSame(1, $page->locator('#metadata .footerLinks a')->count());
            $page->locator('#fileLists [title="sample.txt"]')->click();
            Expect::locator($page->locator('#details'))->toContainText('sample.txt');
            Expect::locator($page->locator('#details'))->toContainText('Created ');
            self::assertStringNotContainsString('Modified ', $page->locator('#details')->textContent());
            $page->locator('#fileTree .entry-name[aria-label="sample.txt"]')->click();
            $page->waitForSelector('.editor.ace_editor:visible');
            self::assertStringNotContainsString('Modified ', $page->locator('#details')->textContent());
            Expect::locator($page->locator('#line'))->toContainText('Ln 1, Col 1');
            Expect::locator($page->locator('#line'))->toContainText('Saved');
            $page->click('#tabMenuButton');
            $page->locator('#editorLineEndings')->selectOption('windows');
            Expect::locator($page->locator('#line'))->toContainText('Unsaved');
            $page->keyboard()->press('Escape');
            $page->click('#saveTab');
            Expect::locator($page->locator('#line'))->toContainText('Saved');
            self::assertSame("first\r\nsecond\r\n", file_get_contents($this->workspace . '/sample.txt'));
            $page->locator('#fileTree .entry-name[aria-label="different.txt"]')->click();
            $page->waitForSelector('.tab.active .open[title="different.txt"]');
            Expect::locator($page->locator('#details'))->toContainText('Created ');
            Expect::locator($page->locator('#details'))->toContainText('Modified ');
            $page->locator('#fileTree .entry-name[aria-label="sample.png"]')->click();
            $page->waitForSelector('#imageEditor:not([hidden]) img');
            Expect::locator($page->locator('#details'))->toContainText('×');
            $page->click('#imageZoom[aria-label="Show image at actual size"]');
            self::assertTrue($page->locator('#imageEditor img')->evaluate('image => image.classList.contains("actualSize")'));
            $page->locator('#fileTree .entry-name[aria-label="sample.pdf"]')->click();
            Expect::locator($page->locator('#details'))->toContainText('PDF');
            Expect::locator($page->locator('#docViewer a[download]'))->toBeVisible();
            self::assertSame(0, $page->locator('#metadata button, #metadata select')->count());
            self::assertSame(0, $page->locator('#profileMenu .profileLinks')->count());
            self::assertSame('https://www.buymeacoffee.com/RNkushwaha', $page->locator('.footerLinks a:text-is("Buy me a coffee")')->getAttribute('href'));
            $page->setViewportSize(390, 844);
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
