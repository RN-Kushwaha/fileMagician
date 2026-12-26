<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

final class ProjectsBrowserTest extends SiteTest
{
    public static function routeModes(): array { return [[false], [true]]; }

    #[DataProvider('routeModes')]
    public function testServerSearchKeepsProject(bool $clean): void
    {
        $app = $this->unpack('editor/');
        $settings = ['FILEMAGICIAN_PROJECTS'=>json_encode(['Main'=>$this->workspace], JSON_THROW_ON_ERROR)];
        if ($clean) $settings += ['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/editor'];
        $site = $this->server($settings, prefix:'editor/', router:$clean ? realpath(self::PROJECT . '/tests/Support/rewrite-router.php') : null);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('.projectLaunch a[aria-label="Open workspace for Main"]');
            $editor = $page->waitForPopup(fn() => $page->click('.projectLaunch a[aria-label="Open workspace for Main"]'));
            $database = $page->waitForPopup(fn() => $page->click('.projectLaunch a[aria-label="Open database for Main"]'));
            $database->waitForSelector('body[data-page=database]');
            parse_str((string) parse_url($editor->url(), PHP_URL_QUERY), $editorQuery);
            parse_str((string) parse_url($database->url(), PHP_URL_QUERY), $databaseQuery);
            self::assertSame($editorQuery['project'], $databaseQuery['project']);
            $server = $editor->waitForPopup(fn() => $editor->click('#sidebarServer'));
            $server->locator('#serverSearch')->fill('memory_limit');
            $server->click('.serverInfoSearch button');
            $server->waitForSelector('#serverReport .serverSetting input[aria-label="Value for memory_limit"]');
            self::assertMatchesRegularExpression('/[?&]project=[a-z0-9-]+/', $server->url());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testPickerOpensIndependentEditorTabs(): void
    {
        $app = $this->unpack('editor/');
        foreach (['alpha', 'beta', 'unapproved'] as $folder) mkdir($this->workspace . '/' . $folder);
        $longFolder = str_repeat('long-folder-name-', 6) . 'nested';
        mkdir($this->workspace . '/unapproved/' . $longFolder);
        foreach (['alpha', 'beta'] as $folder) file_put_contents($this->workspace . '/' . $folder . '/notes.txt', 'original');
        file_put_contents($this->workspace . '/unapproved/notes.txt', 'alpha');
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/editor'], prefix:'editor/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $picker = $browser->newPage();
            $picker->goto($site->url . 'projects');
            $picker->locator('#inputEmail')->fill(self::EMAIL);
            $picker->locator('#inputPassword')->fill($this->password);
            $picker->click('[name=signin]');
            $picker->waitForSelector('.topbar #sidebarProjects[aria-current="page"]');
            self::assertTrue($picker->locator('#metadata')->isVisible());
            self::assertTrue($picker->locator('.projectsBack')->isVisible());
            $picker->setViewportSize(320, 700);
            $picker->waitForSelector('.sidebarTabs #sidebarProjects:visible');
            self::assertTrue($picker->evaluate('document.querySelector(".projectsMain").scrollWidth <= innerWidth'));
            $picker->setViewportSize(1280, 800);
            $approved = 0;
            foreach (['Alpha'=>'alpha', 'Beta'=>'beta'] as $name => $folder) {
                $picker->locator('input[name=name]')->fill($name);
                $picker->click('button:text-is("Browse folders")');
                $picker->click('[data-folder-list] button:has-text("unapproved")');
                $picker->waitForSelector('[data-folder-location]:text-is("unapproved")');
                if ($approved === 0) {
                    $picker->click('[data-folder-list] button:has-text("' . $longFolder . '")');
                    $picker->waitForSelector('[data-folder-location]:text-is("unapproved/' . $longFolder . '")');
                    foreach ([1280, 320] as $width) {
                        $picker->setViewportSize($width, 800);
                        self::assertTrue($picker->evaluate(<<<'JS'
() => {
    const form = document.querySelector('#projectApproval');
    const browser = form.querySelector('#workspaceFolderBrowser');
    const checkbox = browser.querySelector('input[type=checkbox]');
    const bounds = form.getBoundingClientRect();
    return checkbox.offsetWidth === checkbox.offsetHeight && checkbox.offsetWidth > 0 &&
        [...form.querySelectorAll('input:not([type=hidden]), select, #workspaceFolderBrowser, .workspaceHiddenFolders')].every(el => {
            const rect = el.getBoundingClientRect();
            return rect.width > 0 && rect.left >= bounds.left && rect.right <= bounds.right;
        }) && browser.scrollWidth <= browser.clientWidth;
}
JS));
                    }
                    $picker->setViewportSize(1280, 800);
                    $picker->click('button[aria-label="Up one level"]');
                }
                $picker->click('button[aria-label="Up one level"]');
                $picker->click('[data-folder-list] button:has-text("' . $folder . '")');
                $picker->click('button:text-is("Use this folder")');
                self::assertSame($folder, $picker->locator('input[name=folder]')->inputValue());
                self::assertSame($approved++, $picker->locator('.projectLaunch a.primary')->count());
                self::assertFalse($picker->locator('#workspaceFolderBrowser')->isVisible());
                $picker->click('button[value=add]');
                $picker->waitForSelector('.projectLaunch a[aria-label="Open workspace for ' . $name . '"]');
            }
            self::assertSame(2, $picker->locator('.projectLaunch a.primary')->count());
            self::assertSame(0, $picker->locator('.projectLaunch a[aria-label="Open workspace for unapproved"]')->count());
            $alpha = $picker->waitForPopup(fn() => $picker->click('.projectLaunch a[aria-label="Open workspace for Alpha"]'));
            self::assertSame('Alpha',trim($alpha->locator('#projectContextButton')->textContent()));
            self::assertSame('Alpha',$alpha->locator('#projectContextButton')->getAttribute('title'));
            $alpha->click('#projectContextButton');
            $alpha->waitForSelector('#projectContextMenu:popover-open');
            self::assertSame(0, $alpha->locator('#projectContextMenu a:has-text("unapproved")')->count());
            self::assertSame(1, $alpha->locator('#projectContextMenu a:text-is("Edit project")')->count());
            $beta = $alpha->waitForPopup(fn() => $alpha->click('#projectContextMenu a[aria-label="Open workspace for Beta"]'));
            $alpha->click('#explorerMore');
            $alpha->waitForSelector('#explorerMoreMenu:popover-open button:text-is("Backup & verify")');
            $alpha->keyboard()->press('Escape');
            foreach (['alpha'=>$alpha, 'beta'=>$beta] as $folder => $page) {
                $page->locator('#fileLists .itemName[title="notes.txt"]')->dblclick();
                $page->waitForSelector('.editor.ace_editor:visible');
                $page->evaluate('(value) => ace.edit(document.querySelector(".ace_editor:not([hidden])")).setValue(value)', $folder);
                $page->waitForSelector('.tab.unsaved');
            }
            foreach (['beta'=>$beta, 'alpha'=>$alpha] as $folder => $page) {
                $page->click('#saveTab');
                $page->waitForSelector('.tab.unsaved', ['state'=>'hidden']);
                self::assertSame($folder, file_get_contents($this->workspace . '/' . $folder . '/notes.txt'));
                self::assertMatchesRegularExpression('/[?&]project=[a-z0-9-]+/', $page->url());
                self::assertSame([], $page->pageErrors());
            }
            self::assertNotSame($alpha->url(), $beta->url());
            $guest = $browser->newContext()->newPage();
            $guest->goto($alpha->url());
            $guest->locator('#inputEmail')->fill(self::EMAIL);
            $guest->locator('#inputPassword')->fill($this->password);
            $guest->click('[name=signin]');
            $guest->waitForSelector('.editor.ace_editor:visible');
            self::assertSame($alpha->url(), $guest->url());
            self::assertSame('alpha', $guest->evaluate('ace.edit(document.querySelector(".ace_editor:not([hidden])")).getValue()'));

            $alpha->evaluate('ace.edit(document.querySelector(".ace_editor:not([hidden])")).setValue("unsaved old tab")');
            $alpha->waitForSelector('.tab.unsaved');
            $alpha->click('#projectContextButton');
            $projectsPage = $alpha->waitForPopup(fn() => $alpha->click('#projectContextMenu a:text-is("Edit project")'));
            $projectsPage->waitForSelector('.projectLaunch a[aria-label="Open workspace for Alpha"]');
            self::assertSame('Alpha', $projectsPage->locator('#projectApproval input[name=name]')->inputValue());
            self::assertMatchesRegularExpression('/[?&]project=[a-z0-9-]+/', $projectsPage->locator('.projectsBack')->first()->getAttribute('href'));
            self::assertTrue($alpha->locator('.tab.unsaved')->isVisible());
            $projectsPage->click('#settingsHandler');
            $projectsPage->waitForSelector('#settingsDrawer [data-settings-panel=editor]');
            $oldLink = $picker->locator('.projectLaunch a[aria-label="Open workspace for Alpha"]')->getAttribute('href');
            $picker->click('a[aria-label="Edit Alpha"]');
            $picker->waitForSelector('h2:text-is("Edit project")');
            self::assertSame('Alpha', $picker->locator('input[name=name]')->inputValue());
            self::assertSame('alpha', $picker->locator('input[name=folder]')->inputValue());
            $picker->locator('input[name=name]')->fill('Renamed');
            $picker->click('[data-browse-folders]');
            $picker->click('[data-folder-list] button:has-text("unapproved")');
            $picker->click('[data-use-folder]');
            $picker->click('button[value=update]');
            $picker->waitForSelector('.projectLaunch a[aria-label="Open workspace for Renamed"]');
            self::assertSame($oldLink, $picker->locator('.projectLaunch a[aria-label="Open workspace for Renamed"]')->getAttribute('href'));

            $alpha->click('#saveTab');
            $alpha->waitForSelector('.toastMessage:text-is("Reload this page before making changes.")');
            self::assertTrue($alpha->locator('.tab.unsaved')->isVisible());
            self::assertSame('alpha', file_get_contents($this->workspace . '/unapproved/notes.txt'));
            $replacement = $picker->waitForPopup(fn() => $picker->click('.projectLaunch a[aria-label="Open workspace for Renamed"]'));
            $replacement->locator('#fileLists .itemName[title="notes.txt"]')->dblclick();
            $replacement->waitForSelector('.editor.ace_editor:visible');
            $replacement->evaluate('ace.edit(document.querySelector(".ace_editor:not([hidden])")).setValue("saved in new root")');
            $replacement->waitForSelector('.tab.unsaved');
            $replacement->click('#saveTab');
            $replacement->waitForSelector('.tab.unsaved', ['state'=>'hidden']);
            self::assertSame('saved in new root', file_get_contents($this->workspace . '/unapproved/notes.txt'));
            self::assertSame('alpha', file_get_contents($this->workspace . '/alpha/notes.txt'));
            $betaRow = $picker->locator('.projectList li:has(a[aria-label="Open workspace for Beta"])');
            $betaRow->locator('summary')->click();
            $betaRow->locator('button[value=remove]')->click();
            $picker->waitForSelector('.projectLaunch a[aria-label="Open workspace for Beta"]', ['state'=>'detached']);
            self::assertSame('beta', file_get_contents($this->workspace . '/beta/notes.txt'));
            $browser->close();
        } finally { $driver->close(); }
    }
}
