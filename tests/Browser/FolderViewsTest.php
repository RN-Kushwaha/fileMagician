<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

final class FolderViewsTest extends SiteTest
{
    public function testJavascriptModuleAndFileBreadcrumbs(): void
    {
        file_put_contents($this->workspace . '/scratch/module.mjs', 'export const value = 1;');
        file_put_contents($this->workspace . '/scratch/note.txt', 'note');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?open=scratch%2Fmodule.mjs');
            $page->waitForSelector('.editor.ace_editor:visible');
            self::assertSame('ace/mode/javascript', $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).session.getMode().$id'));
            self::assertTrue($page->locator('#folderName [data-directory="scratch"]')->isVisible());
            self::assertFalse($page->locator('#folderTools')->isVisible());
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("export const value = 2;")');
            $page->click('#saveTab');
            $page->waitForSelector('.tab.active:not(.unsaved)');
            self::assertSame('export const value = 2;', file_get_contents($this->workspace . '/scratch/module.mjs'));
            $page->click('#folderName [data-directory="scratch"]');
            $page->waitForSelector('#fileLists .itemName[title="module.mjs"]');
            self::assertSame('code', $page->locator('#fileLists .itemName[title="module.mjs"] .fileIcon')->getAttribute('data-kind'));
            $page->locator('#fileLists .itemName[title="note.txt"]')->dblclick();
            $page->waitForSelector('.tab.active .open[title="scratch/note.txt"]');
            self::assertTrue($page->locator('#folderName [data-directory="scratch"]')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public static function linkModes(): iterable
    {
        yield 'shared-hosting fallback' => [false];
        yield 'clean subfolder' => [true];
    }

    #[DataProvider('linkModes')]
    public function testFileNavigationAndImageTitleBar(bool $clean): void
    {
        $app = $this->unpack($clean ? 'manager/' : '');
        $site = $clean
            ? $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/',
                router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'))
            : $this->server();
        $link = fn(string $path): string => $path === '/' ? $site->url : $site->url . ($clean
            ? 'files/' . implode('/', array_map('rawurlencode', explode('/', $path))) : '?open=' . rawurlencode($path));
        mkdir($this->workspace . '/scratch/notes + drafts');
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/scratch/picture.png');
        file_put_contents($this->workspace . '/scratch/note.txt', 'original');
        file_put_contents($this->workspace . '/scratch/space + 日本語.txt', 'encoded link');
        file_put_contents($this->workspace . '/scratch/clip + draft.mp4', 'Preview menu fixture');
        $this->zip($this->workspace . '/scratch/document.docx', [
            'word/document.xml'=>'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Deep link preview</w:t></w:r></w:p></w:body></w:document>',
        ]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:6000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->addInitScript(<<<'JS'
Object.defineProperty(navigator, 'clipboard', {
    configurable: true,
    value: {writeText: async text => { window.copiedText = text; }}
})
JS);
            $copyPath = static function (string $menu, string $choice) use ($page): string {
                $page->click($menu . ' > button:text-is("Copy ' . $choice . '")');
                return $page->evaluate('window.copiedText');
            };
            $full = fn(string $path): string => realpath($this->workspace . '/' . ltrim($path, '/'));
            $assertPreviewCopy = function (string $path) use ($page, $link, $copyPath, $full): void {
                $page->click('#previewMenuButton')->click('#previewMenu [data-preview-copy="link"]');
                self::assertSame($link($path), $page->evaluate('window.copiedText'));
                $page->click('#previewMenuButton');
                self::assertSame($path, $copyPath('#previewMenu', 'relative path'));
                $page->click('#previewMenuButton');
                self::assertSame($full($path), $copyPath('#previewMenu', 'full path'));
                self::assertSame($link($path), $page->url());
            };
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileLists .itemName[title="scratch"]');
            self::assertFalse($page->locator('#folderMoreButton')->isVisible());
            $page->locator('#fileLists .itemName[title="scratch"]')->click(['button'=>'right']);
            $page->click('#folderContext [aria-label="Copy link"]');
            self::assertSame($link('scratch'), $page->evaluate('window.copiedText'));
            $page->locator('#fileTree [data-path="scratch"]')->click(['button'=>'right']);
            self::assertSame('scratch', $copyPath('#actions', 'relative path'));
            $page->locator('#fileTree [data-path="scratch"]')->click(['button'=>'right']);
            self::assertSame($full('scratch'), $copyPath('#actions', 'full path'));
            $page->click('#folderViewButton')->click('#view-columns');
            $page->locator('#fileLists .itemName[title="scratch"]')->click();
            $encodedFile = $page->locator('#fileLists .itemName[title="space + 日本語.txt"]');
            $encodedFile->click(['button'=>'right']);
            self::assertSame('scratch/space + 日本語.txt', $copyPath('#folderContext', 'relative path'));
            $encodedFile->click(['button'=>'right']);
            self::assertSame($full('scratch/space + 日本語.txt'), $copyPath('#folderContext', 'full path'));
            $encodedFile->click(['button'=>'right']);
            $page->click('#folderContext [aria-label="Copy link"]');
            self::assertSame($link('scratch/space + 日本語.txt'), $page->evaluate('window.copiedText'));
            $page->locator('#fileLists .itemName[title="picture.png"]')->dblclick();
            $page->waitForSelector('.topbar #previewName:has-text("picture.png")');
            self::assertSame($link('scratch/picture.png'), $page->url());
            $page->reload();
            $page->waitForSelector('#imageEditor img');
            $page->waitForSelector('.topbar #previewDetails:has-text("×")');
            self::assertGreaterThan(0, $page->evaluate(<<<'JS'
async () => {
    const image = document.querySelector('#imageEditor img');
    await image.decode();
    return image.naturalWidth;
}
JS));
            self::assertTrue($page->evaluate('document.querySelector(".topbar").offsetHeight <= 42'));
            $page->goBack();
            $page->waitForSelector('#folderAncestors [title="scratch"][aria-current]');
            self::assertSame($link('scratch'), $page->url());
            $page->goForward();
            $page->waitForSelector('.topbar #editImage');
            $page->setViewportSize(390,844);
            $page->waitForSelector('.topbar #downloadImage');
            self::assertTrue($page->evaluate('document.querySelector(".topbar").scrollWidth <= innerWidth'));
            $assertPreviewCopy('scratch/picture.png');
            $page->click('#folderBack');
            $page->locator('#fileLists .itemName[title="note.txt"]')->dblclick();
            $page->waitForSelector('.editor');
            self::assertTrue($page->evaluate('document.querySelector("#folderForward").disabled && document.querySelector("#previewToolbar").hidden'));
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("draft")');
            $page->click('#folderBack');
            $page->waitForSelector('#fileLists [title="note.txt"]');
            $page->click('#folderForward');
            $page->waitForSelector('.editor');
            self::assertSame('draft',$page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            $page->click('#folderUp');
            $page->waitForSelector('#fileLists [title="note.txt"]');
            $page->locator('#fileLists .itemName[title="space + 日本語.txt"]')->dblclick();
            $page->waitForSelector('.editor:visible');
            self::assertSame($link('scratch/space + 日本語.txt'), $page->url());
            // The note in the background tab still has the draft verified above.
            $discarded = false;
            $page->events()->onDialog(static function ($dialog) use (&$discarded): void {
                if (!$discarded && $dialog->type() === 'beforeunload') {
                    $discarded = true;
                    $dialog->accept();
                    return;
                }
                $dialog->dismiss();
                self::fail('Unexpected dialog during folder navigation.');
            });
            $page->reload();
            self::assertTrue($discarded, 'Reload must warn about the unsaved note.');
            $page->waitForSelector('.editor:visible .ace_line:has-text("encoded link")');
            $page->click('#folderBack');
            $page->waitForSelector('#fileLists [title="note.txt"]');
            $page->reload();
            $page->waitForSelector('#fileLists [title="space + 日本語.txt"]');
            $page->click('#folderForward');
            $page->waitForSelector('.editor:visible .ace_line:has-text("encoded link")');
            $page->goto($site->url . '?open=scratch%2Fnote.txt');
            $page->waitForSelector('.editor:visible .ace_line:has-text("original")');
            self::assertSame($link('scratch/note.txt'), $page->url());
            $page->goto($link('scratch/document.docx'));
            $page->waitForSelector('#docViewer:has-text("Deep link preview")');
            self::assertFalse($page->locator('#editImage')->isVisible());
            $assertPreviewCopy('scratch/document.docx');
            $page->click('#folderUp');
            $page->locator('#fileLists .itemName[title="clip + draft.mp4"]')->dblclick();
            $page->waitForSelector('#docViewer .mediaPreviewTrigger');
            $assertPreviewCopy('scratch/clip + draft.mp4');
            $page->click('#folderUp');
            $page->locator('#fileLists .itemName[title="notes + drafts"]')->dblclick();
            $currentFolder = 'scratch/notes + drafts';
            foreach ([$currentFolder, 'scratch', '/'] as $path) {
                $crumb = $page->locator('#folderName [data-directory="' . $path . '"]');
                $crumb->click(['button'=>'right']);
                $page->click('#folderContext [aria-label="Copy link"]');
                self::assertSame($link($path), $page->evaluate('window.copiedText'));
                $crumb->press('Shift+F10');
                self::assertSame($path, $copyPath('#folderContext', 'relative path'));
                $crumb->click(['button'=>'right']);
                self::assertSame($full($path), $copyPath('#folderContext', 'full path'));
                self::assertSame($link($currentFolder), $page->url());
            }
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    public function testBrowseAndManageFiles(): void
    {
        $this->unpack();
        $site = $this->server();
        file_put_contents($this->workspace . '/sample.txt','original');
        file_put_contents($this->workspace . '/.private','hidden');
        mkdir($this->workspace . '/scratch/sub');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:6000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileLists .itemName[title="sample.txt"]');
            $page->waitForSelector('#selectAll svg[aria-hidden="true"]');
            $page->click('#profileButton')->click('#modeSwitch');
            $page->waitForSelector('html[data-mode="dark"] #selectAll svg');
            $page->click('#modeSwitch');
            $page->keyboard()->press('Escape');
            self::assertTrue($page->evaluate('document.querySelector("#uploadDrop").hidden'));
            self::assertTrue($page->evaluate('document.querySelector(".folderItem").offsetHeight <= 32'));
            self::assertSame(0,$page->locator('#fileLists [title=".private"]')->count());
            self::assertFalse($page->locator('#folderHidden')->isVisible());
            $page->click('#sortFilterButton')->click('#folderSortFilter #folderHidden');
            $page->click('#sortFilterButton');
            self::assertFalse($page->locator('#view-grid')->isVisible());
            $page->waitForSelector('#fileLists [title=".private"]');
            $page->click('#folderViewButton')->click('#view-grid')->click('#folderFind');
            self::assertSame('Change view (Grid view)', $page->locator('#folderViewButton')->getAttribute('aria-label'));
            $page->locator('#folderSearch')->fill('sample');
            $page->click('#selectAll');
            self::assertSame(1,$page->locator('#fileLists input:checked')->count());
            self::assertSame('true',$page->locator('#selectAll')->getAttribute('aria-pressed'));
            $page->click('#selectAll');
            self::assertSame(0,$page->locator('#fileLists input:checked')->count());
            $page->click('#selectAll');
            self::assertFalse($page->locator('#duplicateItem')->isVisible());
            $page->click('#folderMoreButton');
            self::assertSame('Duplicate', $page->locator('#folderMore #duplicateItem')->textContent());
            self::assertFalse($page->locator('#extract')->isVisible());
            $page->click('#duplicateItem');
            $page->locator('#entryName')->press('Enter');
            $page->waitForSelector('#fileLists [title="sample-copy.txt"]');
            $page->click('#folderFind')->click('#folderViewButton')->click('#view-list');
            $page->click('#fileLists .itemName[title="sample-copy.txt"]');
            $page->click('#folderMoreButton')->click('#permissions');
            $page->locator('#entryName')->fill('600');
            $page->locator('#entryName')->press('Enter');
            $page->waitForSelector('#msg:has-text("Permissions updated")');
            self::assertSame(0600,fileperms($this->workspace . '/sample-copy.txt') & 0777);
            $page->click('#fileLists .itemName[title="sample-copy.txt"]');
            $page->click('#folderMoreButton')->click('#moveItems');
            $page->locator('#entryName')->fill('scratch');
            $page->locator('#entryName')->press('Enter');
            $page->waitForSelector('#msg:has-text("Moved.")');
            $page->click('#folderViewButton')->click('#view-columns');
            $page->locator('#fileLists .itemName[title="scratch"]')->click();
            $page->waitForSelector('#folderAncestors [title="scratch"][aria-current]');
            $page->evaluate('window.rootColumn = document.querySelector(".ancestorColumn")');
            $page->locator('#fileLists .itemName[title="sub"]')->click();
            $page->waitForSelector('#folderAncestors [title="sub"][aria-current]');
            $page->waitForSelector('#selectAll:disabled svg');
            self::assertSame(2,$page->locator('.ancestorColumn')->count());
            self::assertTrue($page->evaluate('window.rootColumn === document.querySelector(".ancestorColumn")'));
            self::assertSame('none',$page->evaluate('getComputedStyle(document.querySelector("#uploader")).animationName'));
            self::assertTrue($page->evaluate(<<<'JS'
() => {
    const bar = document.querySelector('.topbar');
    return document.querySelector('#newFile').nextElementSibling?.id === 'refreshHandler' &&
        getComputedStyle(document.querySelector('#folderNav')).borderLeftWidth === '0px' &&
        getComputedStyle(document.querySelector('#folderToolbar')).borderRightWidth === '0px' &&
        ['#folderNav','#folderSelection','#folderViews'].every(id => bar.contains(document.querySelector(id))) &&
        bar.getBoundingClientRect().height <= 42;
}
JS));
            $page->click('#folderBack');
            $page->waitForSelector('#fileLists [title="sample-copy.txt"]');
            $page->click('#folderForward');
            $page->waitForSelector('#folderName [data-directory="scratch/sub"]');
            $page->click('#folderUp');
            $page->setViewportSize(390,844);
            $page->waitForSelector('#fileLists [title="sample-copy.txt"]');
            self::assertTrue($page->evaluate('document.querySelector("#right_panel").scrollWidth <= innerWidth'));
            self::assertTrue($page->evaluate('document.querySelector(".topbar").scrollWidth <= innerWidth'));
            $page->waitForSelector('#folderMoreButton svg');
            $page->click('#folderMoreButton');
            $page->waitForSelector('#folderMore #selectAll svg');
            $page->click('#folderViewButton')->click('#view-list');
            $page->waitForSelector('#folderBrowser[data-view=list]');
            $page->locator('#fileLists .itemName[title="sample-copy.txt"]')->dblclick();
            $page->waitForSelector('.editor');
            self::assertTrue($page->evaluate(<<<'JS'
() => {
    const dataTransfer = new DataTransfer();
    dataTransfer.items.add(new File(['uploaded'],'drop.txt',{type:'text/plain'}));
    const target = document.querySelector('.editor');
    const options = {dataTransfer, bubbles:true, cancelable:true, clientX:120, clientY:300};
    target.dispatchEvent(new DragEvent('dragover',options));
    const overlay = document.querySelector('#uploadDrop');
    const shown = !overlay.hidden && overlay.textContent.includes('scratch');
    overlay.dispatchEvent(new DragEvent('drop',options));
    return shown && overlay.hidden;
}
JS));
            $page->waitForSelector('#msg:has-text("Upload complete")');
            self::assertSame('uploaded',file_get_contents($this->workspace . '/scratch/drop.txt'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
