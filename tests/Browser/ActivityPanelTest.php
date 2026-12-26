<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;
use PHPUnit\Framework\Attributes\DataProvider;

final class ActivityPanelTest extends SiteTest
{
    public function testEmptyErrorsAndFilteredResults(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
        $site = $this->server(['FILEMAGICIAN_SQLITE'=>'1']);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=server&view=errors');
            $page->waitForSelector('#activityResults .activityEmpty p:has-text("No errors recorded")');
            self::assertSame('none', $page->locator('.activityEmpty')->evaluate('node => getComputedStyle(node).borderStyle'));
            self::assertTrue($page->locator('#activityDates input[name=from]')->isVisible());
            self::assertTrue($page->locator('#activityDates input[name=until]')->isVisible());
            self::assertTrue($page->evaluate('Math.abs(document.querySelector("#activityDates").getBoundingClientRect().top - document.querySelector(".activityField").getBoundingClientRect().top) < 2'));
            $page->locator('#activityDates input[name=from]')->fill('2099-01-01');
            $page->click('#activityFilters button[aria-label="Search records"]');
            $page->waitForSelector('#activityResults .activityEmpty p:has-text("No matching records")');
            $page->click('#activityFilters button[aria-label="Reset filters"]');
            $page->waitForSelector('#activityResults .activityEmpty p:has-text("No errors recorded")');
            self::assertSame('', $page->locator('#activityDates input[name=from]')->inputValue());
            $page->setViewportSize(390, 844);
            self::assertTrue($page->evaluate('document.querySelector("#activity").scrollWidth <= 390'));
            $page->locator('#activityFilters input[name=q]')->fill('missing');
            $page->click('#activityFilters button[aria-label="Search records"]');
            $page->waitForSelector('#activityResults .activityEmpty p:has-text("No matching records")');
            self::assertStringContainsString('clear the filters', $page->locator('.activityEmpty')->textContent());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public static function modes(): iterable
    {
        yield 'file-only' => [false];
        yield 'indexed' => [true];
    }

    #[DataProvider('modes')]
    public function testActivityPanel(bool $indexed): void
    {
        if ($indexed && !extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
        $this->unpack();
        $site = $this->server(['FILEMAGICIAN_SQLITE'=>$indexed ? '1' : '0']);
        $site->login($this->password);
        $id = 'scratch/story.txt';
        $site->files('save_content', ['newfile'=>1,'content'=>base64_encode('Old text'),'id'=>$id]);
        $file = $site->files('get_content', ['id'=>$id]);
        $site->files('save_content', ['revision'=>$file['info']['revision'],'content'=>base64_encode('Current text'),'id'=>$id]);
        if ($indexed) {
            for ($i = 0; $i < 31; ++$i) $site->files('get_content', ['id'=>$id]);
        }
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#sidebarExplorer[aria-selected="true"]');
            $page->click('#profileButton');
            $page->waitForSelector('#profileMenu #modeSwitch');
            self::assertSame(0, $page->locator('#profileMenu #configureTools, #hosting')->count());
            $page->waitForSelector('#profileMenu #logoutForm');
            self::assertSame(0, $page->locator('#activity, [data-profile-view], #infoHandler, #profileMenu a[href*="server"]')->count());
            $page->keyboard()->press('Escape');
            $width = $page->evaluate('document.querySelector("#explorer").getBoundingClientRect().width');
            $page->locator('#sidebarResize')->press('ArrowRight');
            self::assertGreaterThan($width, $page->evaluate('document.querySelector("#explorer").getBoundingClientRect().width'));
            $page->click('#sidebarSource');
            $page->waitForSelector('#sourcePanel:visible');
            self::assertTrue($page->evaluate('document.querySelector("#explorer").contains(document.querySelector("#sourcePanel"))'));
            $page->click('#sidebarExplorer');
            $page->waitForSelector('#fileTree:visible');
            if (!$indexed) {
                $page->click('[data-path="scratch"]')->click('[data-path="scratch/story.txt"]');
                $page->waitForSelector('.tab.active .open[title="scratch/story.txt"]');
            }
            $page->goto($site->url . '?route=server');
            $page->click('.systemNav [data-system-view=history]');
            self::assertSame(0, $page->locator('#activity.drawer, #activity [data-close], .activityFullPage')->count());
            $page->waitForSelector('#activityResults .activityRecord');
            $typeGrip = $page->locator('[aria-label="Resize Type column"]');
            $typeWidth = $typeGrip->evaluate('grip => grip.parentElement.getBoundingClientRect().width');
            $typeGrip->press('ArrowRight');
            self::assertGreaterThan($typeWidth, $typeGrip->evaluate('grip => grip.parentElement.getBoundingClientRect().width'));
            $page->click('#activityResults th button:text-is("Path")');
            $page->waitForSelector('#activityResults th[aria-sort=ascending]:has-text("Path")');
            self::assertGreaterThan($typeWidth, $typeGrip->evaluate('grip => grip.parentElement.getBoundingClientRect().width'));
            self::assertSame('nowrap', $page->evaluate('getComputedStyle(document.querySelector(".activityBadge")).whiteSpace'));
            for ($i = 0; $i < 6; $i++) $typeGrip->press('ArrowRight');
            $expandedWidth = $typeGrip->evaluate('grip => grip.parentElement.getBoundingClientRect().width');
            $typeGrip->dblclick();
            self::assertLessThan($expandedWidth, $typeGrip->evaluate('grip => grip.parentElement.getBoundingClientRect().width'));
            $page->click('#activityFilters button[aria-label="Reset column widths"]');
            self::assertSame($typeWidth, $typeGrip->evaluate('grip => grip.parentElement.getBoundingClientRect().width'));
            self::assertNull($page->evaluate('localStorage.getItem("fileMagician.activityWidths.history")'));
            $page->locator('#activityFilters input[name=q]')->fill('story');
            $page->waitForSelector('#activityDates:visible');
            $page->click('#activityFilters button[aria-label="Search records"]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $page->click('.systemNav [data-system-view=versions]');
            $page->waitForSelector('#activity[data-activity-view=versions] #activityResults .activityRecord');
            $page->click('#activityResults button[aria-label="Compare"]');
            $page->waitForSelector('#activityResults pre:has-text("Old text")');
            $page->waitForSelector('#activityResults pre:has-text("Current text")');
            $page->click('#activityResults button[aria-label="Restore"]');
            $page->locator('input[aria-label="Restore as"]')->fill('copy.txt');
            $page->click('#activityResults button[aria-label="Restore as"]');
            $page->waitForSelector('#activityResults p:has-text("No saved versions")');
            self::assertSame('Old text',file_get_contents($this->workspace . '/scratch/copy.txt'));
            $site->files('delete_node', ['id'=>'scratch/copy.txt']);
            $page->click('.systemNav [data-system-view=history]');
            $page->waitForSelector('#activityResults .activityRecord span:text-is("Deleted")');
            $page->setViewportSize(390,844);
            $page->click('.systemNav [data-system-view=trash]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("copy.txt")');
            self::assertTrue($page->evaluate('document.querySelector("#activity").scrollWidth <= 390'));
            $page->click('#activityResults button[aria-label="Restore"]');
            $page->click('#activityResults button[aria-label="Restore as"]');
            $page->waitForSelector('#activityResults p:has-text("Trash is empty")');
            self::assertSame('Old text',file_get_contents($this->workspace . '/scratch/copy.txt'));
            if ($indexed) {
                $page->click('.systemNav [data-system-view=activity]');
                $page->waitForSelector('#activityResults table tbody .activityRecord');
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const main = document.querySelector('.systemLayout > main');
                        const footer = document.querySelector('#metadata');
                        const pinned = () => Math.abs(footer.getBoundingClientRect().bottom - innerHeight) < 1;
                        if (!pinned()) return false;
                        main.scrollTop = main.scrollHeight;
                        return main.scrollTop > 0 && pinned() && window.scrollY === 0;
                    }
                    JS));
                $page->waitForSelector('#activityPager button[aria-label="Next page"] svg');
                $page->click('#activityPager button[aria-label="Next page"]');
                $page->waitForSelector('#activityPager span:text-is("Page 2")');
                $page->click('#activityPager button[aria-label="Previous page"]');
                $page->waitForSelector('#activityPager span:text-is("Page 1")');
                self::assertSame(['Path', 'Action', 'Status', 'Date & time', 'IP address'],
                    $page->evaluate('Array.from(document.querySelectorAll("#activityResults table th"), th => th.textContent)'));
                $page->click('.systemNav [data-system-view=recent]')->click('#activityResults button[aria-label="Bookmark"]');
                $page->waitForSelector('#activityResults button[aria-label="Unbookmark"]');
                $page->click('.systemNav [data-system-view=bookmarks]');
                $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
                $page->click('.systemNav [data-system-view=sessions]');
                $page->waitForSelector('#activityResults span:has-text("This session")');
                self::assertTrue($page->evaluate('document.querySelector("#activity").scrollWidth <= 390'));
                $page->click('.systemNav [data-system-view=storage]');
                $page->waitForSelector('#activityResults progress');
                self::assertTrue($page->evaluate('document.querySelector("#activity").scrollWidth <= 390'));
            } else {
                self::assertSame(['history', 'versions', 'trash', 'changes', 'recent', 'bookmarks'],
                    $page->evaluate('Array.from(document.querySelectorAll(".systemNav [data-system-view]:not([data-system-view=server])"), link => link.dataset.systemView)'));
                $page->click('.systemNav [data-system-view=recent]');
                $page->waitForSelector('#shortcutNotice:has-text("Clearing site data")');
                $page->click('#activityResults button[aria-label="Bookmark"]');
                $page->click('.systemNav [data-system-view=bookmarks]');
                $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
                $page->reload();
                $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
                self::assertFileDoesNotExist($this->home . '/state/database.sqlite');
            }
            $page->click('#sidebarExplorer');
            $page->waitForSelector('#toggleExplorer');
            self::assertTrue($page->evaluate('document.querySelector(".topbar").scrollWidth <= innerWidth'));
            $page->setViewportSize(1280, 800);
            $page->evaluate('() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
            if ($page->locator('#toggleExplorer')->getAttribute('aria-expanded') === 'false') $page->click('#toggleExplorer');
            $page->click('#sidebarBookmarks');
            $page->waitForSelector('#bookmarkPanel .bookmarkPath:has-text("story.txt")');
            self::assertSame(0, $page->locator('#activity')->count());
            $page->click('#bookmarkPanel .bookmarkPath');
            $page->waitForSelector('#filesTab button:has-text("story.txt")');
            $page->click('#bookmarkPanel [aria-label="Remove bookmark for scratch/story.txt"]');
            $page->waitForSelector('#bookmarkPanel p:has-text("No bookmarks yet")');
            self::assertFileExists($this->workspace . '/scratch/story.txt');
            $page->reload();
            $page->click('#sidebarBookmarks');
            $page->waitForSelector('#bookmarkPanel p:has-text("No bookmarks yet")');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
