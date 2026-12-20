<?php
declare(strict_types=1);

use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class EditorEncodingTest extends SiteTest
{
    public function testEncodingAndLineEndingMenusPreserveBytes(): void
    {
        $text = "Café 😀\nsecond\n";
        file_put_contents($this->workspace . '/unicode.txt', $text);
        file_put_contents($this->workspace . '/little.txt', "\xff\xfe" . iconv('UTF-8', 'UTF-16LE', $text));
        file_put_contents($this->workspace . '/bom.txt', "\xef\xbb\xbf" . $text);
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->locator('#fileTree .entry-name[aria-label="unicode.txt"]')->click();
            $page->waitForSelector('.editor.ace_editor:visible');
            Expect::locator($page->locator('#statusEncoding'))->toHaveText('UTF-8');
            $page->click('#statusEncoding');
            self::assertSame(['UTF-8', 'UTF-8 with BOM', 'UTF-16 LE', 'UTF-16 BE'], $page->evaluate('Array.from(document.querySelectorAll("#statusEncodingMenu button"), item => item.textContent)'));
            $page->click('#statusEncodingMenu [data-value="utf16be"]');
            $page->waitForSelector('.tab.active.unsaved');
            $page->click('#statusEnding');
            $page->click('#statusEndingMenu [data-value="windows"]');
            Expect::locator($page->locator('#statusEnding'))->toHaveText('CRLF');
            $page->click('#saveTab');
            $page->waitForSelector('.tab.active:not(.unsaved)');
            self::assertSame("\xfe\xff" . iconv('UTF-8', 'UTF-16BE', str_replace("\n", "\r\n", $text)), file_get_contents($this->workspace . '/unicode.txt'));
            $page->reload();
            $page->waitForSelector('.editor.ace_editor:visible');
            Expect::locator($page->locator('#statusEncoding'))->toHaveText('UTF-16 BE');
            Expect::locator($page->locator('#statusEnding'))->toHaveText('CRLF');
            self::assertSame(str_replace("\n", "\r\n", $text), $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            foreach (['little.txt'=>'UTF-16 LE', 'bom.txt'=>'UTF-8 with BOM'] as $name => $label) {
                $page->locator('#fileTree .entry-name[aria-label="' . $name . '"]')->click();
                $page->waitForSelector('.tab.active .open[title="' . $name . '"]');
                Expect::locator($page->locator('#statusEncoding'))->toHaveText($label);
                self::assertSame($text, $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
                $page->click('#saveTab');
                $page->waitForSelector('.tab.active:not(.unsaved)');
            }
            self::assertSame("\xff\xfe" . iconv('UTF-8', 'UTF-16LE', $text), file_get_contents($this->workspace . '/little.txt'));
            self::assertSame("\xef\xbb\xbf" . $text, file_get_contents($this->workspace . '/bom.txt'));
            $page->evaluate('() => { ace.edit(document.querySelector(".editor:not([hidden])")).setValue(String.fromCharCode(0xd800)); }');
            $page->click('#saveTab');
            $page->waitForSelector('#msg:has-text("invalid Unicode character")');
            self::assertSame("\xef\xbb\xbf" . $text, file_get_contents($this->workspace . '/bom.txt'));
            self::assertTrue($page->locator('.tab.active.unsaved')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
