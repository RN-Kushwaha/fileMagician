<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class SessionNoticeTest extends SiteTest
{
    public function testTypingAndRenewalPreserveTheEditorAcrossExpiry(): void
    {
        $this->unpack();
        $site = $this->server(['FILEMAGICIAN_SQLITE'=>'0']);
        $path = $this->workspace . '/draft.txt';
        file_put_contents($path, '');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $context = $browser->newContext();
            $page = $context->newPage();
            $page->clock()->install();
            $page->goto($site->url . '?open=draft.txt');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('.editor.ace_editor:visible');
            $sessionId = $context->cookies([$site->url])[0]['value'];
            $file = $this->home . '/sess_' . $sessionId;
            $setLast = static function (int $elapsed) use ($file): void {
                $seen = time() - $elapsed;
                file_put_contents($file, preg_replace('/last\|i:\d+;/', "last|i:$seen;", file_get_contents($file)));
            };

            $page->click('.editor.ace_editor:visible');
            $page->clock()->fastForward(61_000);
            $setLast(1800);
            $page->keyboard()->type('retain this draft');
            $page->waitForSelector('.tab.unsaved');
            $page->waitForFunction(<<<'JS'
async () => {
    const response = await fetch('?route=session');
    const session = await response.json();
    return session.deadline - session.serverTime > 3500;
}
JS);
            $setLast(3500);
            $page->evaluate("() => window.dispatchEvent(new Event('focus'))");
            $page->waitForSelector('#sessionNotice:popover-open');
            $page->click('#sessionNotice button');
            $page->waitForSelector('#sessionNotice:popover-open', ['state'=>'hidden']);

            $setLast(3601);
            $page->evaluate("() => window.dispatchEvent(new Event('focus'))");
            $page->waitForSelector('#sessionNotice a:visible');
            self::assertStringContainsString('expired', $page->locator('#sessionNotice p')->textContent());
            self::assertSame('', file_get_contents($path));

            $login = $context->newPage();
            $login->goto($page->locator('#sessionNotice a')->evaluate('link => link.href'));
            $login->locator('#inputEmail')->fill(self::EMAIL);
            $login->locator('#inputPassword')->fill($this->password);
            $login->click('[name=signin]');
            $login->waitForSelector('#fileTree');
            $login->close();
            $page->evaluate("() => window.dispatchEvent(new Event('focus'))");
            $page->waitForSelector('#sessionNotice:popover-open', ['state'=>'hidden']);
            $page->click('#saveTab');
            $page->waitForSelector('.tab.unsaved', ['state'=>'hidden']);
            self::assertSame('retain this draft', file_get_contents($path));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
