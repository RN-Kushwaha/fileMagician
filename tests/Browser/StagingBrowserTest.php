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
        $settings = ['FM_PROJECTS'=>json_encode(['Example'=>$this->workspace], JSON_THROW_ON_ERROR)];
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
            $page->click('.projectLaunch a[aria-label^="Staging"]');
            $page->waitForSelector('#sidebarProjects[aria-current=page]');
            $page->waitForSelector('#systemSidebar a[aria-current=page]:has-text("Staging")');
            $page->waitForSelector('h2#projectContextGroup:has-text("Example")');
            self::assertTrue($page->locator('#projectStagesGroup')->isHidden());
            $releasePath = $clean ? '/editor/projects/releases/example' : '/?route=releases&project=example';
            self::assertSame($releasePath, $page->locator('#systemSidebar [aria-current=page]')->getAttribute('href'));
            self::assertStringContainsString($clean ? '/project/example' : 'project=example', $page->locator('.topbar #sidebarExplorer')->getAttribute('href'));
            self::assertSame(0, $page->locator('[data-create-project]')->count());
            $page->click('#toggleExplorer');
            self::assertFalse($page->locator('#systemSidebar')->isVisible());
            $page->click('#toggleExplorer');
            $page->click('#startStage');
            $page->waitForSelector('#stagePlan:visible');
            self::assertTrue($page->locator('#stageStart')->isHidden());
            $page->click('#cancelStage');
            self::assertTrue($page->locator('#stageStart')->isVisible());
            $page->click('#planStage');
            $page->locator('#createStage input')->fill('Review');
            $page->click('#stagePlan summary');
            self::assertSame(50,$page->locator('#planSkips li')->count());
            $page->click('#planSkips button:has-text("Next page")');
            self::assertSame(5,$page->locator('#planSkips li')->count());
            $page->click('#createStage .primary');
            $page->waitForSelector('#stageWorkspace h2:has-text("Review")');
            $stageLink = $page->locator('#systemSidebar #stageList a[aria-current=location]');
            self::assertStringContainsString('Review', $stageLink->textContent());
            self::assertTrue($page->locator('h2#projectStagesGroup:text-is("Staging workspaces")')->isVisible());
            self::assertSame(0, $page->locator('.projectNav :is(button,[aria-expanded])')->count());
            self::assertTrue($stageLink->isVisible());
            $stageUrl = $stageLink->getAttribute('href');
            self::assertSame($stageUrl, $page->locator('#refreshHandler')->getAttribute('href'));
            $workspaceKey = $clean ? '/workspace/' : 'workspace=';
            self::assertStringContainsString($workspaceKey, $stageUrl);
            $page->click('#systemSidebar a:has-text("Approved projects")');
            $page->waitForSelector('.projectsCatalog');
            $page->click('#systemSidebar a:has-text("Staging")');
            $page->waitForSelector('#stageWorkspace h2:has-text("Review")');
            foreach ([320,768,1280] as $width) {
                $page->setViewportSize($width,800);
                self::assertTrue($page->evaluate('document.querySelector(".projectNav").scrollWidth <= document.querySelector(".projectNav").clientWidth'));
                self::assertTrue($page->evaluate('document.querySelector("main").scrollWidth <= document.querySelector("main").clientWidth'));
                self::assertTrue($page->evaluate('() => document.querySelector(".releaseShell").scrollWidth <= innerWidth && document.body.scrollWidth <= innerWidth'));
            }
            $page->goto(preg_replace('~' . $workspaceKey . '[a-f0-9]{32}~', $workspaceKey . str_repeat('0', 32), $page->url()));
            $page->waitForSelector('#stageWorkspace h2:has-text("unavailable")');
            self::assertSame(0, $page->locator('#stageWorkspace button')->count());
            $page->click('#stageList a:has-text("Review")');
            $page->waitForSelector('#stageWorkspace h2:has-text("Review")');
            $editor = $page->waitForPopup(fn() => $page->click('#stageWorkspace a:has-text("Open editor")'));
            $editor->waitForSelector('.stageBanner');
            self::assertSame($stageUrl, $editor->locator('.stageBanner a:has-text("Compare")')->getAttribute('href'));
            $editor->locator('#fileLists .itemName[title="page.txt"]')->dblclick();
            $editor->waitForSelector('.editor:visible');
            $editor->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("Second")');
            $editor->click('#saveTab');
            $editor->waitForSelector('.tab.active:not(.unsaved)');
            self::assertStringContainsString($clean ? '/project/example/stage/' : 'stage=', $editor->url());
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
