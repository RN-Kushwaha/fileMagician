<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class SourceControlPanelTest extends SiteTest
{
    public function testRowActionsAndDoubleClick(): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/scratch/notes.txt', "baseline\n");
        $site = $this->server(['PATH'=>'/nonexistent']);
        $site->login($this->password);
        $status = json_decode($site->request('?route=source'), true);
        $site->request('?route=source', ['head'=>$status['head'], 'message'=>'Baseline', 'files'=>json_encode($status['changes'])]);
        file_put_contents($this->workspace . '/scratch/notes.txt', "changed\n");
        file_put_contents($this->workspace . '/scratch/new.txt', "new\n");
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]')->click('#sidebarSource');
            $row = $page->locator('#sourceChanges > div:has(button[title="scratch/notes.txt"])');
            self::assertFalse($row->locator('[aria-label="Revert scratch/notes.txt"]')->isVisible());
            $width = $row->locator('.sourceFile')->boundingBox()['width'];
            $row->hover();
            self::assertTrue($row->locator('[aria-label="Revert scratch/notes.txt"]')->isVisible());
            self::assertSame($width, $row->locator('.sourceFile')->boundingBox()['width']);
            $row->locator('button[title="scratch/notes.txt"]')->dblclick();
            $page->waitForSelector('.ace_line:has-text("changed")');
            $row->hover();
            $row->locator('[aria-label="Revert scratch/notes.txt"]')->click();
            $page->click('.decision button[aria-label="Revert"]');
            $page->waitForSelector('.ace_line:has-text("baseline")');
            self::assertSame("baseline\n", file_get_contents($this->workspace . '/scratch/notes.txt'));
            $added = $page->locator('#sourceChanges > div:has(button[title="scratch/new.txt"])');
            $added->hover();
            $added->locator('[aria-label="Delete scratch/new.txt"]')->click();
            $page->click('.decision button[aria-label="Move to trash"]');
            $page->waitForSelector('#sourceStatus:has-text("No changes")');
            self::assertFileDoesNotExist($this->workspace . '/scratch/new.txt');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testCompareAcrossHistoryPages(): void
    {
        $this->unpack();
        $site = $this->server(['PATH'=>'/nonexistent', 'FM_SQLITE'=>'0']);
        $site->login($this->password);
        $ids = [];
        $context = str_repeat(str_repeat('c',63) . "\n",12000);
        for ($index = 0; $index <= 20; $index++) {
            file_put_contents($this->workspace . '/notes.txt', $context . "version $index\n");
            $status = json_decode($site->request('?route=source'),true);
            $saved = $site->request('?route=source', ['head'=>$status['head'], 'message'=>"Version $index",
                'files'=>json_encode($status['changes'])]);
            $ids[] = json_decode($saved,true)['id'];
        }
        file_put_contents($this->workspace . '/notes.txt', 'live workspace');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(390,844);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]')->click('#toggleExplorer')->click('#sidebarSource')->click('#sourceHistory');
            $page->click('#sourceRecords button:text-is("Compare checkpoints")')->click('#compareOlder');
            self::assertSame(1, $page->evaluate(<<<'JS'
                () => performance.getEntriesByType('resource').filter(({name}) => {
                    const params = new URL(name).searchParams;
                    return params.get('history') === '1' && !params.get('cursor');
                }).length
                JS));
            $page->locator('#compareFrom')->selectOption($ids[0]);
            $page->locator('#compareTo')->selectOption($ids[15]);
            $page->setViewportSize(1200, 844);
            $page->click('#sourceRecords button:text-is("notes.txt")');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .removed:has-text("version 0")');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("version 15")');
            self::assertStringContainsString('from=' . $ids[0], $page->evaluate('location.href'));
            $page->reload();
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("version 15")');
            self::assertSame(1, $page->evaluate(<<<'JS'
                () => performance.getEntriesByType('resource').filter(({name}) => {
                    const params = new URL(name).searchParams;
                    return params.has('from') && params.has('to') && !params.has('path');
                }).length
                JS));
            self::assertSame($ids[0], $page->locator('#compareFrom')->inputValue());
            self::assertSame($ids[15], $page->locator('#compareTo')->inputValue());
            $page->click('[aria-label="Stack comparison vertically"]');
            self::assertSame(1, $page->locator('.sourceDiffView:not([hidden]) .comparisonPanes.stacked')->count());
            $page->click('[aria-label="Show side by side"]');
            self::assertSame(0, $page->locator('[aria-label="Previous diff page"]')->count());
            $lines = $page->locator('.sourceDiffView:not([hidden]) .comparisonLines')->first();
            self::assertLessThan(1300, $lines->locator(':scope > div')->count());
            $lines->evaluate('node => { node.scrollTop = 0; }');
            $page->waitForFunction('() => !document.querySelector(".sourceDiffView:not([hidden]) .comparisonLines")?.firstElementChild?.classList.contains("diffSpacer")');
            $lines->evaluate('node => { node.scrollTop = node.scrollHeight; }');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("version 15")');
            self::assertLessThan(1300, $lines->locator(':scope > div')->count());
            $page->click('#refreshHandler')->click('#sourceRecords button:text-is("notes.txt")');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .removed:has-text("version 0")');
            $page->locator('#compareTo')->selectOption($ids[0]);
            $page->waitForSelector('#sourceStatus:has-text("No file differences")');
            self::assertSame(1,$page->locator('.sourceDiffView:not([hidden]) .comparisonPanes')->count());
            self::assertTrue($page->evaluate('document.querySelector("#sourcePanel").scrollWidth <= 390'));
            $page->click('#compareBack');
            $page->waitForSelector('#sourceRecords button:text-is("Version 20")');
            self::assertSame('live workspace', file_get_contents($this->workspace . '/notes.txt'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    public function testReviewExternalEditsInPackagedPanel(): void
    {
        $this->unpack();
        $site = $this->server(['PATH'=>'/nonexistent', 'FM_SQLITE'=>'0']);
        $file = $this->workspace . '/scratch/notes.txt';
        file_put_contents($file, "first\nshared\nold\n");
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]')->click('#sidebarSource');
            $page->click('#sourceAll');
            $page->locator('#checkpointMessage')->fill('Initial notes');
            $page->click('#checkpointSave');
            $page->waitForSelector('#sourceStatus:has-text("No changes")');
            file_put_contents($file, "last\nshared\nnew\n");
            file_put_contents($this->workspace . '/scratch/second.txt', "second file\n");
            file_put_contents($this->workspace . '/scratch/third.txt', "third file\n");
            $page->click('#refreshHandler')->click('#sourceChanges button[title="scratch/notes.txt"]');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .removed:has-text("first")');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("new")');
            $page->click('#sourceChanges button[title="scratch/second.txt"]');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("second file")');
            $page->click('#sourceChanges button[title="scratch/third.txt"]');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("third file")');
            self::assertSame(3, $page->locator('#filesTab .diffTab')->count());
            $page->click('[aria-label="Close comparison scratch/third.txt"]');
            self::assertSame(2, $page->locator('#filesTab .diffTab')->count());
            $page->click('#sourceChanges button[title="scratch/third.txt"]');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("third file")');
            self::assertSame(3, $page->locator('#filesTab .diffTab')->count());
            self::assertSame(0, $page->locator('#sourceDiff pre')->count());
            $page->click('#filesTab .diffTab .open[title="scratch/notes.txt"]');
            self::assertSame('true', $page->locator('#sourceChanges button[title="scratch/notes.txt"]')->getAttribute('aria-current'));
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const file = document.querySelector('#sourceChanges .sourceFile[aria-current]');
                    const row = file.parentElement;
                    const style = getComputedStyle(row);
                    return style.borderLeftWidth === '2px' && style.borderLeftColor !== 'rgba(0, 0, 0, 0)' &&
                        style.backgroundColor !== 'rgba(0, 0, 0, 0)' && style.borderTopLeftRadius === '0px' &&
                        row.querySelector('input').getBoundingClientRect().left > row.getBoundingClientRect().left + 2;
                }
                JS));
            $page->locator('.sourceDiffView:not([hidden]) [aria-label="Copy change left to right"]')->first()->click();
            $page->locator('.sourceDiffView:not([hidden]) [aria-label="Copy change right to left"]')->last()->click();
            $page->click('.sourceDiffView:not([hidden]) [aria-label="Edit comparison drafts"]');
            self::assertSame("first\nshared\nnew\n", $page->locator('.sourceDiffView:not([hidden]) [aria-label="Edit right comparison draft"]')->inputValue());
            self::assertSame("first\nshared\nnew\n", $page->locator('.sourceDiffView:not([hidden]) [aria-label="Edit left comparison draft"]')->inputValue());
            $page->locator('.sourceDiffView:not([hidden]) [aria-label="Edit right comparison draft"]')->fill("edited workspace\n");
            $page->click('.sourceDiffView:not([hidden]) [aria-label="Copy entire right draft to left"]');
            self::assertSame("edited workspace\n", $page->locator('.sourceDiffView:not([hidden]) [aria-label="Edit left comparison draft"]')->inputValue());
            $page->click('.sourceDiffView:not([hidden]) [aria-label="Copy entire left draft to right"]');
            $page->click('.sourceDiffView:not([hidden]) [aria-label="Apply right draft to editor"]');
            $page->waitForSelector('.ace_line:has-text("edited workspace")');
            self::assertSame("last\nshared\nnew\n", file_get_contents($file));
            $page->click('#filesTab .tab:not(.diffTab) .close-tab');
            $page->click('.decision button[aria-label="Discard"]');
            $page->click('#filesTab .diffTab .open[title="scratch/notes.txt"]');
            $page->locator('.sourceDiffView:not([hidden]) [aria-label="Edit left comparison draft"]')->fill("first\nshared\nold\n");
            $page->locator('.sourceDiffView:not([hidden]) [aria-label="Edit right comparison draft"]')->fill("last\nshared\nnew\n");
            $page->click('.sourceDiffView:not([hidden]) [aria-label="Edit comparison drafts"]');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("new")');
            self::assertStringContainsString('shared', $page->locator('.sourceDiffView:not([hidden]) .comparisonLines')->first()->textContent());
            $page->click('#sourceAll');
            $page->locator('#checkpointMessage')->fill('Revised notes');
            $page->click('#checkpointSave');
            $page->waitForSelector('#sourceStatus:has-text("No changes")');
            $page->click('[aria-label="Close source control"]');
            $page->click('[data-path="scratch"]')->click('[data-path="scratch/notes.txt"]');
            $page->waitForSelector('.ace_line:has-text("last")');
            $page->click('#sidebarSource');
            $page->click('#sourceHistory')->click('#sourceRecords button:text-is("Initial notes")');
            $page->click('#sourceRecords button:text-is("scratch/notes.txt")');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .added:has-text("first")');
            $page->click('.sourceDiffView:not([hidden]) button:text-is("Restore this file")');
            $page->click('.decision button[aria-label="Restore file"]');
            $page->waitForSelector('.sourceDiffView:not([hidden]):has-text("Workspace already contains this version")');
            self::assertSame("first\nshared\nold\n",file_get_contents($file));
            $page->locator('#filesTab .tab:not(.diffTab) .open[title="scratch/notes.txt"]')->click();
            $page->waitForSelector('.ace_line:has-text("first")');
            self::assertSame(0,$page->locator('.tab.unsaved')->count());
            $page->click('#sourceWorking');
            $page->waitForSelector('#sourceChanges [aria-label="Modified"]');
            $page->setViewportSize(390,844);
            $page->click('#toggleExplorer');
            $page->click('#sidebarSource');
            $page->click('#sourceChanges button[title="scratch/notes.txt"]');
            self::assertTrue($page->locator('#explorer')->isHidden());
            $page->waitForSelector('.sourceDiffView:not([hidden]) .comparisonPanes');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
