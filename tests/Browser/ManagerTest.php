<?php
declare(strict_types=1);

/**
 * Drive the extracted release in Chromium, Firefox and WebKit. Compare browser behavior
 * with the resulting files on disk.
 */
use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\Page\PageInterface;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

require_once __DIR__ . '/WorkspaceTools.php';

final class ManagerTest extends SiteTest
{
    use WorkspaceTools;

    private PageInterface $page;
    private string $folder;
    private array $errors = [];

    public static function browsers(): iterable
    {
        foreach (['chromium', 'firefox', 'webkit'] as $engine) yield $engine => [$engine];
    }

    #[DataProvider('browsers')]
    public function testSharedHostingWorkflow(string $engine): void
    {
        $this->unpack('manager/');
        $this->folder = $this->root . '/scratch';
        mkdir($this->folder);
        $provider = $this->terminalFixture();
        $site = $this->server(['FM_TERMINAL_URL'=>$provider], hosting:true, prefix:'manager/');
        $env = [];
        if ($engine === 'firefox' && PHP_OS_FAMILY === 'Darwin') {
            $home = $this->home . '/firefox';
            mkdir($home . '/Library/Application Support/Firefox/Profiles', 0700, true);
            // macOS adds deny-delete ACLs when Firefox creates these folders itself.
            mkdir($home . '/Downloads', 0700);
            mkdir($home . '/Documents', 0700);
            $env = ['CFFIXED_USER_HOME'=>$home, 'PLAYWRIGHT_BROWSERS_PATH'=>getenv('PLAYWRIGHT_BROWSERS_PATH')
                ?: getenv('HOME') . '/Library/Caches/ms-playwright'];
        }
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000, env:$env));
        try {
            $browser = $driver->$engine()->launch();
            $page = $this->page = $browser->newContext(['deviceScaleFactor'=>2])->newPage();
            $this->monitor($page);
            $page->setViewportSize(390, 844)->goto($site->url);
            $directory = $page->locator('code.loginPath')->first()->textContent();
            self::assertStringStartsWith(realpath($this->home) . '/filemagician-', $directory);
            $codes = glob($directory . '/setup-code-*.txt');
            self::assertCount(1, $codes);
            [$code] = $codes;
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            $page->locator('#setupCode')->fill(file_get_contents($code));
            self::assertSame('site', $page->locator('#workspaceMode')->inputValue());
            $page->locator('#workspaceMode')->selectOption('folder');
            $page->click('[data-browse-folders]');
            $page->click('[data-folder-list] button:has-text("scratch")');
            $page->click('[data-use-folder]');
            self::assertSame('scratch', $page->locator('#workspaceFolder')->inputValue());
            $page->locator('#workspaceMode')->selectOption('site');
            $this->credentials();
            $page->locator('#confirmPassword')->fill($this->password);
            self::assertSame([], $page->evaluate(<<<'JS'
                () => [...document.querySelectorAll('form input:invalid')].map(input => ({
                    id: input.id,
                    message: input.validationMessage,
                }))
                JS));
            $page->locator('[name=create]')->click();
            $page->waitForSelector('#setupBackupCodes');
            $page->click('[data-backup-download]');
            $page->locator('[data-backup-confirm] input')->check();
            $page->click('[data-backup-continue]');
            $page->waitForSelector('[name=signin], [role=alert]');
            self::assertSame('', $page->evaluate('document.querySelector("[role=alert]")?.textContent ?? ""'));
            clearstatcache();
            self::assertFileDoesNotExist($code);
            file_put_contents($this->folder . '/source.txt', 'initial');
            mkdir($this->folder . '/examples');
            $this->documents();
            foreach (['json' => '{"broken": }', 'sql' => 'SELECT 1', 'php' => '<?php echo 42;'] as $ext => $text) {
                file_put_contents($this->folder . '/examples/example.' . $ext, $text);
            }
            copy(__DIR__ . '/../Fixtures/crop-sample.png', $this->folder . '/sample.png');
            $this->zip($this->folder . '/notes.zip', ['notes.txt'=>'From archive']);
            $page->evaluate("localStorage.setItem('editor.theme', 'old-theme')");
            $this->credentials();
            $page->click('[data-show-password=inputPassword]');
            self::assertSame('text', $page->locator('#inputPassword')->getAttribute('type'));
            $page->click('[data-show-password=inputPassword]');
            self::assertSame('password', $page->locator('#inputPassword')->getAttribute('type'));
            $page->click('[name=signin]');
            $page->waitForSelector('#addFiles');
            self::assertTrue($page->evaluate(<<<'JS'
                () => typeof window.ace === 'undefined' &&
                    !performance.getEntriesByType('resource').some(resource => /\/fm-ace\.[a-f0-9]{16}\.js$/.test(new URL(resource.name).pathname))
                JS));
            $page->setViewportSize(1280, 800);
            $page->click('#toggleExplorer');
            Expect::locator($page->locator('#explorer'))->toBeHidden();
            $page->click('#toggleExplorer');
            Expect::locator($page->locator('#explorer'))->toBeVisible();
            $page->locator('#profileButton')->hover();
            self::assertSame(0, $page->locator('#profileMenu:popover-open')->count());
            $page->click('#profileButton');
            $page->waitForSelector('#profileMenu:popover-open');
            $page->click('#profileButton');
            self::assertSame(0, $page->locator('#profileMenu:popover-open')->count());
            $page->click('#profileButton');
            $page->waitForSelector('#profileMenu:popover-open');
            self::assertSame(self::EMAIL, $page->locator('.profileIdentity strong')->textContent());
            $page->locator('#profileMenu #modeSwitch')->hover();
            $page->click('#modeSwitch')->click('#swatches [data-skin=green]');
            Expect::locator($page->locator('html[data-mode=dark][data-skin=green]'))->toBeVisible();
            self::assertSame(7,$page->evaluate("new Set([...document.querySelectorAll('#swatches button')].map(b => getComputedStyle(b).backgroundColor)).size"));
            $page->click('#modeSwitch');
            $page->locator('#modeSwitch')->press('Escape');
            $page->waitForSelector('#profileMenu', ['state'=>'hidden']);
            self::assertTrue($page->evaluate('document.activeElement.id === "profileButton"'));
            $this->overlayTransitions();
            $this->treeActions();
            $this->editorActions();
            $this->uploadAndEditImage();
            $this->languageBundles();
            $this->workspaceTools($provider);
            $this->phoneAndLogout();
            self::assertSame([], $page->pageErrors());
            self::assertSame([], $this->errors);
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    private function credentials(): void
    {
        $this->page->locator('#inputEmail')->fill(self::EMAIL);
        $this->page->locator('#inputPassword')->fill($this->password);
    }

    private function overlayTransitions(): void
    {
        $page = $this->page;
        $page->emulateMedia(['reducedMotion'=>'no-preference']);
        $page->locator('#profileButton')->press('Enter');
        self::assertTrue($page->evaluate('document.activeElement.id === "modeSwitch"'));
        self::assertSame([false, 'block', 'none', true], $page->evaluate(<<<'JS'
            () => {
                const menu = document.querySelector('#profileMenu');
                menu.hidePopover();
                const style = getComputedStyle(menu);
                return [menu.matches(':popover-open'), style.display, style.pointerEvents,
                    menu.getAnimations().some(animation => animation.animationName === 'overlay-out')];
            }
            JS));
        $page->locator('#profileMenu')->waitFor(['state'=>'hidden']);

        $page->emulateMedia(['reducedMotion'=>'reduce']);
        $page->locator('#profileButton')->press('Enter');
        $page->keyboard()->press('Escape');
        self::assertTrue($page->evaluate('!document.querySelector("#profileMenu").matches(":popover-open") && document.activeElement.id === "profileButton"'));
        $page->emulateMedia(['reducedMotion'=>'no-preference']);
    }

    private function monitor(PageInterface $page, bool $allowDraftDiscard = false): void
    {
        $page->events()->onResponse(function ($response) {
            $path = parse_url($response->url(), PHP_URL_PATH);
            if ($response->status() === 404 && str_ends_with($response->url(), 'id=scratch%2Fexamples%2Fmissing.txt')) return;
            if ($response->status() >= 400 || str_ends_with($path, '.php')) {
                $this->errors[] = $response->status() . ' ' . $path;
            }
        });
        $page->events()->onDialog(function ($dialog) use ($allowDraftDiscard) {
            if ($allowDraftDiscard && $dialog->type() === 'beforeunload') {
                $dialog->accept();
                return;
            }
            $this->errors[] = 'Unexpected native dialog';
            $dialog->dismiss();
        });
    }

    private function action(string $target, string $label, bool $keyboard = false): void
    {
        $item = $this->page->locator('#actions:popover-open [aria-label="' . $label . '"]');
        if ($keyboard) {
            $this->page->locator('#fileTree [aria-label="Actions for ' . $target . '"]')->press('Enter');
            Expect::locator($item)->toBeVisible();
            $item->press('Enter');
        } else {
            $this->page->click('#fileTree .entry-name[aria-label="' . $target . '"]', ['button'=>'right']);
            $item->click();
        }
    }

    private function nameEntry(string $target, string $action, string $name): void
    {
        $this->action($target, $action, true);
        $this->page->locator('#entryName')->fill($name);
        $this->page->locator('#entryName')->press('Enter');
        $this->page->waitForSelector('[data-path="scratch/' . $name . '"]');
    }

    private function treeActions(): void
    {
        $page = $this->page;
        $page->click('[aria-label="Actions for scratch"]');
        $page->waitForSelector('#actions:popover-open');
        self::assertTrue($page->evaluate(<<<'JS'
() => {
    const icons = [...document.querySelectorAll('#actions button > svg')];
    return icons.length > 1 && new Set(icons.map(icon => icon.getBoundingClientRect().left)).size === 1;
}
JS));
        $page->keyboard()->press('Escape');
        $page->click('[data-path="scratch"]');
        Expect::locator($page->locator('#fileLists'))->toContainText('source.txt');
        Expect::locator($page->locator('[data-path="scratch/source.txt"] svg[data-kind="text"]'))->toBeVisible();
        Expect::locator($page->locator('[data-path="scratch/sample.png"] svg[data-kind="image"]'))->toBeVisible();
        Expect::locator($page->locator('[data-path="scratch/notes.zip"] svg[data-kind="archive"]'))->toBeVisible();
        Expect::locator($page->locator(':is(#treeExpand,#treeCollapse) svg'))->toHaveCount(2);
        $page->click('#fileLists .itemName[title="notes.zip"]');
        $page->click('#folderMoreButton')->click('#extract');
        Expect::locator($page->locator('#fileLists'))->toContainText('notes.txt');
        self::assertSame('From archive', file_get_contents($this->folder . '/notes.txt'));
        $page->click('#fileLists .itemName[title="notes.txt"]');
        $page->click('#folderMoreButton')->click('#compress');
        $page->locator('#entryName')->press('Enter');
        Expect::locator($page->locator('#fileLists'))->toContainText('archive.zip');
        $archive = new ZipArchive();
        self::assertTrue($archive->open($this->folder . '/archive.zip'));
        self::assertSame('From archive', $archive->getFromName('notes.txt'));
        $archive->close();
        $this->nameEntry('scratch', 'New file', 'draft.txt');
        $this->nameEntry('draft.txt', 'Rename', 'created.txt');
        self::assertFileDoesNotExist($this->folder . '/draft.txt');
        $this->nameEntry('scratch', 'New folder', 'nested');
        $this->action('source.txt', 'Copy');
        $this->action('nested', 'Paste');
        $page->waitForSelector('[data-path="scratch/nested/source.txt"]');
        self::assertSame('initial', file_get_contents($this->folder . '/nested/source.txt'));
        $page->locator('[data-path="scratch/created.txt"]')->dragTo($page->locator('[data-path="scratch/nested"]'));
        $page->click('.decision:not([inert]) [aria-label="Move"]');
        $page->waitForSelector('[data-path="scratch/nested/created.txt"]');
        self::assertFileDoesNotExist($this->folder . '/created.txt');
        $this->action('created.txt', 'Cut');
        $this->action('scratch', 'Paste');
        Expect::locator($page->locator('#fileLists'))->toContainText('created.txt');
        self::assertFileExists($this->folder . '/created.txt');
        self::assertFileDoesNotExist($this->folder . '/nested/created.txt');
        $this->action('nested', 'Delete');
        $page->click('.decision button:first-of-type');
        self::assertDirectoryExists($this->folder . '/nested');
        $this->action('nested', 'Delete');
        $page->click('.decision:not([inert]) .danger');
        Expect::locator($page->locator('[data-path="scratch/nested"]'))->toHaveCount(0);
        self::assertDirectoryDoesNotExist($this->folder . '/nested');
    }

    private function save(string $text, string $name): void
    {
        $page = $this->page;
        $keyboard = $page->keyboard();
        $keyboard->press('ControlOrMeta+a');
        if ($text === '') $keyboard->press('Backspace');
        else $keyboard->insertText($text);
        $page->waitForSelector('.tab.active.unsaved');
        $keyboard->press('ControlOrMeta+s');
        $page->waitForSelector('.tab.active:not(.unsaved)');
        Expect::locator($page->locator('#msg .toastMessage')->last())->toHaveText('File saved.');
        self::assertSame($text, file_get_contents($this->folder . '/' . $name));
    }

    private function editorActions(): void
    {
        $page = $this->page;
        $page->click('[data-path="scratch/source.txt"]');
        $page->waitForSelector('.editor.ace-eclipse:visible');
        $page->click('#profileButton')->click('#modeSwitch');
        $page->waitForSelector('.editor.ace-monokai:visible');
        $page->click('#modeSwitch');
        $page->waitForSelector('.editor.ace-eclipse:visible');
        $page->keyboard()->press('Escape');
        $page->click('.editor:visible');
        $page->keyboard()->insertText('pending changes');
        $this->nameEntry('source.txt', 'Rename', 'moved.txt');
        Expect::locator($page->locator('.tab.active .open'))->toHaveText('moved.txt');
        Expect::locator($page->locator('.editor:visible'))->toContainText('pending changes');
        $page->click('.editor:visible');
        $this->save('renamed', 'moved.txt');
        self::assertFileDoesNotExist($this->folder . '/source.txt');
        $this->nameEntry('moved.txt', 'Rename', 'source.txt');
        $page->click('.editor:visible');
        $this->save('', 'source.txt');
        $page->click('#new-tab');
        $this->save('first', 'new_file_1.txt');
        $this->save('second 🌍', 'new_file_1.txt');
        $this->save('', 'new_file_1.txt');
        $page->click('#settingsHandler');
        $page->locator('#settingsDrawer')->locator('#settings[data-ready=true]')->waitFor();
        $page->locator('#settingsDrawer')->locator('#theme')->selectOption('monokai');
        $page->locator('#settingsDrawer')->locator('#wrap_text')->check();
        $page->click('#sidebarExplorer');
        $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
        $page->click('[data-path="scratch/new_file_1.txt"]');
        $page->waitForSelector('.editor.ace-monokai:visible');
        self::assertSame(0, $page->locator('#profileMenu [data-profile-view], #profileMenu a[href*="server"], #activity')->count());
        self::assertStringContainsString('server', $page->locator('#sidebarServer')->getAttribute('href'));
        $page->locator('#searchString')->fill('source');
        Expect::locator($page->locator('#fileTree [data-path="scratch/source.txt"] mark'))->toHaveText('source.txt');
        $page->locator('#searchString')->fill('');
    }

    private function uploadAndEditImage(): void
    {
        $page = $this->page;
        $page->click('[data-path="scratch"]');
        $page->waitForSelector('#uploader:not([hidden]) #fileLists:not([aria-busy])');
        foreach (['one','two'] as $name) file_put_contents($this->home . "/$name.txt", $name);
        $page->locator('#upload')->setInputFiles([$this->home . '/one.txt', $this->home . '/two.txt']);
        Expect::locator($page->locator('#fileLists'))->toContainText('two.txt');
        self::assertSame('one', file_get_contents($this->folder . '/one.txt'));
        $page->click('[data-path="scratch/sample.png"]');
        $page->waitForSelector('#imageEditor img');
        $editor = $page->waitForPopup(fn() => $page->click('#editImage'));
        $this->monitor($editor, allowDraftDiscard: true);
        $editor->waitForSelector('html[data-mode=light][data-skin=green]');
        $editor->waitForSelector('.libraryItem');
        self::assertSame(0, $editor->locator('[data-library="all"], .libraryLabel')->count());
        self::assertSame('true', $editor->locator('[data-library="shapes"]')->getAttribute('aria-pressed'));
        Expect::locator($editor->locator('#libraryResults [data-shape]'))->toHaveCount(5);
        Expect::locator($editor->locator('#libraryResults [aria-label="Add Triangle"]'))->toHaveCount(1);
        Expect::locator($editor->locator('#tools .libraryHeader > #libraryAdd'))->toBeVisible();
        self::assertSame(['shapes','icons','text','components'], $editor->locator('.libraryTabs')->evaluate(
            'nav => [...nav.querySelectorAll("button")].map(button => button.dataset.library)'
        ));
        self::assertTrue($editor->locator('.libraryItem')->first()->evaluate(<<<'JS'
button => {
    const style = getComputedStyle(button);
    return style.borderTopWidth === '0px'
        && (style.backgroundColor === 'rgba(0, 0, 0, 0)' || style.backgroundColor === 'transparent')
        && button.textContent.trim() === ''
        && getComputedStyle(button.parentElement).gridTemplateColumns.split(' ').length >= 5;
}
JS));
        $sidebar = $editor->locator('#tools');
        $columns = fn() => $editor->locator('#libraryResults')->evaluate(
            'grid => getComputedStyle(grid).gridTemplateColumns.split(" ").length'
        );
        $sidebar->evaluate('sidebar => sidebar.style.setProperty("--sidebar-width","240px")');
        foreach (['shapes','icons'] as $tab) {
            $editor->click('[data-library="' . $tab . '"]');
            self::assertContains($columns(), [5,6]);
        }
        $sidebar->evaluate('sidebar => sidebar.style.removeProperty("--sidebar-width")');
        $editor->click('[data-library="shapes"]');
        $width = $sidebar->boundingBox()['width'];
        $editor->locator('#sidebarResize')->press('ArrowRight');
        self::assertSame($width + 20, $sidebar->boundingBox()['width']);
        self::assertSame((string)($width + 20), $editor->evaluate('localStorage.getItem("fileMagician.sidebarWidth")'));
        $editor->locator('#sidebarResize')->press('ArrowLeft');
        self::assertSame($width, $sidebar->boundingBox()['width']);
        self::assertTrue($editor->evaluate(<<<'JS'
() => {
    const tools = document.querySelector('#tools').getBoundingClientRect();
    const grid = document.querySelector('#libraryResults');
    const canvas = document.querySelector('#canvasArea').getBoundingClientRect();
    const status = document.querySelector('#metadata').getBoundingClientRect();
    return tools.left === 0 && tools.right <= canvas.left && canvas.bottom <= status.top
        && grid.clientHeight > tools.height * .6
        && grid.getBoundingClientRect().bottom <= tools.bottom && tools.bottom - grid.getBoundingClientRect().bottom < 24
        && canvas.right <= document.querySelector('#inspector').getBoundingClientRect().left
        && !!document.querySelector('#inspector #layers')
        && !document.querySelector('#tools h2') && document.querySelector('.footerBrand img').naturalWidth > 0;
}
JS));
        self::assertGreaterThanOrEqual(80, $editor->locator('.libraryItem')->count());
        $editor->locator('#libraryFamily')->selectOption('Arrows');
        Expect::locator($editor->locator('.libraryItem'))->toHaveCount(31);
        $editor->locator('#libraryFamily')->selectOption('');
        $editor->locator('#librarySearch')->fill('bar chart');
        Expect::locator($editor->locator('.libraryGroup h4'))->toHaveText('Components');
        Expect::locator($editor->locator('[aria-label="Add Bar chart"]'))->toBeVisible();
        $editor->locator('#librarySearch')->fill('circle plus');
        $editor->click('[aria-label="Add Circle Plus"]');
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(2);
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Circle Plus');
        Expect::locator($editor->locator('#layerPropertiesTitle'))->toHaveText('Circle Plus');
        Expect::locator($editor->locator('#layerCount'))->toHaveText('2');
        Expect::locator($editor->locator('#layerText'))->toBeHidden();
        $editor->locator('#layerX')->fill('24');
        $editor->locator('#layerX')->press('Tab');
        $editor->click('#undo');
        $editor->click('#layers button[aria-label="Circle Plus"]');
        self::assertNotSame('24', $editor->locator('#layerX')->inputValue());
        self::assertTrue($editor->locator('#canvas .upper-canvas')->evaluate(<<<'JS'
canvas => devicePixelRatio === 2 && canvas.width === canvas.clientWidth * 2
    && canvas.height === canvas.clientHeight * 2
JS));
        Expect::locator($editor->locator('#ungroup'))->toBeVisible();
        Expect::locator($editor->locator('#filter'))->toBeHidden();
        $editor->click('#undo');
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(1);
        $editor->locator('#librarySearch')->fill('star');
        $editor->click('[aria-label="Add Star"]');
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Star');
        $editor->click('#settingsHandler');
        $editor->waitForSelector('#settingsDrawer #settings[data-ready=true]');
        $editor->click('#settingsDrawer [data-close]');
        $editor->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
        Expect::locator($editor->locator('#layers'))->toContainText('Star');
        $editor->click('#undo');
        $editor->waitForSelector('#redo:not([disabled])');
        $editor->click('#redo');
        self::assertStringContainsString('Star', $editor->locator('#layers')->textContent(), $editor->locator('#msg')->textContent());
        $editor->click('#undo');
        $editor->click('[data-library="text"]');
        $editor->locator('#librarySearch')->fill('heading');
        $editor->click('[aria-label="Add Heading"]');
        $editor->click('#undo');
        $editor->waitForSelector('#redo:not([disabled])');
        $editor->click('#redo');
        Expect::locator($editor->locator('#layers'))->toContainText('Heading');
        $editor->click('#undo');
        $editor->locator('#librarySearch')->fill('');
        $editor->click('[data-library="components"]');
        $editor->locator('#libraryFamily')->selectOption('Typography');
        Expect::locator($editor->locator('.libraryItem'))->toHaveCount(8);
        $editor->click('[aria-label="Add Editorial headline"]');
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Editorial headline');
        $editor->click('#undo');
        $editor->click('[data-library="components"]');
        $editor->locator('#librarySearch')->fill('');
        self::assertSame(3, $columns());
        $sidebar->evaluate('sidebar => sidebar.style.setProperty("--sidebar-width","240px")');
        self::assertSame(2, $columns());
        self::assertTrue($editor->locator('#libraryResults')->evaluate(<<<'JS'
grid => {
    const items = [...grid.querySelectorAll(':scope > .libraryItem')];
    const previews = items.map(item => item.querySelector('.libraryPreview').getBoundingClientRect());
    return items.length > 16 && previews.every((preview, index) => {
        const button = items[index].getBoundingClientRect();
        return preview.height > 0 && preview.top >= button.top && preview.bottom <= button.bottom
            && (index < 2 || previews[index - 2].bottom <= preview.top);
    });
}
JS));
        $sidebar->evaluate('sidebar => sidebar.style.removeProperty("--sidebar-width")');
        $resize = $editor->locator('#sidebarResize');
        for ($step = 0; $step < 5; $step++) $resize->press('ArrowRight');
        self::assertSame(4, $columns());
        for ($step = 0; $step < 5; $step++) $resize->press('ArrowLeft');
        self::assertTrue($editor->locator('[aria-label="Add Info callout"] .libraryPreview span')->evaluate(
            'label => getComputedStyle(label).textOverflow !== "ellipsis" && label.scrollWidth <= label.clientWidth'
        ));
        $editor->locator('#libraryFamily')->selectOption('Web UI');
        Expect::locator($editor->locator('[aria-label="Add Pricing card"]'))->toBeVisible();
        $editor->locator('#libraryFamily')->selectOption('Reports');
        Expect::locator($editor->locator('.libraryItem'))->toHaveCount(4);
        $editor->click('[aria-label="Add Bar chart"]');
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Bar chart');
        $editor->click('#ungroup');
        Expect::locator($editor->locator('#layers'))->toContainText('Fourth bar');
        $editor->click('#undo');
        $editor->click('#undo');
        $editor->locator('#libraryFamily')->selectOption('');
        $editor->locator('#librarySearch')->fill('sale badge');
        $layers = $editor->locator('#layers > div');
        $beforeGroup = $layers->count();
        $editor->click('[aria-label="Add Sale badge"]');
        Expect::locator($layers)->toHaveCount($beforeGroup + 1);
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Sale badge');
        $editor->click('#undo');
        $editor->waitForSelector('#redo:not([disabled])');
        $editor->click('#redo');
        Expect::locator($editor->locator('#layers'))->toContainText('Sale badge');
        $editor->click('#layers button[aria-label="Sale badge"]')->click('#ungroup');
        Expect::locator($layers)->toHaveCount($beforeGroup + 2);
        Expect::locator($editor->locator('#layers'))->toContainText('Sale badge text');
        $editor->click('#undo');
        Expect::locator($layers)->toHaveCount($beforeGroup + 1);
        $editor->click('#undo');
        $editor->locator('#librarySearch')->fill('');
        $editor->click('[data-inspector="tools"]')->click('#crop');
        $box = $editor->locator('#canvas canvas')->first()->boundingBox();
        $mouse = $editor->mouse();
        $mouse->move($box['x'] + 8, $box['y'] + 8);
        $mouse->down();
        $mouse->move($box['x'] + $box['width']/2, $box['y'] + $box['height']/2, ['steps'=>6]);
        $mouse->up();
        $editor->keyboard()->press('Enter');
        $hint = Expect::locator($editor->locator('#metadata #details'));
        $hint->toContainText('111 × 14');
        foreach (['undo','rotate','undo','redo'] as $button) {
            if ($button === 'rotate') $editor->click('[data-inspector="size"]');
            $editor->click('#' . $button);
            $hint->toContainText($button === 'undo' ? '230 × 36' : '36 × 230');
        }
        $editor->click('[data-inspector="size"]');
        Expect::locator($editor->locator('#canvasDimensions'))->toHaveText('36 × 230 px');
        $editor->click('[data-inspector="grade"]');
        $editor->locator('#filter')->selectOption('Grayscale');
        $editor->click('[data-library="text"]');
        $editor->click('#libraryAdd');
        self::assertSame('caption', $editor->evaluate('document.activeElement.id'));
        $editor->locator('#caption')->fill('Test');
        $editor->click('#addText')->click('#saveImage');
        Expect::locator($editor->locator('#msg .toastMessage')->last())->toHaveText('Image saved.');
        self::assertSame([36,230], array_slice(getimagesize($this->folder . '/sample.png'), 0, 2));
        $editor->click('[data-inspector="export"]')->click('#optimize');
        $editor->locator('#exportFormat')->selectOption('png');
        $editor->locator('#exportWidth')->fill('18');
        Expect::locator($editor->locator('#exportSize'))->toContainText('18 × 115');
        $editor->click('#exportCopy');
        Expect::locator($editor->locator('#msg'))->toContainText('sample-optimized.png');
        self::assertSame([18,115], array_slice(getimagesize($this->folder . '/sample-optimized.png'), 0, 2));
        $this->imageLayers($editor);
        $editor->setViewportSize(1280,800);
        $editor->click('[data-library="icons"]');
        self::assertGreaterThanOrEqual(100, $editor->locator('.libraryItem')->count());
        self::assertTrue($editor->locator('#libraryResults')->evaluate('grid => grid.scrollHeight > grid.clientHeight'));
        $icon = $this->home . '/Project mark.png';
        copy($this->folder . '/sample.png', $icon);
        $editor->locator('#libraryIconFile')->setInputFiles([$icon]);
        Expect::locator($editor->locator('[aria-label="Add Project mark"]'))->toBeVisible();
        $vector = $this->home . '/Vector mark.svg';
        file_put_contents($vector, <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" width="40" height="36">
  <path fill="#345678" fill-rule="evenodd" d="M 1 1 H 19 V 19 H 1 Z M 5 5 H 15 V 15 H 5 Z"/>
  <rect x="23" y="1" width="15" height="18" fill="#228855"/>
  <text x="1" y="32" font-size="9" font-weight="700">Mark</text>
</svg>
SVG);
        $editor->locator('#libraryIconFile')->setInputFiles([$vector]);
        Expect::locator($editor->locator('#msg .toastMessage')->last())->toHaveText('Icon added to your library.');
        Expect::locator($editor->locator('[aria-label="Add Vector mark"]'))->toBeVisible();
        $single = $this->home . '/Single dot.svg';
        file_put_contents($single, '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" stroke="#123456"><circle cx="10" cy="10" r="8"/></svg>');
        $editor->locator('#libraryIconFile')->setInputFiles([$single]);
        Expect::locator($editor->locator('[aria-label="Add Single dot"]'))->toBeVisible();
        $editor->reload();
        $editor->locator('#librarySearch')->fill('project mark');
        Expect::locator($editor->locator('.libraryGroup h4'))->toHaveText('Custom icons');
        $editor->click('[aria-label="Add Project mark"]');
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Project mark');
        $editor->locator('[aria-label="Add Project mark"]')->hover();
        $editor->click('[aria-label="Remove Project mark from library"]');
        Expect::locator($editor->locator('[aria-label="Add Project mark"]'))->toHaveCount(0);
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Project mark');
        $secondImage = $editor->evaluate(<<<'JS'
() => {
    const url = new URL(location.href);
    url.searchParams.set('image','scratch/sample-optimized.png');
    return url.href;
}
JS);
        $editor->goto($secondImage);
        $editor->locator('#librarySearch')->fill('vector mark');
        $editor->click('[aria-label="Add Vector mark"]');
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Vector mark');
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(2);
        $editor->locator('#librarySearch')->fill('single dot');
        $editor->click('[aria-label="Add Single dot"]');
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Single dot');
        $editor->click('[data-inspector="export"]')->click('#saveProject');
        Expect::locator($editor->locator('#msg'))->toContainText('sample-optimized.fm.json');
        $project = json_decode(file_get_contents($this->folder . '/sample-optimized.fm.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['Image','Group','Group'], array_column($project['layers'], 'type'));
        self::assertSame(['Path','Rect','IText'], array_column($project['layers'][1]['objects'], 'type'));
        self::assertSame('evenodd', $project['layers'][1]['objects'][0]['fillRule']);
        self::assertSame(['Circle'], array_column($project['layers'][2]['objects'], 'type'));
        $editor->click('[data-inspector="properties"]')->click('#ungroup');
        Expect::locator($editor->locator('#layers button[aria-label="SVG circle"]'))->toBeVisible();
        $editor->click('#undo');
        Expect::locator($editor->locator('#layers'))->toContainText('Single dot');
        $editor->click('#layers button[aria-label="Vector mark"]')->click('#ungroup');
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(5);
        copy($this->folder . '/sample.png', $this->folder . '/preset-target.png');
        $target = $editor->context()->newPage();
        $this->monitor($target);
        $target->goto(str_replace('sample-optimized.png','preset-target.png',$secondImage));
        $target->waitForSelector('#tools:not([disabled])');
        $editor->click('#layers button[aria-label$=" · Mark"]')->click('#saveTextPreset');
        $editor->locator('#libraryPresetName')->fill('Studio caption');
        $editor->click('#libraryPresetForm button[type="submit"]');
        Expect::locator($editor->locator('[aria-label="Add Studio caption"]'))->toBeVisible();
        $editor->click('#layers button[aria-label="SVG rect"]');
        $primary = $editor->evaluate('/Mac|iPhone|iPad/.test(navigator.platform) ? "Meta" : "Control"');
        $editor->click('#layers button[aria-label="Single dot"]', ['modifiers'=>[$primary]]);
        $editor->click('#saveComponentPreset');
        $editor->locator('#libraryPresetName')->fill('Studio artwork');
        $editor->click('#libraryPresetForm button[type="submit"]');
        Expect::locator($editor->locator('[aria-label="Add Studio artwork"]'))->toBeVisible();
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(5);
        self::assertSame([], $editor->pageErrors());
        $editor->close();
        $editor = $target;
        $editor->click('[data-library="text"]');
        $editor->locator('#librarySearch')->fill('studio caption');
        $editor->click('[aria-label="Add Studio caption"]');
        Expect::locator($editor->locator('#layerText'))->toHaveValue('Your text here');
        $editor->locator('#layerText')->fill('Edited after reuse');
        $editor->locator('#layerText')->press('Tab');
        $editor->locator('#librarySearch')->fill('studio artwork');
        $editor->click('[aria-label="Add Studio artwork"]');
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('Studio artwork');
        $editor->click('[data-inspector="export"]')->click('#saveProject');
        Expect::locator($editor->locator('#msg'))->toContainText('preset-target.fm.json');
        $reused = json_decode(file_get_contents($this->folder . '/preset-target.fm.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['Image','IText','Group'], array_column($reused['layers'], 'type'));
        self::assertSame('Edited after reuse', $reused['layers'][1]['text']);
        self::assertSame(700, $reused['layers'][1]['fontWeight']);
        self::assertSame(['Rect','Group'], array_column($reused['layers'][2]['objects'], 'type'));
        self::assertSame(['Circle'], array_column($reused['layers'][2]['objects'][1]['objects'], 'type'));
        $editor->click('[data-inspector="properties"]')->click('#ungroup');
        Expect::locator($editor->locator('#layers button[aria-label="SVG rect"]'))->toBeVisible();
        Expect::locator($editor->locator('#layers button[aria-label="Single dot"]'))->toBeVisible();
        self::assertSame([], $editor->pageErrors());
        $editor->close();
    }

    /** Exercise each lazy bundle and confirm that a real JSON worker reports a syntax error. */
    private function languageBundles(): void
    {
        $page = $this->page;
        self::assertSame([], $page->evaluate(<<<'JS'
            () => performance.getEntriesByType('resource').map(resource => new URL(resource.name).pathname)
                .filter(path => /\/fm-ace-(web|code|php)\.[a-f0-9]{16}\.js$/.test(path))
            JS));
        self::assertSame(1, $page->evaluate(<<<'JS'
            () => performance.getEntriesByType('resource').filter(resource => /\/fm-ace\.[a-f0-9]{16}\.js$/.test(new URL(resource.name).pathname)).length
            JS));
        $page->click('[data-path="scratch/examples"]');
        foreach (['json','sql','php'] as $mode) {
            $page->click('[data-path="scratch/examples/example.' . $mode . '"]');
            Expect::locator($page->locator('.tab.active .open'))->toHaveText('example.' . $mode);
            $page->waitForFunction(<<<'JS'
mode => {
    const editor = ace.edit(document.querySelector('.editor:not([hidden])'));
    return editor.session.getMode().$id === 'ace/mode/' + mode;
}
JS, $mode);
            if ($mode === 'json') {
                $page->waitForSelector('.editor:visible .ace_error');
            } else {
                self::assertTrue($page->evaluate("mode => !!ace.require('ace/snippets/' + mode)", $mode));
            }
        }
        // Once all groups are loaded, every advertised mode and snippet must be registered.
        $modes = ['text', 'javascript', 'typescript', 'json', 'html', 'css', 'scss', 'sass', 'less',
            'xml', 'markdown', 'razor', 'twig', 'c_cpp', 'java', 'python', 'ruby', 'perl', 'sh',
            'apache_conf', 'sql', 'pgsql', 'yaml', 'csv', 'php'];
        self::assertSame([], $page->evaluate(<<<'JS'
modes => modes.filter(name => {
    const Mode = ace.require('ace/mode/' + name)?.Mode;
    if (!Mode) return true;
    const mode = new Mode();
    return mode.$id !== 'ace/mode/' + name || (mode.snippetFileId && !ace.require(mode.snippetFileId));
})
JS, $modes));
        $page->keyboard()->press('ControlOrMeta+f');
        $page->waitForSelector('.ace_search:visible');
        $page->keyboard()->press('Escape');
        $page->click('.editor:visible');
        $page->keyboard()->press('ControlOrMeta+Comma');
        Expect::locator($page->locator('#settingsDrawer')->locator('#settings'))->toBeVisible();
        $page->click('#sidebarExplorer');
    }

    private function phoneAndLogout(): void
    {
        $page = $this->page;
        $page->setViewportSize(390, 750);
        $tree = Expect::locator($page->locator('#fileTree'));
        $tree->toBeHidden();
        $page->click('#toggleExplorer');
        Expect::locator($page->locator('[aria-label="Actions for scratch"]'))->toBeInViewport();
        $page->click('[data-path="scratch"]');
        $tree->toBeHidden();
        Expect::locator($page->locator('#addFiles'))->toBeInViewport();
        $page->click('#toggleExplorer');
        $page->click('#consoleButton');
        $page->waitForSelector('.xterm');
        Expect::locator($page->locator('#transcript'))->toContainText('Workspace');
        self::assertTrue($page->evaluate("document.querySelector('#console').scrollWidth <= innerWidth"));
        $page->click('#closeConsole');
        $page->click('#toggleExplorer');
        $page->locator('#searchString')->fill('source');
        Expect::locator($page->locator('#fileTree mark'))->toBeInViewport();
        $page->click('[data-path="scratch/source.txt"]');
        $page->waitForSelector('.editor:visible');
        $tree->toBeHidden();
        $page->click('#profileButton')->click('#logoutForm button');
        $page->waitForSelector('#inputEmail');
        self::assertStringEndsWith('?route=login', $page->url());
    }
}
