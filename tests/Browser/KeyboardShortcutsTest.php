<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class KeyboardShortcutsTest extends SiteTest
{
    public function testShortcutsRenderInWorkspaceSettings(): void
    {
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->click('#settingsHandler');
            $page->locator('#settingsDrawer [data-settings=shortcuts]')->click();
            $page->waitForSelector('#settingsDrawer #settings[data-ready=true]');
            self::assertStringContainsString('Save current file', $page->locator('#shortcutSettings')->textContent());
            $page->click('#shortcutTabImage');
            self::assertStringContainsString('Crop tool', $page->locator('#shortcutSettings')->textContent());
            self::assertSame($site->url . '?settings=shortcuts', $page->url());
            $page->reload();
            $page->waitForSelector('#settings[data-ready=true]');
            self::assertStringContainsString('Save current file', $page->locator('#shortcutSettings')->textContent());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testCategoriesHelpAndResponsiveLayout(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1500, 900)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?settings=shortcuts');
            $page->waitForSelector('#settings[data-ready=true]');
            self::assertSame(1, $page->locator('#shortcutSettings')->evaluate('node => getComputedStyle(node).gridTemplateColumns.split(" ").length'));
            $page->click('#shortcutTabEditor');
            self::assertSame('true', $page->locator('#shortcutTabEditor')->getAttribute('aria-selected'));
            self::assertStringContainsString('Save current file', $page->locator('#shortcutSettings')->textContent());
            self::assertStringNotContainsString('Crop tool', $page->locator('#shortcutSettings')->textContent());
            $page->locator('#shortcutTabEditor')->press('ArrowRight');
            self::assertSame('true', $page->locator('#shortcutTabImage')->getAttribute('aria-selected'));
            self::assertSame('shortcutTabImage', $page->evaluate('document.activeElement.id'));
            self::assertStringContainsString('Crop tool', $page->locator('#shortcutSettings')->textContent());
            $page->locator('#shortcutFilter')->fill('comment');
            self::assertStringContainsString('No shortcuts match', $page->locator('#shortcutSettings')->textContent());
            $page->click('#shortcutTabAll');
            self::assertStringContainsString('Toggle line comment', $page->locator('#shortcutSettings')->textContent());
            $page->locator('#shortcutHelp')->hover();
            self::assertTrue($page->locator('#shortcutHelpText')->isVisible());
            $page->locator('#shortcutHelp')->focus();
            self::assertTrue($page->locator('#shortcutHelpText')->isVisible());
            $page->setViewportSize(520, 844);
            self::assertSame(1, $page->locator('#shortcutSettings')->evaluate('node => getComputedStyle(node).gridTemplateColumns.split(" ").length'));
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testRemapDisableConflictsAndRestoreDefaults(): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/notes.txt', 'original');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->locator('#fileTree .entry-name[aria-label="notes.txt"]')->click();
            $page->waitForSelector('.editor.ace_editor:visible');
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("changed")');
            $page->waitForSelector('.tab.unsaved');
            $page->click('#settingsHandler');
            $tools = $page->locator('#settingsDrawer');
            $tools->locator('[data-settings=shortcuts]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            $tools->locator('#shortcutFilter')->fill('rectangle');
            self::assertStringContainsString('Draw rectangle', $tools->locator('#shortcutSettings')->textContent());
            self::assertStringNotContainsString('Save current file', $tools->locator('#shortcutSettings')->textContent());
            $tools->locator('#shortcutFilter')->fill('');
            $tools->locator('[aria-label="Change shortcut for Go to line"]')->click();
            $page->keyboard()->press('Tab');
            $tools->locator('#shortcutMessage:has-text("Shortcut change cancelled")')->waitFor();
            self::assertSame('Disable shortcut for Go to line', $tools->locator('#shortcutSettings')->evaluate('element => element.ownerDocument.activeElement.getAttribute("aria-label")'));
            $tools->locator('[aria-label="Change shortcut for Go to line"]')->click();
            $tools->locator('[aria-label="Press shortcut for Go to line"]')->evaluate(<<<'JS'
element => element.dispatchEvent(new KeyboardEvent('keydown', {key:'F5', code:'F5', bubbles:true, cancelable:true}))
JS);
            $tools->locator('#shortcutMessage:has-text("function key may be reserved")')->waitFor();
            $tools->locator('[aria-label="Reset shortcut for Go to line"]')->click();
            $tools->locator('[aria-label="Change shortcut for Crop tool"]')->click();
            $page->keyboard()->press('NumpadAdd');
            $tools->locator('#shortcutMessage:has-text("already assigned to Zoom in on image")')->waitFor();
            $page->keyboard()->press('Escape');
            $tools->locator('[aria-label="Change shortcut for Save current file"]')->click();
            $page->keyboard()->press('Alt+Shift+S');
            $tools->locator('#shortcutMessage:has-text("Save current file set to Alt+Shift+S")')->waitFor();
            $tools->locator('[aria-label="Change shortcut for Toggle Explorer"]')->click();
            $page->keyboard()->press('Alt+Shift+S');
            $tools->locator('#shortcutMessage:has-text("already assigned to Save current file")')->waitFor();
            $page->keyboard()->press('Escape');
            $tools->locator('[aria-label="Disable shortcut for Find in editor"]')->click();
            $tools->locator('#shortcutMessage:has-text("Find in editor disabled")')->waitFor();
            $tools->locator('[aria-label="Change shortcut for Toggle terminal"]')->click();
            $page->keyboard()->press('Alt+Shift+T');
            $tools->locator('#shortcutMessage:has-text("Toggle terminal set to Alt+Shift+T")')->waitFor();
            $page->click('#sidebarExplorer');
            $page->waitForSelector('#workspaceFiles:visible');
            $tools->waitFor(['state'=>'hidden']);
            $page->locator('.editor:not([hidden]) .ace_text-input')->focus();
            $page->keyboard()->press('Alt+Shift+S');
            $page->waitForSelector('.tab:not(.unsaved).active');
            self::assertSame('changed', file_get_contents($this->workspace . '/notes.txt'));
            self::assertSame('Save file (Alt+Shift+S)', $page->locator('#saveTab')->getAttribute('title'));
            $page->keyboard()->press('Alt+Shift+T');
            $page->waitForSelector('#console:not([hidden])');
            $page->keyboard()->press('Alt+Shift+T');
            self::assertTrue($page->locator('#console')->isHidden());
            self::assertFalse($page->evaluate(<<<'JS'
() => {
    const input = document.querySelector('.editor:not([hidden]) .ace_text-input');
    return ['ctrlKey', 'metaKey'].some(modifier => {
        const event = new KeyboardEvent('keydown', {key:'f', code:'KeyF', [modifier]:true, bubbles:true, cancelable:true});
        input.dispatchEvent(event);
        return event.defaultPrevented;
    });
}
JS));
            $page->click('#findTab');
            $page->waitForSelector('.ace_search_field:visible');
            self::assertFalse($page->evaluate(<<<'JS'
() => {
    const input = document.querySelector('.ace_search_field');
    const event = new KeyboardEvent('keydown', {key:'f', code:'KeyF', ctrlKey:true, bubbles:true, cancelable:true});
    input.dispatchEvent(event);
    return event.defaultPrevented;
}
JS));
            $page->keyboard()->press('Escape');
            $page->reload();
            $page->waitForSelector('.editor.ace_editor:visible');
            $tools->waitFor(['state'=>'hidden']);
            self::assertSame('Save file (Alt+Shift+S)', $page->locator('#saveTab')->getAttribute('title'));
            self::assertSame('', $page->evaluate('JSON.parse(localStorage.getItem("fileMagician.keybindings")).find'));
            $page->click('#settingsHandler');
            $tools->locator('[data-settings=shortcuts]')->click();
            $tools->locator('#shortcutResetAll')->click();
            $tools->locator('#shortcutMessage:has-text("All shortcuts reset")')->waitFor();
            $page->reload();
            $tools->locator('#settings[data-ready=true] [data-settings-panel=shortcuts]')->waitFor();
            self::assertStringContainsString('Find in editor', $tools->locator('#shortcutSettings')->textContent());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testImageEditorUsesCustomShortcut(): void
    {
        $app = $this->unpack();
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/sample.png');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?settings=shortcuts');
            $page->waitForSelector('#settings[data-ready=true]');
            $page->click('[aria-label="Change shortcut for Undo in image editor"]');
            $page->keyboard()->press('Alt+Shift+U');
            $page->waitForSelector('#shortcutMessage:has-text("Undo in image editor set to Alt+Shift+U")');
            $page->click('[aria-label="Change shortcut for Save image"]');
            $page->keyboard()->press('x');
            $page->waitForSelector('#shortcutMessage:has-text("Save image set to X")');
            $page->click('[aria-label="Change shortcut for Draw rectangle"]');
            $page->keyboard()->press('Alt+Shift+R');
            $page->waitForSelector('#shortcutMessage:has-text("Draw rectangle set to Alt+Shift+R")');
            $page->goto($site->url . '?route=image&image=sample.png');
            $page->waitForSelector('#tools:not([disabled])');
            $page->click('[data-library="text"]');
            $page->click('#libraryAdd');
            $page->locator('#caption')->press('c');
            self::assertSame('c', $page->locator('#caption')->inputValue());
            $page->locator('#caption')->press('x');
            self::assertSame('cx', $page->locator('#caption')->inputValue());
            self::assertFalse($page->locator('#crop')->evaluate('element => element.classList.contains("active")'));
            $page->click('#imageName');
            $page->keyboard()->press('c');
            self::assertTrue($page->locator('#crop')->evaluate('element => element.classList.contains("active")'));
            $page->keyboard()->press('v');
            self::assertTrue($page->locator('#selectTool')->evaluate('element => element.classList.contains("active")'));
            $page->click('[data-library="shapes"]');
            $page->locator('#librarySearch')->fill('star');
            $page->click('[aria-label="Add Star"]');
            $page->waitForSelector('#undo:not([disabled])');
            $page->keyboard()->press('Alt+Shift+U');
            $page->waitForSelector('#redo:not([disabled])');
            $page->click('[data-library="components"]');
            $page->keyboard()->press('Alt+Shift+R');
            $page->waitForSelector('#layers .selected[aria-label="Rectangle"]');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testCodeEditorActionsCanBeRemapped(): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/code.js', 'const value = 1;');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?settings=shortcuts');
            $page->waitForSelector('#settings[data-ready=true]');
            $page->click('[aria-label="Change shortcut for Toggle line comment"]');
            $page->keyboard()->press('Alt+Shift+M');
            $page->waitForSelector('#shortcutMessage:has-text("Toggle line comment set to Alt+Shift+M")');
            $page->click('[aria-label="Change shortcut for Undo in code editor"]');
            $page->keyboard()->press('Alt+Shift+U');
            $page->waitForSelector('#shortcutMessage:has-text("Undo in code editor set to Alt+Shift+U")');
            $page->goto($site->url);
            $page->locator('#fileTree .entry-name[aria-label="code.js"]')->click();
            $page->waitForSelector('.editor.ace_editor:visible');
            $page->locator('.editor:not([hidden]) .ace_text-input')->focus();
            $page->keyboard()->press('Alt+Shift+M');
            self::assertStringContainsString('//', $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            $primary = $page->evaluate('/Mac|iPhone|iPad/.test(navigator.platform)') ? 'Meta' : 'Control';
            self::assertFalse($page->evaluate(<<<'JS'
() => {
    const input = document.querySelector('.editor:not([hidden]) .ace_text-input');
    const modifier = /Mac|iPhone|iPad/.test(navigator.platform) ? 'metaKey' : 'ctrlKey';
    const event = new KeyboardEvent('keydown', {key:'z', code:'KeyZ', [modifier]:true, bubbles:true, cancelable:true});
    input.dispatchEvent(event);
    return event.defaultPrevented;
}
JS));
            $page->keyboard()->press('Alt+Shift+U');
            self::assertSame('const value = 1;', $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            $page->keyboard()->press($primary . '+Y');
            self::assertStringContainsString('//', $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testImageSaveWhileEditingCanvasText(): void
    {
        $app = $this->unpack();
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/sample.png');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=image&image=sample.png');
            $page->waitForSelector('#tools:not([disabled])');
            $page->click('[data-library="text"]');
            $page->click('#libraryAdd');
            $page->locator('#caption')->fill('Editing text');
            $page->click('#addText');
            $canvas = $page->locator('#canvas .upper-canvas');
            $box = $canvas->boundingBox();
            $canvas->dblclick(['position'=>['x'=>$box['width']/2 + 8, 'y'=>$box['height']/2 + 8]]);
            $page->waitForSelector('textarea[data-fabric="textarea"]', ['state'=>'attached']);
            $page->keyboard()->type('!');
            $primary = $page->evaluate('/Mac|iPhone|iPad/.test(navigator.platform)') ? 'Meta' : 'Control';
            $page->keyboard()->press($primary . '+S');
            $page->waitForSelector('#msg .toastMessage:has-text("Image saved.")');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
