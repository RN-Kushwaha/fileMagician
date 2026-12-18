<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class FolderSelectionTest extends SiteTest
{
    public function testSelectionContextMenuAndResizableColumns(): void
    {
        $this->unpack();
        foreach (['a.txt','b.txt','c.txt'] as $name) file_put_contents($this->workspace . '/' . $name, $name);
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $item = fn(string $name) => $page->locator('#fileLists .itemName[title="' . $name . '"]');
            $selected = fn() => $page->evaluate('Array.from(document.querySelectorAll("#fileLists .selected .itemName"), item => item.title).sort()');
            $item('a.txt')->click();
            self::assertSame(['a.txt'], $selected());
            $item('c.txt')->click(['modifiers'=>['Meta']]);
            self::assertSame(['a.txt','c.txt'], $selected());
            $item('b.txt')->click(['modifiers'=>['Shift']]);
            self::assertSame(['b.txt','c.txt'], $selected());
            $item('scratch')->click(['modifiers'=>['Meta']]);
            self::assertSame(['b.txt','c.txt','scratch'], $selected());
            $item('b.txt')->click(['button'=>'right']);
            self::assertSame(['b.txt','c.txt','scratch'], $selected());
            self::assertGreaterThan(5, $page->locator('#folderContext:popover-open button svg')->count());
            $page->click('#folderContext [aria-label="Delete"]');
            $page->waitForSelector('.decision:has-text("3 selected items")');
            $page->click('.decision [aria-label="Cancel"]');
            self::assertFileExists($this->workspace . '/b.txt');
            $item('a.txt')->click();
            $item('c.txt')->click(['modifiers'=>['Meta']]);
            $item('c.txt')->click(['button'=>'right']);
            $page->click('#folderContext [aria-label="Copy"]');
            $page->locator('#fileLists')->click(['button'=>'right', 'position'=>['x'=>5, 'y'=>300]]);
            $page->click('#folderContext [aria-label="Paste"]');
            $page->waitForSelector('#fileLists .itemName[title="c-copy.txt"]');
            self::assertSame('a.txt', file_get_contents($this->workspace . '/a-copy.txt'));
            self::assertSame('c.txt', file_get_contents($this->workspace . '/c-copy.txt'));
            $copied = $page->locator('#msg .toast:has-text("Copied.")');
            $copied->locator('.dismissToast')->click();
            $copied->waitFor(['state'=>'detached']);
            $item('scratch')->click(['button'=>'right']);
            $page->click('#folderContext [aria-label="Paste into folder"]');
            $page->waitForSelector('#msg:has-text("Copied.")');
            self::assertSame('a.txt', file_get_contents($this->workspace . '/scratch/a.txt'));
            self::assertSame('c.txt', file_get_contents($this->workspace . '/scratch/c.txt'));
            $page->click('#folderViewButton')->click('#view-grid');
            $item('a.txt')->click();
            $item('b.txt')->click(['modifiers'=>['Meta']]);
            self::assertSame(['a.txt','b.txt'], $selected());
            $page->click('#multiSelect');
            $item('a.txt')->click();
            $item('c.txt')->click();
            self::assertSame(['b.txt','c.txt'], $selected());
            $page->click('#multiSelect');
            $item('c.txt')->focus();
            $page->keyboard()->press('Delete');
            $page->waitForSelector('.decision:has-text("2 selected items")');
            $page->click('.decision [aria-label="Cancel"]');
            $page->click('#folderViewButton')->click('#view-columns');
            $item('scratch')->click();
            $page->waitForSelector('.ancestorColumn .columnGrip');
            $grip = $page->locator('.ancestorColumn .columnGrip')->first();
            $before = $page->evaluate('document.querySelector(".ancestorColumn").getBoundingClientRect().width');
            $box = $grip->boundingBox();
            $page->mouse()->move($box['x'] + 3, $box['y'] + 20);
            $page->mouse()->down();
            $page->mouse()->move($box['x'] + 83, $box['y'] + 20);
            $page->mouse()->up();
            $after = $page->evaluate('document.querySelector(".ancestorColumn").getBoundingClientRect().width');
            self::assertGreaterThan($before + 60, $after);
            $grip->focus();
            $page->keyboard()->press('ArrowLeft');
            $resized = $page->evaluate('document.querySelector(".ancestorColumn").getBoundingClientRect().width');
            self::assertLessThan($after, $resized);
            $page->locator('.ancestorColumn [title="a.txt"]')->click(['button'=>'right']);
            $page->waitForSelector('#folderContext:popover-open [aria-label="Rename"]');
            self::assertSame('Workspace', $page->locator('#folderName')->textContent());
            $page->goto($site->url);
            $item('scratch')->click();
            $page->waitForSelector('.ancestorColumn .columnGrip');
            self::assertEqualsWithDelta($resized, $page->evaluate('document.querySelector(".ancestorColumn").getBoundingClientRect().width'), 2);
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
