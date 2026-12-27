<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

final class StagingBrowserTest extends SiteTest
{
    public static function modes(): iterable { yield 'clean subfolder'=>[true]; yield 'root query routes'=>[false]; }

    #[DataProvider('modes')]
    public function testPackagedReleaseWorkflow(bool $clean): void
    {
        $prefix = $clean ? 'editor/' : '';
        $app = $this->unpack($prefix);
        $settings = ['FILEMAGICIAN_PROJECTS'=>json_encode(['Example'=>$this->workspace], JSON_THROW_ON_ERROR)];
        if ($clean) $settings += ['FM_TEST_ROOT'=>$app,'FM_TEST_PREFIX'=>'/editor'];
        $site = $this->server($settings, prefix:$prefix, router:$clean ? realpath(self::PROJECT . '/tests/Support/rewrite-router.php') : null);
        $live = $this->workspace . '/page.txt';
        file_put_contents($live,'First');
        for ($i=0; $i<55; ++$i) file_put_contents($this->workspace . '/.excluded-' . $i, 'private');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('.projectLaunch a:has-text("Staging")');
            $page->click('#planStage');
            $page->locator('#createStage input')->fill('Review');
            $page->click('#stagePlan summary');
            self::assertSame(50,$page->locator('#planSkips li')->count());
            $page->click('#planSkips button:has-text("Next page")');
            self::assertSame(5,$page->locator('#planSkips li')->count());
            $page->click('#createStage .primary');
            $page->waitForSelector('#stageWorkspace h2:has-text("Review")');
            foreach ([320,768,1280] as $width) {
                $page->setViewportSize($width,800);
                self::assertTrue($page->evaluate('() => document.querySelector(".releaseShell").scrollWidth <= innerWidth && document.body.scrollWidth <= innerWidth'));
            }
            $editor = $page->waitForPopup(fn() => $page->click('#stageWorkspace a:has-text("Open editor")'));
            $editor->waitForSelector('.stageBanner');
            $editor->locator('#fileLists .itemName[title="page.txt"]')->dblclick();
            $editor->waitForSelector('.editor:visible');
            $editor->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("Second")');
            $editor->click('#saveTab');
            $editor->waitForSelector('.tab.active:not(.unsaved)');
            self::assertStringContainsString('stage=', $editor->url());
            self::assertSame('First',file_get_contents($live));
            $page->click('button:has-text("Compare changes")');
            $page->click('button:has-text("Compare with live")');
            $page->waitForSelector('.releaseDiff .added:has-text("Second")');
            $page->events()->onDialog(static function ($dialog) {
                self::assertSame('confirm',$dialog->type());
                $dialog->accept();
            });
            $page->click('button:has-text("Publish changed files")');
            $page->waitForSelector('#releaseList strong:has-text("published")');
            self::assertSame('Second',file_get_contents($live));
            $page->click('button:has-text("Roll back")');
            $page->waitForSelector('#releaseList strong:has-text("rolled back")');
            self::assertSame('First',file_get_contents($live));
            self::assertSame([], $page->pageErrors());
            self::assertSame([], $editor->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
