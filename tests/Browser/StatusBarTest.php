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
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/sample.png');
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
            self::assertSame(0, $page->locator('#metadata .footerStatus :is(button, select)')->count());
            Expect::locator($page->locator('.topbar #sidebarNotes'))->toBeVisible();
            Expect::locator($page->getByRole('link', ['name'=>'Page builder (opens in a new tab)']))->toBeVisible();
            self::assertSame(1, $page->locator('#metadata .footerLinks a:not(.appVersion)')->count());
            $page->locator('#fileLists [title="sample.txt"]')->click();
            Expect::locator($page->locator('#details'))->toContainText('sample.txt');
            Expect::locator($page->locator('#details'))->toContainText('Created ');
            self::assertStringNotContainsString('Modified ', $page->locator('#details')->textContent());
            $page->locator('#fileTree .entry-name[aria-label="sample.txt"]')->click();
            $page->waitForSelector('.editor.ace_editor:visible');
            self::assertStringNotContainsString('Modified ', $page->locator('#details')->textContent());
            self::assertMatchesRegularExpression('/^[0-7]{3,4}\x{2003}.*\x{2003}Created /u', $page->locator('#details')->textContent());
            $titles = $page->evaluate('Array.from(document.querySelectorAll("#details > span"), item => item.title)');
            self::assertStringStartsWith('Permissions (octal): ', $titles[0]);
            self::assertSame('true', $page->locator('#details .statusPermission svg')->getAttribute('aria-hidden'));
            self::assertStringStartsWith('Size: ', $titles[1]);
            self::assertStringStartsWith('Created: ', $titles[2]);
            Expect::locator($page->locator('#line'))->toContainText('Ln 1, Col 1');
            self::assertSame('Cursor position: line 1, column 1', $page->locator('.status-position')->getAttribute('title'));
            self::assertSame('Syntax highlighting: Plain text', $page->locator('.status-language')->getAttribute('title'));
            self::assertStringContainsString('indentation width', $page->locator('#statusIndent')->getAttribute('title'));
            self::assertStringContainsString('encoding used when saving', $page->locator('#statusEncoding')->getAttribute('title'));
            self::assertStringContainsString('line endings', $page->locator('#statusEnding')->getAttribute('title'));
            self::assertNotEmpty($page->locator('.appVersion')->getAttribute('title'));
            self::assertSame('Support fileMagician', $page->locator('.footerLinks a:text-is("Buy me a coffee")')->getAttribute('title'));
            self::assertSame('Open the fileMagician repository', $page->locator('.footerBrand a')->getAttribute('title'));
            self::assertStringNotContainsString('Saved', $page->locator('#line')->textContent());
            self::assertStringNotContainsString('·', $page->locator('#metadata .footerStatus')->textContent());
            Expect::locator($page->locator('#statusIndent'))->toHaveText('Spaces: 4');
            $page->click('#statusIndent');
            self::assertSame(['1 space','2 spaces','3 spaces','4 spaces','6 spaces'], $page->evaluate('Array.from(document.querySelectorAll("#statusIndentMenu button"), button => button.textContent)'));
            $page->keyboard()->press('Escape');
            self::assertSame('statusIndent', $page->evaluate('document.activeElement.id'));
            $page->click('#statusIndent');
            $page->click('#statusIndentMenu [data-value="2"]');
            self::assertSame(2, $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).session.getTabSize()'));
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).selectAll()');
            self::assertStringNotContainsString('selected', $page->locator('#line')->textContent());
            $position = $page->evaluate('document.querySelector("#line .status-language").getBoundingClientRect().left');
            $page->evaluate(<<<'JS'
                () => {
                    const editor = ace.edit(document.querySelector('.editor:not([hidden])'));
                    editor.setValue(Array(150).fill('x'.repeat(150)).join('\n'), -1);
                    editor.moveCursorTo(99, 99);
                }
                JS);
            Expect::locator($page->locator('#line'))->toContainText('Ln 100, Col 100');
            self::assertSame('Cursor position: line 100, column 100', $page->locator('.status-position')->getAttribute('title'));
            self::assertEqualsWithDelta($position, $page->evaluate('document.querySelector("#line .status-language").getBoundingClientRect().left'), 1);
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("first\\nsecond\\n", -1)');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const details = document.querySelector('#details').getBoundingClientRect();
                    const line = document.querySelector('#line').getBoundingClientRect();
                    return line.left - details.right >= 12 && Math.abs(line.right - document.querySelector('.footerStatus').getBoundingClientRect().right) < 2;
                }
                JS));
            $page->click('#tabMenuButton');
            $page->locator('#editorLineEndings')->selectOption('windows');
            $page->waitForSelector('.tab.active.unsaved');
            self::assertStringNotContainsString('Unsaved', $page->locator('#line')->textContent());
            $page->keyboard()->press('Escape');
            $page->click('#saveTab');
            $page->waitForSelector('.tab.active:not(.unsaved)');
            self::assertSame("first\r\nsecond\r\n", file_get_contents($this->workspace . '/sample.txt'));
            $page->locator('#fileTree .entry-name[aria-label="different.txt"]')->click();
            $page->waitForSelector('.tab.active .open[title="different.txt"]');
            Expect::locator($page->locator('#details'))->toContainText('Created ');
            Expect::locator($page->locator('#details'))->toContainText('Modified ');
            self::assertStringStartsWith('Last modified: ', $page->locator('#details > span')->last()->getAttribute('title'));
            self::assertEqualsWithDelta($position, $page->evaluate('document.querySelector("#line .status-language").getBoundingClientRect().left'), 1);
            Expect::locator($page->locator('#statusIndent'))->toHaveText('Spaces: 4');
            $page->locator('.tab .open[title="sample.txt"]')->click();
            Expect::locator($page->locator('#statusIndent'))->toHaveText('Spaces: 2');
            $page->locator('#fileTree .entry-name[aria-label="sample.png"]')->click();
            $page->waitForSelector('#imageEditor:not([hidden]) img');
            Expect::locator($page->locator('#details'))->toContainText('×');
            $page->click('#imageZoom[aria-label="Show image at actual size"]');
            self::assertTrue($page->locator('#imageEditor img')->evaluate('image => image.classList.contains("actualSize")'));
            $page->locator('#fileTree .entry-name[aria-label="sample.pdf"]')->click();
            Expect::locator($page->locator('#details'))->toContainText('PDF');
            Expect::locator($page->locator('#docViewer a[download]'))->toBeVisible();
            self::assertSame(0, $page->locator('#metadata .footerStatus :is(button, select)')->count());
            self::assertSame(0, $page->locator('#profileMenu .profileLinks')->count());
            self::assertSame('https://www.buymeacoffee.com/RNkushwaha', $page->locator('.footerLinks a:text-is("Buy me a coffee")')->getAttribute('href'));
            $page->setViewportSize(390, 844);
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
