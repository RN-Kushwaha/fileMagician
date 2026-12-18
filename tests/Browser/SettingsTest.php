<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class SettingsTest extends SiteTest
{
    public function testSettingsAndJsonPreview(): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/scratch/data.json', '{"alpha":1,"beta":2}');
        file_put_contents($this->workspace . '/scratch/notes.txt', 'Keep this tab open');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $tools = $page->frameLocator('#workspacePage');
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#explorer:visible');
            $page->locator('#sidebarResize')->press('ArrowRight');
            $sidebarWidth = $page->locator('#explorer')->boundingBox()['width'];
            $page->click('#settingsHandler');
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $page->waitForSelector('.topbar > #refreshHandler:visible + #profileButton:visible');
            self::assertLessThanOrEqual(8, $page->evaluate('innerWidth - document.querySelector("#profileButton").getBoundingClientRect().right'));
            $tools->locator('#settings')->evaluate('element => element.dataset.beforeRefresh = "true"');
            $page->click('#refreshHandler');
            $tools->locator('#settings[data-ready=true]:not([data-before-refresh])')->waitFor();
            self::assertSame($site->url . '?route=settings', $page->url());
            self::assertSame($sidebarWidth, $tools->locator('#systemSidebar')->boundingBox()['width']);
            $tools->locator('#sidebarResize')->press('ArrowRight');
            $sidebarWidth += 20;
            self::assertSame($sidebarWidth, $tools->locator('#systemSidebar')->boundingBox()['width']);
            $page->waitForSelector('#metadata .appVersion');
            $page->click('#profileButton');
            $page->waitForSelector('#profileMenu #logoutForm button');
            $page->click('#configureTools');
            $page->waitForSelector('#hosting[open]');
            $page->click('#hosting [data-close]');
            $page->waitForSelector('#hosting', ['state'=>'hidden']);
            $page->waitForSelector('#workspaceFiles', ['state'=>'hidden']);
            $tools->locator('[data-settings=appearance]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $page->waitForSelector('.topbar #workspacePageHeading:text-is("Appearance")');
            self::assertSame(0, $tools->locator('#settings h1')->count());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const sidebar = document.querySelector('#workspacePage').contentDocument.querySelector('#systemSidebar');
                    return sidebar.querySelector('nav').getBoundingClientRect().top -
                        sidebar.querySelector('h2').getBoundingClientRect().bottom <= 8;
                }
                JS));
            $tools->locator('#appearanceMode')->selectOption('dark');
            $tools->locator('#appearanceSwatches button[data-skin=blue]')->click();
            $tools->locator('#appearanceFolderView')->selectOption('grid');
            $tools->locator('[data-folder-preference=folderHidden]')->check();
            $page->click('#toggleExplorer');
            $tools->locator('#systemSidebar')->waitFor(['state'=>'hidden']);
            $page->click('#toggleExplorer');
            $tools->locator('#systemSidebar:visible')->waitFor();
            $page->click('#sidebarServer');
            $tools->locator('#serverReport')->waitFor();
            $page->waitForSelector('.topbar #sidebarServer[aria-current=page]');
            self::assertSame($sidebarWidth, $tools->locator('#systemSidebar')->boundingBox()['width']);
            $page->waitForSelector('#metadata .appVersion');
            $page->click('#profileButton');
            $page->waitForSelector('#profileMenu #modeSwitch');
            $page->keyboard()->press('Escape');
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
            $tools->locator('[data-settings=json]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertSame($site->url . '?route=settings&section=json', $page->url());
            $tools->locator('#jsonIndent')->selectOption('4');
            $tools->locator('[data-settings=image]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $tools->locator('[data-pref="image.openTools"]')->uncheck();
            $tools->locator('[data-settings=source]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $tools->locator('[data-pref="source.history"]')->check();
            $tools->locator('[data-settings=shortcuts]')->click();
            self::assertStringContainsString('Ctrl/Cmd+S', $tools->locator('.shortcutList')->textContent());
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
            $page->click('#sidebarServer');
            $tools->locator('#serverReport')->waitFor();
            $page->click('#sidebarExplorer');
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
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
