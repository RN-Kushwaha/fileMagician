<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class BackupCodesTest extends SiteTest
{
    public function testSetupOffersCopyAndDownloadBeforeSignIn(): void
    {
        $this->unpack();
        $state = $this->home . '/state';
        $site = $this->server(['FILEMAGICIAN_STATE'=>$state, 'FILEMAGICIAN_ROOT'=>$this->workspace], hosting:true);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#setupCode')->fill(file_get_contents(glob($state . '/setup-code-*.txt')[0]));
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->locator('#confirmPassword')->fill($this->password);
            $page->click('[name=create]');
            $page->waitForSelector('[data-backup-tools]:visible');
            $continue = $page->locator('[data-backup-continue]');
            $confirmation = $page->locator('[data-backup-confirm] input');
            self::assertTrue($page->locator('.loginFooter a')->isVisible());
            self::assertSame('Continue to login', trim($continue->textContent()));
            self::assertSame(1, $continue->locator('svg')->count());
            self::assertTrue($continue->evaluate(
                'button => Math.abs(button.getBoundingClientRect().right - button.parentElement.getBoundingClientRect().right) < 2'
            ));
            self::assertTrue($continue->isDisabled());
            $confirmation->check();
            self::assertTrue($continue->isDisabled());
            $page->evaluate(<<<'JS'
                () => {
                    Object.defineProperty(navigator, 'clipboard', {configurable:true, value:{
                        writeText: async text => { window.copiedCodes = text; }
                    }});
                    URL.createObjectURL = blob => {
                        window.downloadedCodes = blob.text();
                        return 'blob:' + location.origin + '/test';
                    };
                    HTMLAnchorElement.prototype.click = function () { window.downloadedName = this.download; };
                }
                JS);
            $page->click('[data-backup-download]');
            self::assertSame('fileMagician-backup-codes.txt', $page->evaluate('window.downloadedName'));
            self::assertTrue($continue->isEnabled());
            $confirmation->uncheck();
            self::assertTrue($continue->isDisabled());
            $page->click('[data-backup-copy]');
            $page->waitForSelector('[data-backup-status]:text-is("Backup codes copied.")');
            self::assertTrue($page->evaluate('window.copiedCodes === document.querySelector("#setupBackupCodes").value'));
            self::assertTrue($page->evaluate('window.downloadedCodes.then(text => text.trimEnd() === window.copiedCodes)'));
            self::assertTrue($continue->isDisabled());
            $confirmation->check();
            $continue->click();
            $page->waitForSelector('[name=signin]');
            self::assertSame(0, $page->locator('#setupBackupCodes')->count());
            $browser->close();
        } finally { $driver->close(); }
    }
}
