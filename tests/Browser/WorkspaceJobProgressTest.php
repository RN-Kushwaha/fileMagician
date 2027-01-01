<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class WorkspaceJobProgressTest extends SiteTest
{
    public function testBusyProgressRemainsReachableAcrossViewportsAndReload(): void
    {
        $this->unpack();
        $site = $this->server(['FM_PROJECTS'=>json_encode(['Example'=>$this->workspace])]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('.projectLaunch a[aria-label^="Staging"]');
            $page->waitForSelector('#startStage:enabled');
            $page->waitForSelector('#stageWorkspace:not([aria-busy])',['state'=>'attached']);
            $lock = fopen($this->env['FM_STATE'].'/workspace.lock','c+b');
            try {
                self::assertTrue(flock($lock,LOCK_EX));
                $page->click('#startStage');
                $page->waitForSelector('.workspaceJob output:has-text("Waiting for workspace")');
                foreach ([[1440,900],[820,1024],[390,844]] as [$w,$h]) {
                    $page->setViewportSize($w,$h);
                    self::assertTrue($page->evaluate(<<<'JS'
                        () => {
                            const box = document.querySelector('.workspaceJob').getBoundingClientRect();
                            const control = document.querySelector('.workspaceJob button');
                            const r = control.getBoundingClientRect();
                            return box.left >= 0 && box.right <= innerWidth && box.bottom <= innerHeight &&
                                r.height >= 40 && document.elementFromPoint(r.x+r.width/2,r.y+r.height/2) === control;
                        }
                        JS));
                }
                $page->locator('.workspaceJob button')->press('Enter');
                $page->waitForSelector('.workspaceJob output:has-text("Cancelling")');
            } finally { fclose($lock); }
            $page->waitForSelector('#releaseStatus:has-text("cancelled")');
            $page->waitForSelector('.workspaceJob',['state'=>'detached']);
            // Hold the release-specific lock while the page reloads. Listing still works.
            $copy = glob($this->env['FM_STATE'].'/releases-*',GLOB_ONLYDIR)[0];
            $lock = fopen($copy.'.lock','c+b');
            try {
                self::assertTrue(flock($lock,LOCK_EX));
                $page->setViewportSize(1280,800);
                $page->click('#startStage');
                $page->waitForSelector('.workspaceJob output:has-text("Waiting for workspace")');
                $page->reload();
                $page->waitForSelector('.workspaceJob output:has-text("Waiting for workspace")');
            } finally { fclose($lock); }
            $page->waitForSelector('#stagePlan:visible');
            self::assertSame(0,$page->locator('.workspaceJob')->count());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
