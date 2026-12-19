<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

final class SettingsTest extends SiteTest
{
    public static function workspaceModes(): iterable
    {
        yield 'shared hosting' => [false];
        yield 'local development' => [true];
    }

    #[DataProvider('workspaceModes')]
    public function testWorkspaceSwitchReloadsTheExplorer(bool $local): void
    {
        if (!$local) $this->unpack('manager/');
        $pickerRoot = $local ? $this->home . '/local-home' : $this->root;
        mkdir($pickerRoot . '/blog', 0700, true);
        mkdir($pickerRoot . '/.hidden');
        file_put_contents($pickerRoot . '/blog/story.txt', 'Blog content');
        mkdir($this->home . '/state', 0700);
        if ($local) {
            $site = $this->server([
                'FILEMAGICIAN_ROOT'=>'', 'FILEMAGICIAN_DEV_HOME'=>$pickerRoot,
                'FILEMAGICIAN_DEV_WORKSPACE'=>$this->workspace,
            ], router:realpath(self::PROJECT . '/tools/dev-router.php'));
        } else {
            file_put_contents($this->home . '/state/workspace.txt', $this->workspace);
            $site = $this->server(['FILEMAGICIAN_ROOT'=>''], prefix:'manager/');
        }
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree [data-path="scratch"]');
            $page->click('#settingsHandler');
            $page->click('#settingsDrawer [data-settings=workspace]');
            $page->waitForSelector('#workspaceSettings:not([inert])');
            $page->locator('#workspaceMode')->selectOption('folder');
            $page->click('[data-browse-folders]');
            self::assertSame($local ? 'Home folder' : 'Site document root', $page->locator('[data-folder-location]')->textContent());
            $folder = $page->locator('[data-folder-list] button:has-text("blog")');
            $folder->waitFor();
            $hiddenFolder = $page->locator('[data-folder-list] button:has-text(".hidden")');
            $hiddenToggle = $page->locator('[data-show-hidden-folders]');
            self::assertSame(0, $hiddenFolder->count());
            $hiddenToggle->check();
            $hiddenFolder->waitFor();
            $hiddenToggle->uncheck();
            self::assertSame(0, $hiddenFolder->count());
            self::assertNull($page->evaluate('localStorage.getItem("folderHidden")'));
            $layout = $folder->evaluate(<<<'JS'
                button => {
                    const list = document.querySelector('[data-folder-list]').getBoundingClientRect();
                    const panel = document.querySelector('[data-settings-panel=workspace]').getBoundingClientRect();
                    const label = button.querySelector('span').getBoundingClientRect();
                    return {height:list.height, width:list.width, panelWidth:panel.width,
                        labelInset:label.left - button.getBoundingClientRect().left};
                }
                JS);
            self::assertGreaterThan(250, $layout['height']);
            self::assertGreaterThanOrEqual($layout['panelWidth'] - 24, $layout['width']);
            self::assertLessThan(60, $layout['labelInset']);
            $folder->click();
            $page->click('[data-use-folder]');
            $page->waitForSelector('#fileTree [data-path="story.txt"]');
            self::assertSame($site->url, $page->url());
            self::assertTrue($page->locator('#settingsDrawer')->isHidden());
            $page->click('#settingsHandler');
            $page->click('#settingsDrawer [data-settings=workspace]');
            $page->waitForSelector('#workspaceSettings:not([inert])');
            $page->locator('#workspaceMode')->selectOption($local ? 'home' : 'site');
            $page->click('#workspaceSettings button[type=submit]');
            $page->waitForSelector('#fileTree [data-path="blog"]');
            self::assertSame(0, $page->locator('#fileTree [data-path="scratch"]')->count());
            $page->reload();
            $page->waitForSelector('#fileTree [data-path="blog"]');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    public function testSettingsAndJsonPreview(): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/scratch/data.json', '{"alpha":1,"beta":2}');
        file_put_contents($this->workspace . '/scratch/notes.txt', 'Keep this tab open');
        file_put_contents($this->workspace . '/.hidden.txt', 'Hidden file');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $tools = $page->locator('#settingsDrawer');
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#explorer:visible');
            $page->locator('#sidebarResize')->press('ArrowRight');
            $sidebarWidth = $page->locator('#explorer')->boundingBox()['width'];
            $page->click('#settingsHandler');
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertSame($site->url . '?settings=editor', $page->url());
            self::assertTrue($page->locator('#workspaceFiles')->isVisible());
            self::assertSame(0, $tools->locator('iframe')->count());
            $tools->locator('[data-settings=appearance]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $page->waitForSelector('#settingsDrawerTitle:text-is("Appearance")');
            self::assertSame(0, $tools->locator('#settings h1')->count());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const sidebar = document.querySelector('#settingsDrawerSidebar');
                    return sidebar.querySelector('nav').getBoundingClientRect().top -
                        sidebar.querySelector('h2').getBoundingClientRect().bottom <= 8;
                }
                JS));
            $tools->locator('#appearanceMode')->selectOption('dark');
            $tools->locator('#appearanceSwatches button[data-skin=blue]')->click();
            $tools->locator('#appearanceFolderView')->selectOption('grid');
            $tools->locator('[data-folder-preference=folderHidden]')->check();
            $page->waitForSelector('#fileTree [data-path=".hidden.txt"]');
            $page->keyboard()->press('Escape');
            $tools->waitFor(['state'=>'hidden']);
            $page->click('#sidebarBookmarks');
            $page->waitForSelector('#bookmarkPanel:visible');
            self::assertSame($sidebarWidth, $page->locator('#explorer')->boundingBox()['width']);
            $page->waitForSelector('#folderBrowser[data-view=grid]');
            $page->waitForSelector('html[data-mode=dark][data-skin=blue]');
            $page->click('#settingsHandler');
            $tools->locator('[data-settings=appearance]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertSame('dark', $tools->locator('#appearanceMode')->inputValue());
            self::assertTrue($tools->locator('[data-folder-preference=folderHidden]')->isChecked());
            $tools->locator('[data-folder-preference=folderHidden]')->uncheck();
            self::assertSame(0, $page->locator('#fileTree [data-path=".hidden.txt"]')->count());
            $tools->locator('[data-settings=json]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertSame($site->url . '?settings=json', $page->url());
            $tools->locator('#jsonIndent')->selectOption('4');
            $tools->locator('[data-settings=image]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $tools->locator('[data-pref="image.openTools"]')->uncheck();
            $tools->locator('[data-settings=source]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $tools->locator('[data-pref="source.history"]')->check();
            $tools->locator('[data-settings=shortcuts]')->click();
            self::assertStringContainsString('Save current file', $tools->locator('.shortcutList')->textContent());
            $page->click('#sidebarExplorer');
            $page->waitForSelector('#workspaceFiles:visible');
            $page->click('[data-path="scratch"]')->click('[data-path="scratch/notes.txt"]');
            $page->waitForSelector('.tab.active .open[title="scratch/notes.txt"]');
            $page->click('[data-path="scratch/data.json"]');
            $page->waitForSelector('#livePreview pre');
            self::assertStringContainsString('    "alpha": 1', $page->locator('#livePreview pre')->textContent());
            $page->locator('[aria-label="Filter JSON lines"]')->fill('beta');
            self::assertStringContainsString('"beta"', $page->locator('#livePreview pre')->textContent());
            self::assertStringNotContainsString('"alpha"', $page->locator('#livePreview pre')->textContent());
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("Unsaved draft")');
            $page->waitForSelector('.tab.unsaved');
            $workspaceUrl = $page->url();
            $page->evaluate('window.originalEditor = document.querySelector(".editor:not([hidden])")');
            $page->click('#settingsHandler');
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertTrue($page->locator('.editor:visible')->isVisible());
            $tools->locator('[aria-label="Close settings"]')->click();
            $tools->waitFor(['state'=>'hidden']);
            $server = $page->waitForPopup(fn() => $page->click('#sidebarServer'));
            $server->waitForSelector('#serverReport');
            self::assertSame($site->url . '?route=server', $server->url());
            $server->close();
            $page->waitForSelector('.editor:visible');
            self::assertSame($workspaceUrl, $page->url());
            self::assertSame(2, $page->locator('#filesTab .tab')->count());
            self::assertTrue($page->evaluate('window.originalEditor === document.querySelector(".editor:not([hidden])")'));
            self::assertSame('Unsaved draft', $page->evaluate('ace.edit(window.originalEditor).getValue()'));
            $page->click('#settingsHandler');
            $tools->locator('[data-settings=image]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertFalse($tools->locator('[data-pref="image.openTools"]')->isChecked());
            $tools->locator('[data-settings=source]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertTrue($tools->locator('[data-pref="source.history"]')->isChecked());
            $tools->locator('[aria-label="Close settings"]')->click();
            $tools->waitFor(['state'=>'hidden']);
            $page->setViewportSize(390, 844);
            $page->click('#sidebarMore')->click('#settingsHandler');
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $tools->locator('[data-settings=appearance]')->click();
            $tools->locator('#appearanceMode')->waitFor();
            self::assertTrue($page->evaluate('document.querySelector("#settingsDrawer").scrollWidth <= innerWidth'));
            self::assertSame(['0px', '0px', '0px'], $tools->evaluate(<<<'JS'
drawer => {
    const style = getComputedStyle(drawer);
    return [style.top, style.right, style.bottom];
}
JS));
            $page->keyboard()->press('Escape');
            $tools->waitFor(['state'=>'hidden']);
            self::assertSame('sidebarMore', $page->evaluate('document.activeElement.id'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
