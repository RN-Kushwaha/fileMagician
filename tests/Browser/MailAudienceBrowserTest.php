<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class MailAudienceBrowserTest extends SiteTest
{
    public function testSubscriberSearchAndSignedWrites(): void
    {
        $site = $this->server(['FM_FORM_ROOT'=>$this->workspace]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=mail&folder=scratch');
            $page->waitForSelector('#mailInbox:visible');
            $page->evaluate(<<<'JS'
                () => {
                    const send = window.fetch;
                    window.audienceRequests = [];
                    window.fetch = (url, options = {}) => {
                        const target = new URL(url, location.href);
                        if (target.searchParams.get('view') === 'audience') {
                            const token = document.querySelector('meta[name="csrf-token"]').content;
                            const header = new Headers(options.headers).get('X-CSRF-Token');
                            window.audienceRequests.push([options.method, options.mode,
                                options.method === 'POST' ? header === token : header === null,
                                !target.href.includes(token) && !target.searchParams.has('csrf')]);
                        }
                        return send(url, options);
                    };
                }
                JS);
            $page->click('[data-mail-view=subscribers]');
            self::assertSame($site->url . '?route=mail&view=subscribers&folder=scratch', $page->url());
            $page->waitForSelector('#audienceStatus:has-text("0 subscribers")');
            $page->waitForSelector('#audienceTable th:has-text("Email")');
            $page->click('#audienceAdd');
            $page->locator('#audienceImport [name=list]')->fill('news');
            $page->evaluate(<<<'JS'
                () => {
                    const data = new DataTransfer();
                    data.items.add(new File(['email\nreader@example.test'], 'readers.csv', {type:'text/csv'}));
                    document.querySelector('#audienceImport [name=csv]').files = data.files;
                    document.querySelector('#audienceImport').requestSubmit();
                    document.querySelector('#audienceImport').requestSubmit();
                }
                JS);
            $page->waitForSelector('#audienceStatus:has-text("Imported 1 pending")');
            $page->click('#audienceRows button');
            $page->locator('#audienceDetails input')->fill('+weekly');
            $page->click('#audienceDetails button');
            $page->waitForSelector('#audienceStatus:has-text("Subscriber saved")');
            $csv = $page->evaluate(<<<'JS'
                async () => {
                    const original = URL.createObjectURL;
                    try {
                        const download = new Promise(resolve => {
                            URL.createObjectURL = blob => {
                                resolve(blob.text());
                                return original.call(URL, blob);
                            };
                        });
                        document.querySelector('#audienceExport').click();
                        return await download;
                    } finally { URL.createObjectURL = original; }
                }
                JS);
            self::assertStringContainsString('"reader@example.test","news","pending","\'+weekly"', $csv);
            $page->locator('#audienceSearch [name=q]')->fill('other');
            $page->click('#audienceSearch button:first-of-type');
            $page->waitForSelector('#audienceStatus:has-text("0 subscribers")');
            $read = ['GET', 'same-origin', true, true];
            $write = ['POST', 'same-origin', true, true];
            self::assertSame([$read, $write, $write, $read, $read], $page->evaluate('() => window.audienceRequests'));
            $page->click('#audienceSearch [type=reset]');
            $page->waitForSelector('#audienceRows td:has-text("+weekly")');
            $page->click('#audienceTable th button:text-is("Email")');
            $page->waitForSelector('#audienceTable th[aria-sort=ascending]:has-text("Email")');
            $page->locator('#audienceSearch [name=status]')->selectOption('active');
            $page->waitForSelector('#audienceRows td:has-text("No matching subscribers")');
            $page->locator('#audienceSearch [name=status]')->selectOption('pending');
            $page->waitForSelector('#audienceRows td:has-text("reader@example.test")');
            $grip = $page->locator('#audienceTable [aria-label="Resize List column"]');
            $width = $grip->evaluate('el => el.parentElement.offsetWidth');
            $grip->press('ArrowRight');
            self::assertGreaterThan($width, $grip->evaluate('el => el.parentElement.offsetWidth'));
            $page->click('#audienceSearch [aria-label="Choose columns"]');
            self::assertTrue($page->locator('dialog[open]')->evaluate(<<<'JS'
                panel => {
                    const box = panel.getBoundingClientRect();
                    const close = panel.querySelector('[aria-label=Close]').getBoundingClientRect();
                    return box.top >= 8 && box.left >= 8 && box.bottom <= innerHeight - 8
                        && box.right <= innerWidth - 8 && box.right - close.right < 20;
                }
                JS));
            $page->locator('dialog[open]')->press('Escape');
            $page->waitForSelector('#audienceSearch [aria-label="Choose columns"]:focus');
            $page->click('#audienceSearch [aria-label="Choose columns"]');
            $page->click('dialog[open] label:has-text("Tags") input');
            $page->click('dialog[open] button[aria-label="Close"]');
            self::assertSame(0, $page->locator('#audienceRows td:visible:has-text("+weekly")')->count());
            $page->goto($page->url());
            $page->waitForSelector('#audienceRows td:has-text("reader@example.test")');
            self::assertSame(0, $page->locator('#audienceTable th:visible:has-text("Tags")')->count());
            self::assertGreaterThan($width, $grip->evaluate('el => el.parentElement.offsetWidth'));
            $page->click('#audienceSearch [aria-label="Choose columns"]');
            $page->click('button:has-text("Reset columns")');
            $page->waitForSelector('#audienceRows td:has-text("+weekly")');
            self::assertSame($width, $grip->evaluate('el => el.parentElement.offsetWidth'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
