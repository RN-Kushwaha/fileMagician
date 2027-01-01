<?php
declare(strict_types=1);

use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

require_once __DIR__ . '/../Support/SignedUpdate.php';

final class SignedUpdateBrowserTest extends SiteTest
{
    use Tests\SignedUpdate;

    public function testExplicitInstallWithReloadAfterSavingWork(): void
    {
        $site = $this->signedSite();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->emulateMedia(['reducedMotion'=>'reduce']);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#updateButton');
            $page->waitForSelector('#installUpdate:visible');
            self::assertFalse($page->locator('#updateDownload')->isVisible());
            Expect::locator($page->locator('#updateNotice'))->toContainText('server');
            foreach ([1280,768,320] as $width) {
                $page->setViewportSize($width, 760);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const panel = document.getElementById('updatePanel');
                        return panel.scrollWidth <= panel.clientWidth && panel.getBoundingClientRect().right <= innerWidth &&
                            panel.getBoundingClientRect().left >= 0 && panel.offsetHeight <= 175;
                    }
                    JS), "Signed update panel fits at $width px");
            }
            self::assertFileDoesNotExist($this->home.'/requests');
            $page->click('#installUpdate');
            Expect::locator($page->locator('#updateResult'))->toContainText('Installed v0.2.0');
            Expect::locator($page->locator('#updateNotice'))->toContainText('Backup saved');
            $asset = 'https://github.com/RN-Kushwaha/fileMagician/releases/download/v0.2.0/fileMagician.zip';
            $requests = file($this->home.'/requests', FILE_IGNORE_NEW_LINES);
            self::assertContains($asset . '.sig', $requests);
            self::assertContains($asset, $requests);
            self::assertCount(1, glob($this->env['FM_STATE'].'/app-backup-*.bak'));
            self::assertSame($this->candidate, file_get_contents($this->root.'/index.php'));
            self::assertSame('new script', file_get_contents($this->root.'/'.self::EXTRA));
            self::assertSame('v0.1.9',$page->locator('.appVersion')->textContent());
            $page->click('#updatePanel button:text-is("Reload")');
            Expect::locator($page->locator('.appVersion'))->toContainText('v0.2.0');
            $page->click('#updateButton');
            self::assertFalse($page->locator('#installUpdate')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
