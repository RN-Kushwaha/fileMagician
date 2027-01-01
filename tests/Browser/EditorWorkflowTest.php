<?php
declare(strict_types=1);

use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class EditorWorkflowTest extends SiteTest
{
    public function testLimitedSearchAndPreviewKeepTheirWarningsWhenEmpty(): void
    {
        $this->unpack();
        $content = str_repeat('x', 260000);
        for ($i = 0; $i < 65; ++$i) file_put_contents($this->workspace . "/scratch/$i.txt", $content);
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $page = $driver->chromium()->launch()->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#workspaceSearch');
            $page->locator('#editorWorkflowBody input[type=search]')->fill('missing');
            $page->getByLabel('Search in')->selectOption('text');
            $results = $page->locator('.workspaceSearchResults');
            $page->getByRole('button',['name'=>'Search','exact'=>true])->click();
            Expect::locator($results)->toHaveText('Search limits reached. Some files or matches may be missing.');
            $page->getByRole('button',['name'=>'Preview replacements'])->click();
            Expect::locator($results)->toHaveText('Preview limits reached. Some changes may be missing.');
        } finally {
            $driver->close();
        }
    }

    public function testRecoverMergeAndReviewLiveFile(): void
    {
        $this->unpack();
        $path = $this->workspace . '/example.txt';
        $original = "one\ntwo\nthree\n";
        $draft = "ONE\ntwo\nthree\n";
        $disk = "one\ntwo\nTHREE\n";
        $merged = "ONE\ntwo\nTHREE\n";
        file_put_contents($path, $original);
        $site = $this->server(['FM_SAVE_MODE'=>'review','FM_SQLITE'=>'0','PATH'=>$this->home]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#explorerMore')->click('#workspaceBackup');
            $page->waitForSelector('#editorWorkflowBody button:has-text("Download workspace backup")');
            $page->click('#editorWorkflow [data-close]');
            $page->click('#workspaceSearch');
            $page->locator('#editorWorkflowBody input[type=search]')->fill('two');
            $page->getByLabel('Search in')->selectOption('text');
            $page->getByRole('button',['name'=>'Search','exact'=>true])->click();
            $page->getByRole('button',['name'=>'example.txt · line 2 · 1 matches'])->click();
            Expect::locator($page->locator('#line .status-position'))->toHaveText('Ln 2, Col 1');
            $page->click('#explorerMore');
            $page->click('#recoverDrafts');
            $page->locator('#editorWorkflowBody input[type=checkbox]')->check();
            $page->click('#editorWorkflow [data-close]');
            $page->click('#fileTree .entry-name[aria-label="example.txt"]');
            $page->waitForSelector('.editor.ace_editor:visible');
            $page->evaluate('(text) => ace.edit(document.querySelector(".editor:not([hidden])")).setValue(text)', $draft);
            Expect::locator($page->locator('#editorSaveStatus'))->toHaveText('Draft saved in browser');
            $location = $page->url();
            $context = $page->context();
            $page->close();
            $page = $context->newPage();
            $page->goto($location, ['waitUntil'=>'domcontentloaded']);
            $page->click('#explorerMore');
            $page->click('#recoverDrafts');
            $page->getByRole('button', ['name'=>'Recover','exact'=>true])->click();
            $page->waitForSelector('.tab.active.unsaved');
            $page->click('#saveTab');
            Expect::locator($page->locator('#editorWorkflowTitle'))->toHaveText('Review & Publish');
            self::assertSame($original, file_get_contents($path));
            // Change the file after the review opened. The server must reject that reviewed revision.
            file_put_contents($path, $disk);
            $page->getByRole('button', ['name'=>'Publish to live site'])->click();
            Expect::locator($page->locator('#editorWorkflowTitle'))->toHaveText('Compare & Merge');
            Expect::locator($page->locator('#editorWorkflowBody textarea'))->toHaveValue($merged);
            $page->getByRole('button', ['name'=>'Apply merge to editor'])->click();
            self::assertSame($disk, file_get_contents($path));
            $page->click('#saveTab');
            $page->getByRole('heading', ['name'=>'Staged changes (1)'])->waitFor();
            $page->click('#editorWorkflow [data-close]');
            $upload = $this->home . '/extra.txt';
            file_put_contents($upload, 'staged upload');
            $page->locator('#upload')->setInputFiles([$upload]);
            $page->getByRole('heading', ['name'=>'Staged changes (2)'])->waitFor();
            self::assertFileDoesNotExist($this->workspace . '/extra.txt');
            $page->getByRole('button', ['name'=>'Review diff'])->click();
            Expect::locator($page->locator('.editorReviewDiff'))->toContainText('ONE');
            $page->getByRole('button', ['name'=>'Publish to live site'])->click();
            Expect::locator($page->locator('#editorSaveStatus'))->toHaveText('Published to live site');
            self::assertSame($merged, file_get_contents($path));
            self::assertSame('staged upload', file_get_contents($this->workspace . '/extra.txt'));
            file_put_contents($path, 'external edit');
            $page->getByRole('button', ['name'=>'Roll back batch'])->click();
            $page->getByRole('button', ['name'=>'Confirm rollback'])->click();
            Expect::locator($page->locator('#msg'))->toContainText('Rollback blocked');
            self::assertSame('external edit', file_get_contents($path));
            self::assertFileExists($this->workspace . '/extra.txt');
            file_put_contents($path, $merged);
            $page->getByRole('button', ['name'=>'Confirm rollback'])->click();
            Expect::locator($page->locator('#editorWorkflowBody'))->toContainText('Rolled back');
            self::assertSame($disk, file_get_contents($path));
            self::assertFileDoesNotExist($this->workspace . '/extra.txt');
            $page->click('#explorerMore');
            $page->click('#recoverDrafts');
            Expect::locator($page->locator('#editorWorkflowBody'))->toContainText('No recoverable drafts.');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
