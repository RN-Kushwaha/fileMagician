<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class FolderSortFilterTest extends SiteTest
{
    public static function configurations(): array { return [['chromium', false], ['webkit', true]]; }

    #[DataProvider('configurations')]
    public function testSortingAndFilteringAcrossViews(string $engine, bool $clean): void
    {
        $app = $this->unpack('manager/');
        mkdir($this->workspace . '/alphaDir');
        mkdir($this->workspace . '/zetaDir');
        $files = ['a2.php'=>[2, 1700000100], 'a10.php'=>[10, 1700000300], 'b.txt'=>[5, 1700000200], 'README'=>[4, 1700000400]];
        foreach ($files as $name => [$size, $time]) {
            file_put_contents($this->workspace . '/' . $name, str_repeat('x', $size));
            touch($this->workspace . '/' . $name, $time);
        }
        file_put_contents($this->workspace . '/.env', 'hidden');
        mkdir($this->workspace . '/.hidden');
        file_put_contents($this->workspace . '/.hidden/nested.txt', 'nested');
        $site = $clean ? $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php')) : $this->server(prefix:'manager/');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1280, 800)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileLists .itemName[title="a2.php"]');
            $page->waitForSelector('#fileTree [data-path="a2.php"]');
            $hiddenTreeItems = $page->locator('#fileTree [data-path^="."]');
            self::assertSame(0, $hiddenTreeItems->count());
            $names = fn() => $page->evaluate('Array.from(document.querySelectorAll("#fileLists .folderItem .itemName"), item => item.title)');
            $fileNames = fn() => array_values(array_filter($names(), fn($name) => isset($files[$name])));
            self::assertSame(['alphaDir','scratch','zetaDir','a2.php','a10.php','b.txt','README'], $names());
            $page->click('#fileLists [data-sort="name"]');
            self::assertSame(['zetaDir','scratch','alphaDir','README','b.txt','a10.php','a2.php'], $names());
            $page->click('#fileLists .itemName[title="b.txt"]');
            $page->click('#fileLists [data-sort="size"]');
            self::assertSame(['a2.php','README','b.txt','a10.php'], $fileNames());
            self::assertSame('true', $page->locator('#fileLists .itemName[title="b.txt"]')->getAttribute('aria-pressed'));
            self::assertSame('size', $page->evaluate('document.activeElement.dataset.sort'));
            $page->click('#fileLists [data-sort="size"]');
            self::assertSame(['a10.php','b.txt','README','a2.php'], $fileNames());
            $page->click('#fileLists [data-sort="modified"]');
            self::assertSame(['a2.php','b.txt','a10.php','README'], $fileNames());
            $page->click('#fileLists [data-sort="modified"]');
            self::assertSame(['README','a10.php','b.txt','a2.php'], $fileNames());
            $page->click('#fileLists [data-sort="type"]');
            self::assertSame(['README','a2.php','a10.php','b.txt'], $fileNames());

            $page->click('#sortFilterButton');
            $page->waitForSelector('#folderSortFilter:popover-open');
            self::assertTrue($page->evaluate(<<<'JS'
() => ['folderSortKey','folderSortOrder','folderTypeFilter'].every(id => {
    const field = document.getElementById(id).getBoundingClientRect();
    const label = document.querySelector(`label[for="${id}"]`).getBoundingClientRect();
    return label.right <= field.left && Math.abs((label.top + label.height / 2) - (field.top + field.height / 2)) < 2;
})
JS));
            self::assertFalse($page->locator('#folderSortHelpText')->isVisible());
            $page->locator('#folderSortHelp')->hover();
            self::assertTrue($page->locator('#folderSortHelpText')->isVisible());
            $page->locator('#folderSortHelp')->focus();
            $page->mouse()->move(5, 700);
            self::assertTrue($page->locator('#folderSortHelpText')->isVisible());
            $page->locator('#folderSortKey')->focus();
            self::assertFalse($page->locator('#folderSortHelpText')->isVisible());
            $page->locator('#folderTypeFilter')->selectOption('ext:php');
            self::assertSame(['a2.php','a10.php'], $names());
            self::assertSame('true', $page->locator('#sortFilterButton')->getAttribute('aria-pressed'));
            self::assertSame(0, $page->locator('#fileLists input:checked')->count());
            $page->locator('#folderSortOrder')->selectOption('desc');
            self::assertSame(['a10.php','a2.php'], $names());
            $page->click('#sortFilterButton');
            $page->click('#folderFind');
            $page->locator('#folderSearch')->fill('a10');
            self::assertSame(['a10.php'], $names());
            $page->click('#folderFind');
            self::assertSame(['a10.php','a2.php'], $names());
            $page->click('#sortFilterButton');
            $page->locator('#folderTypeFilter')->selectOption('no-extension');
            self::assertSame(['README'], $names());
            $page->click('#folderHidden');
            $withoutExtension = $names();
            sort($withoutExtension);
            self::assertSame(['.env','README'], $withoutExtension);
            self::assertSame('File', $page->locator('#fileLists .folderItem[data-id=".env"] .itemDetail-type')->textContent());
            self::assertSame(2, $hiddenTreeItems->count());
            $page->click('#sortFilterButton');
            $page->click('#fileTree [aria-label="Toggle .hidden"]');
            $page->waitForSelector('#fileTree [data-path=".hidden/nested.txt"]');
            $page->click('#sortFilterButton');
            $page->click('#folderHidden');
            self::assertSame(['README'], $names());
            self::assertSame(0, $hiddenTreeItems->count());
            $page->locator('#folderTypeFilter')->selectOption('files');
            self::assertSame(4, count($names()));
            $page->locator('#folderTypeFilter')->selectOption('folders');
            self::assertSame(['zetaDir','scratch','alphaDir'], $names());
            $page->click('#sortFilterButton');
            $page->click('#folderViewButton')->click('#view-grid');
            self::assertSame(['zetaDir','scratch','alphaDir'], $names());
            $page->click('#folderViewButton')->click('#view-columns');
            $page->locator('#fileLists .itemName[title="alphaDir"]')->click();
            $page->waitForSelector('#folderName [data-directory="alphaDir"]');
            self::assertSame('all', $page->locator('#folderTypeFilter')->inputValue());
            $page->click('#folderBack');
            $page->waitForSelector('#fileLists .itemName[title="a2.php"]');
            $page->reload();
            $page->waitForSelector('#fileLists .itemName[title="a2.php"]');
            self::assertSame('type', $page->locator('#folderSortKey')->inputValue());
            self::assertSame('desc', $page->locator('#folderSortOrder')->inputValue());
            $page->setViewportSize(390, 844);
            $page->click('#sortFilterButton');
            $page->waitForSelector('#folderSortFilter:popover-open');
            self::assertTrue($page->evaluate('document.querySelector("#folderSortFilter").getBoundingClientRect().right <= innerWidth'));
            $page->click('#folderSortHelp');
            self::assertSame('true', $page->locator('#folderSortHelp')->getAttribute('aria-expanded'));
            self::assertTrue($page->locator('#folderSortHelpText')->isVisible());
            $page->click('#folderSortHelp');
            self::assertSame('false', $page->locator('#folderSortHelp')->getAttribute('aria-expanded'));
            $page->locator('#folderTypeFilter')->selectOption('ext:php');
            self::assertSame(['a10.php','a2.php'], $names());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
