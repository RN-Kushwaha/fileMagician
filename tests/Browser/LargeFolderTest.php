<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class LargeFolderTest extends SiteTest
{
    private const HOLD_SECOND_PAGE = <<<'JS'
        () => {
            window.nextPage = null;
            const original = window.fetch;
            window.fetch = async (url, options) => {
                const query = new URL(url, location.href).searchParams;
                if (query.get('id') === 'large' && query.get('page') === '1' && query.has('details')) {
                    window.fetch = original;
                    await new Promise(resolve => { window.nextPage = resolve; });
                }
                return original(url, options);
            };
        }
        JS;

    public static function engines(): array
    {
        return [['chromium',5000], ['chromium',10500], ['chromium',20000], ['firefox',10500], ['webkit',10500]];
    }

    #[DataProvider('engines')]
    public function testWindowedNavigationAndSelection(string $engine, int $size): void
    {
        $this->unpack();
        mkdir($this->workspace . '/large');
        for ($i = 0; $i < $size; $i++) touch(sprintf('%s/large/entry-%05d.txt', $this->workspace, $i));
        $end = sprintf('entry-%05d', $size - 1);
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000, env:$this->browserEnvironment($engine)));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $item = fn(string $name) => $page->locator('#fileLists .itemName[title="' . $name . '"]');
            $page->click('#fileTree [aria-label="Toggle large"]');
            $page->waitForSelector('#fileTree [data-path="large/entry-00000.txt"]');
            self::assertLessThan(180, $page->locator('#fileTree .entry')->count());
            $page->locator('#searchString')->fill($end);
            $page->waitForSelector('#fileTree mark:has-text("' . $end . '")');
            $page->locator('#searchString')->fill('');
            $page->evaluate('document.querySelector("#explorer").scrollTop = 0');
            if (getenv('FM_BENCHMARK')) {
                $page->waitForSelector('#fileTree [data-path="large"]');
                $metrics = $page->evaluate(<<<'JS'
                    async () => {
                        const list = document.querySelector('#fileLists');
                        const start = performance.now();
                        document.querySelector('#fileTree [data-path="large"]').click();
                        const until = async test => {
                            while (!test()) {
                                if (performance.now() - start > 8000) throw Error('Folder navigation timed out');
                                await new Promise(requestAnimationFrame);
                            }
                            return Math.round(performance.now() - start);
                        };
                        const usable = await until(() => !list.inert && list.querySelector('[title="entry-00000.txt"]'));
                        const complete = await until(() => !list.hasAttribute('data-loading'));
                        return {usable,complete};
                    }
                    JS);
                self::assertIsInt($metrics['usable']);
                self::assertGreaterThanOrEqual($metrics['usable'], $metrics['complete']);
                fwrite(STDERR, json_encode(compact('engine','size','metrics'),JSON_THROW_ON_ERROR) . "\n");
                $page->click('#folderUp');
                $page->waitForSelector('#fileLists [title="large"]');
                $page->evaluate('performance.clearResourceTimings()');
            }
            // Keep page two pending until a real click and keyboard focus work on page one.
            $page->evaluate(self::HOLD_SECOND_PAGE);
            $page->click('#fileTree [data-path="large"]');
            $first = $item('entry-00000.txt');
            $last = $item($end . '.txt');
            $page->waitForFunction('() => !!window.nextPage');
            self::assertTrue($page->evaluate("() => document.querySelector('#fileLists').hasAttribute('data-loading') && document.querySelector('#selectAll').disabled"));
            $first->click();
            $first->focus();
            $page->evaluate('() => window.nextPage()');
            $page->waitForSelector('#fileLists:not([data-loading]) .itemName[title="entry-00000.txt"][aria-pressed=true]:focus');
            self::assertSame((int)ceil($size/2048), $page->evaluate(<<<'JS'
                () => performance.getEntriesByType('resource').filter(entry => {
                    const query = new URL(entry.name).searchParams;
                    return query.get('id') === 'large' && query.has('details');
                }).length
                JS));
            $page->keyboard()->press('End');
            $page->waitForSelector('#fileLists .itemName[title="' . $end . '.txt"]:focus');
            $last->click(['modifiers'=>['Shift']]);
            self::assertSame('true', $page->locator('#selectAll')->getAttribute('aria-pressed'));
            foreach (['list', 'grid', 'columns'] as $mode) {
                $page->click('#folderViewButton')->click('#view-' . $mode);
                $page->evaluate('document.querySelector("#fileLists").scrollTop = 0');
                $page->waitForSelector('#fileLists .itemName[title="entry-00000.txt"][aria-pressed=true]');
                $page->evaluate('document.querySelector("#fileLists").scrollTop = 1e7');
                $page->waitForSelector('#fileLists .itemName[title="' . $end . '.txt"][aria-pressed=true]');
                self::assertLessThan(250, $page->locator('#fileLists .folderItem')->count());
            }
            $page->click('#sortFilterButton');
            $page->locator('#folderSortOrder')->selectOption('desc');
            $page->keyboard()->press('Escape');
            $page->evaluate('document.querySelector("#fileLists").scrollTop = 0');
            $page->waitForSelector('#fileLists .itemName[title="' . $end . '.txt"][aria-pressed=true]');
            $page->click('#folderFind');
            $page->locator('#folderSearch')->fill('entry-00012');
            self::assertSame(1, $page->locator('#fileLists .selected')->count());
            self::assertSame('entry-00012.txt', $page->locator('#fileLists .selected .itemName')->textContent());
            self::assertSame([], $page->pageErrors());
            $browser->close();
            if ($size === 20000) {
                touch($this->workspace . '/large/overflow.txt');
                $site->login($this->password);
                $site->files('get_node', ['id'=>'large','details'=>1,'page'=>0], 413);
            }
        } finally {
            $driver->close();
        }
    }

    public function testPartialResultsCannotOutliveNavigationOrDirectoryChanges(): void
    {
        $this->unpack();
        mkdir($this->workspace . '/large');
        for ($i = 0; $i < 2500; ++$i) touch(sprintf('%s/large/entry-%05d.txt', $this->workspace, $i));
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(390,844);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            foreach ([390,820] as $width) {
                $page->setViewportSize($width,900);
                $page->evaluate(self::HOLD_SECOND_PAGE);
                $page->locator('#fileLists [title="large"]')->dblclick();
                $page->waitForSelector('#fileLists[data-loading] .itemName[title="entry-00000.txt"]');
                $page->waitForFunction('() => !!window.nextPage');
                self::assertTrue($page->evaluate('() => document.documentElement.scrollWidth <= innerWidth'));
                if ($width === 390) {
                    $page->click('#folderUp');
                    $page->waitForSelector('#fileLists [title="large"]');
                    $page->evaluate('() => window.nextPage()');
                } else {
                    touch($this->workspace . '/large/inserted.txt');
                    $page->evaluate('() => window.nextPage()');
                    $page->waitForSelector('#fileLists:text-is("Folder incomplete. Refresh to try again.")');
                    self::assertSame(0, $page->locator('#fileLists .folderItem')->count());
                    $page->click('#refreshHandler');
                    $page->waitForSelector('#fileLists:not([data-loading]) .itemName[title="entry-00000.txt"]');
                }
            }
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
