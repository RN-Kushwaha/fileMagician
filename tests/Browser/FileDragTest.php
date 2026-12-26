<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class FileDragTest extends SiteTest
{
    public static function browsers(): array { return [['chromium'], ['webkit']]; }
    public static function routingModes(): array { return [['chromium', false], ['chromium', true], ['webkit', false], ['webkit', true]]; }

    #[DataProvider('browsers')]
    public function testConfirmedMovesAcrossFolderAndExplorer(string $engine): void
    {
        $this->unpack();
        foreach (['a.txt', 'b.txt', 'c.txt', 'd.txt'] as $name) file_put_contents($this->workspace . '/' . $name, $name);
        mkdir($this->workspace . '/target/child', 0700, true);
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $item = fn(string $name) => $page->locator('#fileLists .itemName[title="' . $name . '"]');
            $item('a.txt')->click();
            $item('b.txt')->click(['modifiers'=>['Meta']]);
            $page->click('#folderMoreButton')->click('#moveItems');
            $page->waitForSelector('#nameDialog[open]');
            $size = $page->evaluate(<<<'JS'
() => Array.from(document.querySelectorAll('#nameDialog .toolbar button'), button => {
    const box = button.getBoundingClientRect(), icon = button.querySelector('svg').getBoundingClientRect();
    return [box.width, box.height, icon.width, icon.height];
})
JS);
            self::assertSame($size[0], $size[1]);
            $page->click('#nameDialog [aria-label="Cancel"]');
            $item('a.txt')->dragTo($item('target'));
            $page->waitForSelector('.decision:has-text("2 selected items")');
            self::assertFileExists($this->workspace . '/a.txt');
            $page->click('.decision [aria-label="Cancel"]');
            self::assertFileExists($this->workspace . '/b.txt');
            $item('a.txt')->dragTo($item('target'));
            $page->emulateMedia(['reducedMotion'=>'reduce']);
            $page->clock()->install();
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $success = $page->locator('#msg .toast[data-tone=success]:has-text("Moved 2 items")');
            $success->waitFor();
            $page->clock()->fastForward(3000);
            $bar = $success->locator('.toastTrack > span');
            $progress = fn() => $bar->evaluate('bar => bar.getBoundingClientRect().width / bar.parentElement.clientWidth');
            self::assertGreaterThan(0.35, $progress());
            self::assertLessThan(0.75, $progress());
            $success->hover();
            $paused = $progress();
            $page->clock()->fastForward(9000);
            self::assertSame($paused, $progress());
            $page->locator('#toggleExplorer')->hover();
            self::assertFileDoesNotExist($this->workspace . '/a.txt');
            self::assertSame('a.txt', file_get_contents($this->workspace . '/target/a.txt'));
            self::assertSame('b.txt', file_get_contents($this->workspace . '/target/b.txt'));

            $item('c.txt')->dragTo($page->locator('#fileLists'), ['targetPosition'=>['x'=>10, 'y'=>280]]);
            $info = $page->locator('#msg .toast[data-tone=info]:has-text("already in this folder")');
            $info->waitFor();
            self::assertTrue($success->isVisible());
            self::assertSame(2, $page->locator('#msg .dismissToast')->count());
            $page->clock()->fastForward(4500);
            $success->waitFor(['state'=>'detached']);
            $info->locator('.dismissToast')->focus();
            $page->clock()->fastForward(9000);
            self::assertTrue($info->isVisible());
            $info->locator('.dismissToast')->press('Enter');
            $info->waitFor(['state'=>'detached']);

            // Explorer and folder rows are interoperable drop surfaces.
            $page->locator('#fileTree [data-path="c.txt"]')->dragTo($item('scratch'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="c.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/scratch/c.txt');
            $item('d.txt')->dragTo($page->locator('#fileTree [data-path="scratch"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="d.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/scratch/d.txt');

            $page->click('#fileTree [aria-label="Toggle target"]');
            $page->waitForSelector('#fileTree [data-path="target/child"]');
            $page->locator('#fileTree [data-path="target"]')->dragTo($page->locator('#fileTree [data-path="target/child"]'));
            $warning = $page->locator('#msg .toast[data-tone=warning]:has-text("cannot be moved into itself")');
            $warning->locator('.dismissToast')->click();
            $warning->waitFor(['state'=>'detached']);
            self::assertGreaterThan(0, $page->locator('#msg .toast[data-tone=success]')->count());
            self::assertDirectoryExists($this->workspace . '/target/child');
            $item('target')->dragTo($item('scratch'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="target"]', ['state'=>'detached']);
            self::assertDirectoryExists($this->workspace . '/scratch/target/child');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
    #[DataProvider('browsers')]
    public function testDragImageBetweenColumnsAndFolderBackground(string $engine): void
    {
        $app = $this->unpack();
        mkdir($this->workspace . '/source');
        mkdir($this->workspace . '/destination');
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/source/logo.png');
        file_put_contents($this->workspace . '/root.txt', 'root');
        file_put_contents($this->workspace . '/synthetic.txt', 'synthetic');
        file_put_contents($this->workspace . '/source/inside.txt', 'inside');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#folderViewButton')->click('#view-columns');
            $page->locator('#fileLists .itemName[title="source"]')->click();
            $page->waitForSelector('.ancestorColumn [title="destination"]');
            $page->locator('#fileLists .itemName[title="logo.png"] img')->dragTo($page->locator('.ancestorColumn [title="destination"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="logo.png"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/destination/logo.png');
            // A file row in the current column is also a drop target for its folder.
            $page->locator('.ancestorColumn [title="root.txt"]')->dragTo($page->locator('#fileLists .itemName[title="inside.txt"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="root.txt"]');
            self::assertSame('root', file_get_contents($this->workspace . '/source/root.txt'));
            // Starting on row padding works as well as starting on the label.
            $page->locator('#fileLists .folderItem[data-id="source/inside.txt"]')->dragTo(
                $page->locator('.ancestorColumn [title="destination"]'), ['sourcePosition'=>['x'=>4, 'y'=>10]]);
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="inside.txt"]', ['state'=>'detached']);
            self::assertSame('inside', file_get_contents($this->workspace . '/destination/inside.txt'));

            // Some browsers expose a Files type for an internal drag; it must not be treated as an upload.
            $page->evaluate(<<<'JS'
() => {
    const transfer = new DataTransfer();
    transfer.items.add(new File(['external'], 'external.txt', {type:'text/plain'}));
    const source = document.querySelector('.ancestorColumn [title="synthetic.txt"]');
    const target = document.querySelector('#fileLists');
    const options = {bubbles:true, cancelable:true, dataTransfer:transfer};
    source.dispatchEvent(new DragEvent('dragstart', options));
    target.dispatchEvent(new DragEvent('dragover', options));
    target.dispatchEvent(new DragEvent('drop', options));
    source.dispatchEvent(new DragEvent('dragend', options));
}
JS);
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="synthetic.txt"]');
            self::assertSame('synthetic', file_get_contents($this->workspace . '/source/synthetic.txt'));
            self::assertFileDoesNotExist($this->workspace . '/source/external.txt');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    #[DataProvider('routingModes')]
    public function testMoveToAnyAncestorAndWorkspaceRoot(string $engine, bool $clean): void
    {
        $app = $this->unpack();
        $deep = $this->workspace . '/outer/middle/deep';
        mkdir($deep . '/childfolder', 0700, true);
        mkdir($deep . '/groupfolder');
        foreach (['ancestor.txt', 'root.txt', 'header.txt', 'up.txt', 'row.txt', 'group1.txt', 'group2.txt'] as $name) file_put_contents($deep . '/' . $name, $name);
        file_put_contents($this->workspace . '/outer/existing.txt', 'existing');
        $site = $clean ? $this->server(['FM_TEST_ROOT'=>$app], router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php')) : $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#folderViewButton')->click('#view-columns');
            $item = fn(string $name) => $page->locator('#fileLists .itemName[title="' . $name . '"]');
            foreach (['outer','middle','deep'] as $name) $item($name)->click();
            $page->waitForSelector('.ancestorHeader[data-directory="/"]');

            $item('ancestor.txt')->dragTo($page->locator('#folderName [data-directory="outer"]'));
            $page->click('.decision:not([inert]) [aria-label="Cancel"]');
            self::assertFileExists($deep . '/ancestor.txt');
            $item('ancestor.txt')->dragTo($page->locator('#folderName [data-directory="outer"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="ancestor.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/outer/ancestor.txt');

            $item('root.txt')->dragTo($page->locator('#folderName [data-directory="/"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="root.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/root.txt');

            $item('header.txt')->dragTo($page->locator('.ancestorHeader[data-directory="outer"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="header.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/outer/header.txt');

            // Dropping on a file row uses the folder represented by its column.
            $item('row.txt')->dragTo($page->locator('.ancestorColumn[data-directory="outer"] [title="existing.txt"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="row.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/outer/row.txt');

            // A column's empty space accepts an entire mixed selection.
            $item('group1.txt')->click();
            $item('group2.txt')->click(['modifiers'=>['Meta']]);
            $item('groupfolder')->click(['modifiers'=>['Meta']]);
            $item('group1.txt')->dragTo($page->locator('.ancestorColumn[data-directory="outer"]'), ['targetPosition'=>['x'=>30, 'y'=>220]]);
            $page->waitForSelector('.decision:not([inert]):has-text("3 selected items")');
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="group2.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/outer/group1.txt');
            self::assertFileExists($this->workspace . '/outer/group2.txt');
            self::assertDirectoryExists($this->workspace . '/outer/groupfolder');

            $item('up.txt')->dragTo($page->locator('#folderUp'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="up.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/outer/middle/up.txt');

            $item('childfolder')->dragTo($page->locator('.ancestorHeader[data-directory="/"]'));
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="childfolder"]', ['state'=>'detached']);
            self::assertDirectoryExists($this->workspace . '/childfolder');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    #[DataProvider('browsers')]
    public function testDraggingScrollsToOffscreenAncestorColumn(string $engine): void
    {
        $this->unpack();
        $deep = $this->workspace . '/one/two/three/four/five/six';
        mkdir($deep . '/folder', 0700, true);
        file_put_contents($deep . '/first.txt', 'first');
        file_put_contents($deep . '/second.txt', 'second');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1000, 700);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#folderViewButton')->click('#view-columns');
            $item = fn(string $name) => $page->locator('#fileLists .itemName[title="' . $name . '"]');
            foreach (['one','two','three','four','five','six'] as $name) $item($name)->click();
            $item('first.txt')->click();
            $item('second.txt')->click(['modifiers'=>['Meta']]);
            $item('folder')->click(['modifiers'=>['Meta']]);
            $page->waitForFunction('() => document.querySelector("#folderBrowser").scrollLeft > 100');
            $page->evaluate(<<<'JS'
() => {
    window.testDragEvents = [];
    for (const type of ['dragstart', 'dragover', 'drop', 'dragend']) document.addEventListener(type, event => {
        window.testDragEvents.push([type, event.target.closest?.('.ancestorColumn')?.dataset.directory ?? event.target.id ?? event.target.className,
            event.dataTransfer?.dropEffect, event.defaultPrevented]);
        if (window.testDragEvents.length > 30) window.testDragEvents.shift();
    }, true);
}
JS);
            $source = $item('first.txt')->boundingBox();
            $box = $page->locator('#folderBrowser')->boundingBox();
            $mouse = $page->mouse();
            $mouse->move($source['x'] + 10, $source['y'] + 10);
            $mouse->down();
            $mouse->move($box['x'] + 8, $box['y'] + 200, ['steps'=>20]);
            $page->waitForFunction('() => document.querySelector("#folderBrowser").scrollLeft < 10');
            self::assertTrue($page->evaluate('!!document.querySelector(".ancestorColumn[data-directory=\"/\"].fileDropTarget")'));
            $mouse->up();
            self::assertTrue($page->evaluate('!!document.querySelector(".decision:not([inert])")'), json_encode($page->evaluate('window.testDragEvents')));
            $page->waitForSelector('.decision:not([inert]):has-text("3 selected items")');
            $page->click('.decision:not([inert]) [aria-label="Move"]');
            $page->waitForSelector('#fileLists .itemName[title="second.txt"]', ['state'=>'detached']);
            self::assertFileExists($this->workspace . '/first.txt');
            self::assertFileExists($this->workspace . '/second.txt');
            self::assertDirectoryExists($this->workspace . '/folder');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

}
