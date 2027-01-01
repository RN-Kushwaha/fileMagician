<?php
declare(strict_types=1);

use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;

final class UpdateNotificationTest extends SiteTest
{
    #[TestWith(['source'])]
    #[TestWith(['development'])]
    #[TestWith(['override'])]
    public function testUnknownBuildsShowReleaseInformationWithoutSuggestingAnUpgrade(string $kind): void
    {
        if ($kind !== 'source' || getenv('FM_TEST_RELEASE') === '1') {
            $program = $this->unpack() . 'index.php';
            $build = $kind === 'source' ? 'development' : $kind;
            $source = preg_replace("/const FM_BUILD_KIND='[^']*'/", "const FM_BUILD_KIND='$build'", file_get_contents($program), 1);
            file_put_contents($program, $source);
        }
        $site = $this->server();
        $now = time();
        $file = $this->env['FM_STATE'] . '/update-check.json';
        $cache = ['tag'=>'v0.1.3','hasZip'=>true,'hasSignature'=>true,'checkedAt'=>$now,'attemptedAt'=>$now];
        file_put_contents($file, json_encode($cache));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#updateButton');
            $page->click('#checkUpdates');
            Expect::locator($page->locator('#updateState'))->toContainText('Checked');
            Expect::locator($page->locator('#updateResult'))->toContainText('Latest release · v0.1.3');
            self::assertFalse($page->locator('#updateDownload')->isVisible());
            self::assertFalse($page->locator('#updateGuide')->isVisible());
            Expect::locator($page->locator('#updateNotice'))->toContainText('Cannot compare');
            self::assertFalse($page->locator('#installUpdate')->isVisible());
            self::assertFalse($page->locator('#updateDot')->isVisible());
            self::assertStringEndsWith('/tag/v0.1.3', $page->locator('#updateRelease')->getAttribute('href'));
            foreach ([320, 768, 1280] as $width) {
                $page->setViewportSize($width, 740);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const panel = document.getElementById('updatePanel');
                        const box = panel.getBoundingClientRect();
                        return box.left >= 0 && box.right <= innerWidth && box.height < 200 &&
                            panel.scrollWidth <= panel.clientWidth &&
                            [...panel.querySelectorAll('.primary')].filter(el => el.getClientRects().length).length === 1;
                    }
                    JS), "Release details fit at $width px");
            }
            file_put_contents($file, json_encode(['hasZip'=>false,'tag'=>'v0.1.4'] + $cache));
            $page->click('#checkUpdates');
            Expect::locator($page->locator('#updateResult'))->toContainText('v0.1.4');
            self::assertFalse($page->locator('#updateDownload')->isVisible());
            self::assertTrue($page->locator('#updateRelease')->isVisible());
            self::assertFalse($page->locator('#updateGuide')->isVisible());
            self::assertStringEndsWith('/tag/v0.1.4', $page->locator('#updateRelease')->getAttribute('href'));
            self::assertFalse($page->locator('#installUpdate')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testDailyChecksDefaultOnAndCanBeDisabledInSettings(): void
    {
        // Give this isolated copy a known tagged identity regardless of the checkout.
        $program = $this->unpack() . 'index.php';
        $source = file_get_contents($program);
        foreach (['FM_VERSION'=>'0.1.9','FM_BUILD_KIND'=>'tag','FM_RELEASE_TAG'=>'v0.1.9'] as $key=>$value) {
            $source = preg_replace("/const $key='[^']*'/", "const $key='$value'", $source, 1);
        }
        file_put_contents($program, $source);
        $site = $this->server();
        $file = $this->env['FM_STATE'] . '/update-check.json';
        $this->seedUpdateCache(dirname($file));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->emulateMedia(['reducedMotion'=>'reduce']);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree');
            self::assertFalse($page->locator('#updateDot')->isVisible());
            $page->locator('#updateButton')->press('Enter');
            $page->waitForSelector('#updatePanel:popover-open');
            self::assertSame(0, $page->locator('#updatePanel input')->count());
            self::assertFalse($page->locator('#updateDownload')->isVisible());

            // Seed a fresh server response so this exercises POST and CSRF without network access.
            $now = time();
            // Even a signed ZIP must never be suggested when the installation is newer.
            file_put_contents($file, json_encode(['tag'=>'v0.1.3','hasZip'=>true,'hasSignature'=>true,'checkedAt'=>$now,'attemptedAt'=>$now]));
            $page->click('#checkUpdates');
            Expect::locator($page->locator('#updateState'))->toContainText('Checked');
            Expect::locator($page->locator('#updateNotice'))->toContainText('No action needed');
            foreach (['updateDot','updateGuide','updateDownload','installUpdate'] as $id) {
                self::assertFalse($page->locator('#'.$id)->isVisible());
            }
            file_put_contents($file, json_encode(['tag'=>'v0.1.10','hasZip'=>true,'checkedAt'=>$now,'attemptedAt'=>$now]));
            $page->evaluate(<<<'JS'
                () => {
                    const original = window.fetch;
                    window.fetch = (url, options) => {
                        if (!String(url).includes('route=updates')) return original(url, options);
                        window.fetch = original;
                        return new Promise(resolve => { window.finishCheck = () => resolve(original(url, options)); });
                    };
                }
                JS);
            $page->click('#checkUpdates');
            Expect::locator($page->locator('#checkUpdates'))->toContainText('Checking');
            self::assertTrue($page->locator('#checkUpdates')->isDisabled());
            self::assertSame('true', $page->locator('#checkUpdates')->getAttribute('aria-busy'));
            self::assertFalse($page->locator('#updateRelease')->isVisible());
            $page->evaluate('window.finishCheck()');
            Expect::locator($page->locator('#updateResult'))->toContainText('Update available · v0.1.10');
            Expect::locator($page->locator('#updateState'))->toContainText('Checked');
            Expect::locator($page->locator('#updateTime'))->toContainText('Cached');
            self::assertFalse($page->locator('#checkUpdates')->isDisabled());
            self::assertTrue($page->locator('#updateDownload')->isVisible());
            self::assertTrue($page->locator('#updateGuide.primary')->isVisible());
            self::assertFalse($page->locator('#installUpdate')->isVisible());
            self::assertSame('https://github.com/RN-Kushwaha/fileMagician/releases/download/v0.1.10/fileMagician.zip',
                $page->locator('#updateDownload')->getAttribute('href'));
            self::assertSame('https://github.com/RN-Kushwaha/fileMagician/blob/v0.1.10/DEPLOY.md#backup-and-upgrade',
                $page->locator('#updateGuide')->getAttribute('href'));
            self::assertTrue($page->locator('#updateDot')->isVisible());
            self::assertStringContainsString('v0.1.10', $page->locator('#updateButton')->getAttribute('aria-label'));
            self::assertStringEndsWith('/tag/v0.1.9', $page->locator('.appVersion')->getAttribute('href'));
            self::assertSame('https://github.com/RN-Kushwaha/fileMagician/releases/tag/v0.1.10',
                $page->locator('#updateRelease')->getAttribute('href'));
            foreach ([320, 768, 1280] as $width) {
                $page->setViewportSize($width, 740);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const panel = document.getElementById('updatePanel').getBoundingClientRect();
                        const check = document.getElementById('checkUpdates').getBoundingClientRect();
                        return panel.width <= 290 && panel.height < 175 && check.height <= 32 && check.width < panel.width * .65
                            && panel.left >= 0 && panel.right <= innerWidth && panel.top >= 0
                            && panel.bottom <= document.getElementById('metadata').getBoundingClientRect().top
                            && document.documentElement.scrollWidth <= innerWidth;
                    }
                    JS), "Update panel at $width px");
            }
            $page->keyboard()->press('Escape');
            Expect::locator($page->locator('#updatePanel'))->toBeHidden();
            $page->reload();
            $page->waitForSelector('#updateDot:visible');
            $page->click('#updateButton');

            // A failed recheck must not remove the known update.
            file_put_contents($file, json_encode(['tag'=>'v0.1.10','checkedAt'=>$now - 1,'attemptedAt'=>$now]));
            $page->click('#checkUpdates');
            Expect::locator($page->locator('#updateNotice'))->toContainText('Check failed');
            Expect::locator($page->locator('#checkUpdates'))->toContainText('Retry');
            self::assertFalse($page->locator('#updateDownload')->isVisible());
            self::assertTrue($page->locator('#updateDot')->isVisible());
            self::assertSame('https://github.com/RN-Kushwaha/fileMagician/releases',
                $page->locator('#updateRelease')->getAttribute('href'));

            $old = $now - 86401;
            file_put_contents($file, json_encode(['tag'=>'v0.1.9','checkedAt'=>$old,'attemptedAt'=>$old]));
            $page->route('**/*route=updates*', fn($route) => $route->fulfill(['contentType'=>'application/json',
                'body'=>json_encode(['tag'=>'v0.1.11','available'=>true,'checkedAt'=>$now,'due'=>false,'failed'=>false])]));
            $page->reload();
            $page->waitForSelector('#updateDot:visible');
            $page->click('#updateButton');
            Expect::locator($page->locator('#updateResult'))->toContainText('v0.1.11');
            $page->keyboard()->press('Escape');
            $page->click('#settingsHandler');
            $page->click('#settingsDrawer [data-settings=updates]');
            $page->waitForSelector('#settings[data-ready=true] #dailyUpdates');
            self::assertTrue($page->locator('#dailyUpdates')->isChecked());
            $page->click('#dailyUpdates');
            $page->reload();
            $page->waitForSelector('#settings[data-ready=true] #dailyUpdates');
            self::assertFalse($page->locator('#dailyUpdates')->isChecked());
            $page->click('#settingsDrawer [aria-label="Close settings"]');
            $page->waitForSelector('#fileTree');
            $page->click('#updateButton');
            Expect::locator($page->locator('#updateResult'))->toContainText('No newer release found');
            Expect::locator($page->locator('#updateNotice'))->toContainText('No action needed');
            self::assertFalse($page->locator('#updateDot')->isVisible());
            $page->click('#checkUpdates');
            Expect::locator($page->locator('#updateResult'))->toContainText('v0.1.11');
            self::assertFalse($page->locator('#updateDownload')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
