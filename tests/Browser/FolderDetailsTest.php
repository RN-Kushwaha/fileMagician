<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class FolderDetailsTest extends SiteTest
{
    public static function browsers(): array { return [['chromium'], ['webkit']]; }

    #[DataProvider('browsers')]
    public function testListDetailsAndSelectionRibbon(string $engine): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/sample.txt', 'sample');
        chmod($this->workspace . '/sample.txt', 0640);
        touch($this->workspace . '/sample.txt', 946684800);
        $site = $this->server();
        $site->login($this->password);
        $listing = json_decode($site->request('?route=uploads&directory=%2F'), true, flags:JSON_THROW_ON_ERROR);
        $file = array_values(array_filter($listing['files'], fn($item) => $item['name'] === 'sample.txt'))[0];
        $folder = array_values(array_filter($listing['folders'], fn($item) => $item['name'] === 'scratch'))[0];
        self::assertSame(6, $file['metadata']['sizeByte']);
        self::assertSame('0640', $file['metadata']['permission']);
        self::assertStringStartsWith('d', $folder['metadata']['permissionFull']);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1280, 800)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $row = $page->locator('#fileLists .folderItem[data-id="sample.txt"]');
            $row->waitFor();
            $remove = $row->locator('.itemDelete');
            self::assertSame('0', $remove->evaluate('button => getComputedStyle(button).opacity'));
            $row->hover();
            self::assertSame(['1', 'auto', 'rgb(181, 34, 59)'], $remove->evaluate(<<<'JS'
                button => {
                    const style = getComputedStyle(button);
                    return [style.opacity, style.pointerEvents, style.color];
                }
                JS));
            self::assertTrue($remove->evaluate(<<<'JS'
                button => {
                    const caption = button.previousElementSibling.querySelector('span').getBoundingClientRect();
                    const icon = button.querySelector('svg').getBoundingClientRect();
                    const details = button.closest('.folderItem').querySelector('.itemDetails').getBoundingClientRect();
                    return icon.left >= caption.right && icon.left - caption.right < 16 && icon.right < details.left;
                }
                JS));
            self::assertSame('0', $page->locator('#fileLists .folderItem[data-id="scratch"] .itemDelete')
                ->evaluate('button => getComputedStyle(button).opacity'));
            foreach (['Size', 'Last modified', 'Type', 'Permissions'] as $heading) {
                self::assertSame(1, $page->locator('#fileLists .fileListHeader span:text-is("' . $heading . '")')->count());
            }
            self::assertSame($file['metadata']['size'], $row->locator('.itemDetail-size')->textContent());
            self::assertSame($file['metadata']['modified'], $row->locator('.itemDetail-modified')->textContent());
            self::assertSame('TXT file', $row->locator('.itemDetail-type')->textContent());
            self::assertSame('640', $row->locator('.itemDetail-permissions')->textContent());
            $modified = $page->locator('#fileLists .fileListHeader .itemDetail-modified');
            self::assertGreaterThanOrEqual(220, $modified->evaluate('cell => cell.getBoundingClientRect().width'));
            $grip = $page->locator('[aria-label="Resize Last modified column"]');
            $grip->focus();
            $grip->press('ArrowRight');
            self::assertSame('230px', $page->evaluate('document.querySelector("#fileLists").style.getPropertyValue("--file-col-modified")'));
            self::assertSame(230, $row->locator('.itemDetail-modified')->evaluate('cell => cell.getBoundingClientRect().width'));
            $row->locator('.itemName')->click();
            $details = $page->locator('#details')->textContent();
            self::assertStringContainsString('sample.txt', $details);
            self::assertStringContainsString('640', $details);
            self::assertStringContainsString($file['metadata']['modified'], $details);
            self::assertStringNotContainsString('1 folder', $details);
            $page->locator('#fileLists .itemName[title="scratch"]')->click(['modifiers'=>['Meta']]);
            self::assertStringContainsString('2 selected', $page->locator('#details')->textContent());
            self::assertStringContainsString('1 folder', $page->locator('#details')->textContent());
            $page->locator('#fileLists')->click(['position'=>['x'=>5,'y'=>300]]);
            self::assertStringContainsString('1 folder', $page->locator('#details')->textContent());
            $page->click('#folderViewButton')->click('#view-columns');
            self::assertTrue($page->locator('#fileLists .fileListHeader .itemDetail-permissions')->isVisible());
            self::assertSame('230px', $page->evaluate('document.querySelector("#fileLists").style.getPropertyValue("--file-col-modified")'));
            $page->reload();
            $page->locator('#fileLists .folderItem[data-id="sample.txt"]')->waitFor();
            self::assertSame('230px', $page->evaluate('document.querySelector("#fileLists").style.getPropertyValue("--file-col-modified")'));
            $grip = $page->locator('[aria-label="Resize Last modified column"]');
            $box = $grip->boundingBox();
            $page->mouse()->move($box['x'] + 4, $box['y'] + 10);
            $page->mouse()->down();
            $page->mouse()->move($box['x'] + 34, $box['y'] + 10);
            $page->mouse()->up();
            self::assertSame('260px', $page->evaluate('document.querySelector("#fileLists").style.getPropertyValue("--file-col-modified")'));
            self::assertSame(260, $row->locator('.itemDetail-modified')->evaluate('cell => cell.getBoundingClientRect().width'));
            self::assertSame('640', $row->locator('.itemDetail-permissions')->textContent());
            $page->locator('#fileLists .itemName[title="sample.txt"]')->click();
            self::assertStringContainsString('sample.txt', $page->locator('#details')->textContent());
            $page->click('#folderViewButton')->click('#view-list');
            $page->setViewportSize(390, 844);
            self::assertTrue($page->evaluate('document.querySelector("#right_panel").scrollWidth <= innerWidth'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
