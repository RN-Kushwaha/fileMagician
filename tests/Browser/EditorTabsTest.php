<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class EditorTabsTest extends SiteTest
{
    public function testTabActionsTargetTheClickedFile(): void
    {
        $app = $this->unpack('manager/');
        foreach (['one.txt','two.md','three.txt'] as $name) file_put_contents($this->workspace . '/' . $name, $name);
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:8000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            foreach (['one.txt','two.md','three.txt'] as $name) {
                $page->click('[data-path="' . $name . '"]');
                $page->waitForSelector('.tab.active .open[title="' . $name . '"]');
            }
            foreach (['findTab','replaceTab','saveTab','new-tab'] as $id) {
                $page->waitForSelector("#$id svg");
            }
            $page->click('#findTab');
            $page->waitForSelector('.ace_search_field');
            $page->click('.ace_searchbtn_close');
            $page->click('#replaceTab');
            $page->waitForSelector('.ace_replace_form');
            $page->click('.ace_searchbtn_close');
            $middle = $page->locator('.tab .open[title="two.md"]');
            $page->evaluate(<<<'JS'
Object.defineProperty(navigator, 'clipboard', {
    configurable: true,
    value: {writeText: async text => { window.copiedText = text; }}
})
JS);
            $middle->click(['button'=>'right']);
            $page->click('#tabMenu [data-tabs="copy-link"]');
            self::assertSame($site->url . 'files/two.md', $page->evaluate('window.copiedText'));
            $middle->press('Shift+F10');
            $page->click('#tabMenu button:text-is("Copy relative path")');
            self::assertSame('two.md', $page->evaluate('window.copiedText'));
            $middle->click(['button'=>'right']);
            $page->click('#tabMenu button:text-is("Copy full path")');
            self::assertSame(realpath($this->workspace . '/two.md'), $page->evaluate('window.copiedText'));
            self::assertSame($site->url . 'files/three.txt', $page->url());
            $middle->click(['button'=>'right']);
            $page->click('#tabMenu [data-tabs=left]');
            self::assertSame(0,$page->locator('.tab .open[title="one.txt"]')->count());
            self::assertSame('three.txt',$page->locator('.tab.active .open')->textContent());
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("draft")');
            $middle->click(['button'=>'right']);
            $page->click('#tabMenu [data-tabs=others]');
            $page->click('.decision button[aria-label="Cancel"]');
            self::assertSame(2,$page->locator('#filesTab .tab')->count());
            $middle->press('Shift+F10');
            $page->click('#tabMenu [data-tabs=close]');
            $page->waitForSelector('.tab.unsaved .open[title="three.txt"]');
            self::assertSame(1,$page->locator('#filesTab .tab')->count());
            $source = $page->locator('.tab .open[title="three.txt"]');
            $source->click(['button'=>'right']);
            $page->click('[data-tabs=duplicate]');
            $page->click('#nameDialog button.primary');
            $page->waitForSelector('.tab.active.unsaved .open[title="three-copy.txt"]');
            self::assertFileDoesNotExist($this->workspace . '/three-copy.txt');
            self::assertSame('draft',$page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            $page->locator('.tab.active .open')->click(['button'=>'right']);
            $page->waitForSelector('#tabMenu [data-tabs="copy-link"]:disabled');
            $page->click('#tabMenu button:text-is("Copy relative path")');
            self::assertSame('three-copy.txt', $page->evaluate('window.copiedText'));
            $page->click('#saveTab');
            $page->waitForSelector('.tab.active:not(.unsaved) .open[title="three-copy.txt"]');
            self::assertSame('draft',file_get_contents($this->workspace . '/three-copy.txt'));
            self::assertSame('three.txt',file_get_contents($this->workspace . '/three.txt'));
            $source->click(['button'=>'right']);
            $page->click('[data-tabs=compare]');
            $page->waitForSelector('#diffLeft .removed:has-text("three.txt")');
            $page->waitForSelector('#diffRight .added:has-text("draft")');
            $page->locator('#diffGrip')->hover();
            $box = $page->locator('#diffGrip')->boundingBox();
            $mouse = $page->mouse();
            $mouse->move($box['x']+4,$box['y']+20);
            $mouse->down();
            $mouse->move($box['x']+100,$box['y']+20);
            $mouse->up();
            self::assertTrue($page->evaluate('document.querySelector("#diffLeft").offsetWidth > document.querySelector("#diffRight").offsetWidth'));
            $page->locator('#diffTarget')->selectOption('1');
            $page->waitForSelector('#diffPosition:has-text("Identical text")');
            $page->click('[aria-label="Close comparison"]');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
