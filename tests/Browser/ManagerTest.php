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
        $site = $this->server(['FILEMAGICIAN_TERMINAL_URL'=>$provider], hosting:true, prefix:'manager/');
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
            $page = $this->page = $browser->newPage();
            $this->monitor($page);
            $page->setViewportSize(390, 844)->goto($site->url);
            $code = $this->home . '/' . $page->locator('code')->textContent();
            self::assertStringStartsWith(realpath($this->home) . '/filemagician-', realpath($code));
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
                    !performance.getEntriesByType('resource').some(resource => new URL(resource.name).pathname.endsWith('/ace.js'))
                JS));
            $page->setViewportSize(1280, 800);
            $page->click('#toggleExplorer');
            Expect::locator($page->locator('#explorer'))->toBeHidden();
            $page->click('#toggleExplorer');
            Expect::locator($page->locator('#explorer'))->toBeVisible();
            $page->locator('#profileButton')->hover();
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

    private function monitor(PageInterface $page): void
    {
        $page->events()->onResponse(function ($response) {
            $path = parse_url($response->url(), PHP_URL_PATH);
            if ($response->status() === 404 && str_ends_with($response->url(), 'id=scratch%2Fexamples%2Fmissing.txt')) return;
            if ($response->status() >= 400 || str_ends_with($path, '.php')) {
                $this->errors[] = $response->status() . ' ' . $path;
            }
        });
        $page->events()->onDialog(function ($dialog) {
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
        Expect::locator($page->locator(':is(#treeNewFile,#treeNewFolder,#treeExpand,#treeCollapse) svg'))->toHaveCount(4);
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
        $this->monitor($editor);
        $editor->waitForSelector('html[data-mode=light][data-skin=green]');
        $editor->waitForSelector('.libraryItem');
        self::assertGreaterThanOrEqual(100, $editor->locator('.libraryItem')->count());
        $editor->locator('#librarySearch')->fill('star');
        $editor->click('[aria-label="Add Star"]');
        Expect::locator($editor->locator('#msg'))->toContainText('Star added');
        $editor->click('#undo');
        $editor->waitForSelector('#redo:not([disabled])');
        $editor->click('#redo');
        self::assertStringContainsString('Star', $editor->locator('#layers')->textContent(), $editor->locator('#msg')->textContent());
        $editor->click('#undo');
        $editor->locator('#librarySearch')->fill('heading');
        $editor->click('[aria-label="Add Heading"]');
        $editor->click('#undo');
        $editor->waitForSelector('#redo:not([disabled])');
        $editor->click('#redo');
        Expect::locator($editor->locator('#layers'))->toContainText('Heading');
        $editor->click('#undo');
        $editor->locator('#librarySearch')->fill('sale badge');
        $editor->click('[aria-label="Add Sale badge"]');
        Expect::locator($editor->locator('#msg'))->toContainText('Sale badge added');
        $editor->click('#undo');
        $editor->waitForSelector('#redo:not([disabled])');
        $editor->click('#redo');
        Expect::locator($editor->locator('#layers'))->toContainText('Sale badge');
        $editor->click('#undo');
        $editor->locator('#librarySearch')->fill('');
        $editor->click('#crop');
        $box = $editor->locator('#canvas canvas')->first()->boundingBox();
        $mouse = $editor->mouse();
        $mouse->move($box['x'] + 8, $box['y'] + 8);
        $mouse->down();
        $mouse->move($box['x'] + $box['width']/2, $box['y'] + $box['height']/2, ['steps'=>6]);
        $mouse->up();
        $hint = Expect::locator($editor->locator('#hint'));
        $hint->toContainText('111 × 14');
        foreach (['undo','rotate','undo','redo'] as $button) {
            $editor->click('#' . $button);
            $hint->toContainText($button === 'undo' ? '230 × 36' : '36 × 230');
        }
        $editor->locator('#filter')->selectOption('Grayscale');
        $editor->locator('#caption')->fill('Test');
        $editor->click('#addText')->click('#saveImage');
        Expect::locator($editor->locator('#msg .toastMessage')->last())->toHaveText('Image saved.');
        self::assertSame([36,230], array_slice(getimagesize($this->folder . '/sample.png'), 0, 2));
        $editor->click('#optimize');
        $editor->locator('#exportFormat')->selectOption('png');
        $editor->locator('#exportWidth')->fill('18');
        Expect::locator($editor->locator('#exportSize'))->toContainText('18 × 115');
        $editor->click('#exportCopy');
        Expect::locator($editor->locator('#msg'))->toContainText('sample-optimized.png');
        self::assertSame([18,115], array_slice(getimagesize($this->folder . '/sample-optimized.png'), 0, 2));
        $this->imageLayers($editor);
        self::assertSame([], $editor->pageErrors());
        $editor->close();
    }

    /** Exercise each lazy bundle and confirm that a real JSON worker reports a syntax error. */
    private function languageBundles(): void
    {
        $page = $this->page;
        self::assertFalse($page->evaluate("performance.getEntriesByType('resource').some(r => r.name.includes('/js/ace-'))"));
        self::assertSame(1, $page->evaluate(<<<'JS'
            () => performance.getEntriesByType('resource').filter(resource => new URL(resource.name).pathname.endsWith('/ace.js')).length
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
        $page->click('#sidebarMore')->click('#consoleButton');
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
