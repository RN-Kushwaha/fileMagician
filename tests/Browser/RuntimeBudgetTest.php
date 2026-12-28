<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

/** Deterministic work limits on the extracted build. Wall-clock times depend on the host. */
final class RuntimeBudgetTest extends SiteTest
{
    public function testNavigationPreviewAndCanvasBudgets(): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/scratch/readme.txt', 'demo');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileLists .itemName[title=scratch]');
            $page->click('#fileTree [data-path=scratch]');
            $page->waitForSelector('#fileLists .itemName[title="readme.txt"]');
            $page->waitForSelector('#fileTree [data-path="scratch/readme.txt"]');
            self::assertSame(['#','scratch'], $page->evaluate(<<<'JS'
                () => performance.getEntriesByType('resource').map(entry => new URL(entry.name).searchParams)
                    .filter(query => query.get('operation') === 'get_node' || query.get('route') === 'uploads')
                    .map(query => query.get('id'))
                JS));

            self::assertSame([], $page->evaluate(<<<'JS'
                () => performance.getEntriesByType('resource').map(entry => entry.name)
                    .filter(url => /\/fm-(console|panel|diff-worker)\./.test(url))
                JS));
            // Hold a file read until a newer selection supersedes it.
            $page->evaluate(<<<'JS'
                () => {
                    const original = window.fetch;
                    window.fetch = (url, options) => {
                        if (!String(url).includes('operation=get_content')) return original(url, options);
                        window.fetch = original;
                        window.fileRead = options.signal;
                        return new Promise((resolve, reject) => options.signal.addEventListener('abort',
                            () => reject(options.signal.reason), {once:true}));
                    };
                }
                JS);
            $page->click('#fileTree [data-path="scratch/readme.txt"]');
            $page->waitForFunction('() => !!window.fileRead');
            $page->click('#fileTree [data-path="/"]');
            $page->waitForSelector('#fileLists .itemName[title=scratch]');
            self::assertTrue($page->evaluate('() => window.fileRead.aborted'));
            self::assertSame([], $page->pageErrors());

            $page->goto($site->url . '?route=builder');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->frameLocator('#builderPreview')->locator('main [data-field=heading]')->first()->waitFor();
            $page->evaluate(<<<'JS'
                () => {
                    const frame = document.querySelector('#builderPreview');
                    window.initialDoc = frame.contentDocument;
                    window.initialRow = document.querySelector('#builderOutline button');
                    const input = document.querySelector('[data-property=heading]');
                    for (let n = 0; n < 5; n++) {
                        input.value = '<b>Heading ' + n + '</b>';
                        input.dispatchEvent(new Event('input', {bubbles:true}));
                    }
                }
                JS);
            $page->waitForFunction(<<<'JS'
                () => document.querySelector('#builderPreview').contentDocument.querySelector('main [data-field=heading]')?.textContent === '<b>Heading 4</b>'
                JS);
            self::assertTrue($page->evaluate(<<<'JS'
                () => initialDoc === document.querySelector('#builderPreview').contentDocument &&
                    !initialDoc.querySelector('main [data-field=heading] b') && initialRow.isConnected &&
                    initialRow.title.includes('<b>Heading 4</b>')
                JS));

            $page->goto($site->url . '?route=imageNew');
            $page->click('[data-inspector=export]');
            $page->evaluate(<<<'JS'
                () => {
                    window.buffers = [];
                    const create = document.createElement.bind(document);
                    document.createElement = (tag, ...args) => {
                        const element = create(tag, ...args);
                        if (tag === 'canvas') buffers.push(element);
                        return element;
                    };
                }
                JS);
            $page->click('#optimize');
            $page->waitForSelector('#exportDownload:enabled');
            $page->evaluate(<<<'JS'
                () => {
                    const width = document.querySelector('#exportWidth');
                    for (let i = 0; i < 12; i++) {
                        width.value = 1199 - i;
                        width.dispatchEvent(new Event('input', {bubbles:true}));
                    }
                }
                JS);
            $page->waitForSelector('#exportDownload:enabled');
            self::assertStringContainsString('1188 ×', $page->locator('#exportSize')->textContent());
            $page->click('#closeOptimizer');
            self::assertSame([3,0], $page->evaluate('() => [buffers.length, buffers.reduce((n,c) => n + c.width*c.height, 0)]'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
