<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class ColumnDepthTest extends SiteTest
{
    public static function configurations(): array
    {
        return [['chromium', false], ['chromium', true], ['webkit', false], ['webkit', true]];
    }

    #[DataProvider('configurations')]
    public function testSingleClickNavigationThroughTwentyLevels(string $engine, bool $clean): void
    {
        $app = $this->unpack('manager/');
        $path = $this->workspace;
        for ($level = 1; $level <= 20; ++$level) {
            $path .= '/level' . str_pad((string)$level, 2, '0', STR_PAD_LEFT);
            mkdir($path);
        }
        mkdir($this->workspace . '/other');
        file_put_contents($path . '/leaf.txt', 'deep file');
        $site = $clean ? $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php')) : $this->server(prefix:'manager/');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1200, 800)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#folderViewButton')->click('#view-columns');
            $folder = fn(string $name) => $page->locator('#fileLists .itemName[title="' . $name . '"]');
            // Modified clicks select folders without opening them.
            $folder('level01')->click(['modifiers'=>['Meta']]);
            self::assertSame('true', $folder('level01')->getAttribute('aria-pressed'));
            self::assertSame('Workspace', $page->locator('#folderName')->textContent());
            $page->click('#multiSelect');
            $folder('level01')->click();
            self::assertSame('false', $folder('level01')->getAttribute('aria-pressed'));
            $folder('level01')->click();
            self::assertSame('true', $folder('level01')->getAttribute('aria-pressed'));
            self::assertSame('Workspace', $page->locator('#folderName')->textContent());
            $page->click('#multiSelect');
            for ($level = 1; $level <= 20; ++$level) {
                $folder('level' . str_pad((string)$level, 2, '0', STR_PAD_LEFT))->click();
                if ($level === 3) {
                    $folder('level04')->waitFor();
                    $alignment = $page->evaluate(<<<'JS'
() => {
    const header = document.querySelector('#fileLists .fileListHeader');
    const row = document.querySelector('#fileLists .folderItem');
    const result = {};
    for (const key of ['size', 'modified', 'type', 'permissions']) {
        const heading = header.querySelector('.itemDetail-' + key);
        const value = row.querySelector('.itemDetail-' + key);
        const visible = getComputedStyle(heading).display !== 'none';
        result[key] = {
            visible,
            valueVisible: getComputedStyle(value).display !== 'none',
            sameLine: !visible || Math.abs(heading.getBoundingClientRect().top - header.getBoundingClientRect().top) < 2,
            aligned: !visible || Math.abs(heading.getBoundingClientRect().left - value.getBoundingClientRect().left) < 3,
        };
    }
    return result;
}
JS);
                    foreach ($alignment as $column) {
                        self::assertSame($column['visible'], $column['valueVisible']);
                        self::assertTrue($column['sameLine']);
                        self::assertTrue($column['aligned']);
                    }
                    self::assertFalse($alignment['permissions']['visible']);
                }
            }
            $page->waitForSelector('#fileLists .itemName[title="leaf.txt"]');
            self::assertSame(20, $page->locator('.ancestorColumn')->count());
            $rootLoads = $page->evaluate(<<<'JS'
() => performance.getEntriesByType('resource').filter(entry => {
    const url = new URL(entry.name);
    return url.pathname.endsWith('/api/files/node') || (url.searchParams.get('route') === 'files' &&
        url.searchParams.get('operation') === 'get_node' && url.searchParams.get('id') === '#');
}).length
JS);
            self::assertLessThanOrEqual(5, $rootLoads, 'Deep browsing should not repeatedly reload the explorer root.');
            self::assertTrue($page->evaluate(<<<'JS'
() => {
    const browser = document.querySelector('#folderBrowser');
    const list = document.querySelector('#fileLists').getBoundingClientRect();
    const viewport = browser.getBoundingClientRect();
    return browser.scrollLeft > 0 && list.right <= viewport.right + 1 && list.left < viewport.right;
}
JS));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
