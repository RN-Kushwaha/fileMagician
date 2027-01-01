<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class SystemPageTest extends SiteTest
{
    public function testMailComposerHistoryAndRichDraft(): void
    {
        $site = $this->server(['FM_TEST_ROOT'=>$this->unpack(), 'FM_FORM_ROOT'=>$this->workspace],
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:5000));
        try {
            $page = $driver->chromium()->launch()->newPage();
            $page->goto($site->url . 'mail');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#mailCompose:visible');
            self::assertTrue($page->locator('#mailNav #mailBack')->isDisabled());
            $page->click('#mailFolders button[value=starred]');
            $page->waitForSelector('#mailFolders button[value=starred][aria-pressed=true]');
            $page->click('#mailBack');
            $page->waitForSelector('#mailFolders button[value=inbox][aria-pressed=true]');
            $page->click('#toggleExplorer');
            $page->waitForSelector('#mailThreadSearch [name=mailFolder]:visible');
            $page->click('#toggleExplorer');
            $page->click('#mailCompose');
            $page->waitForSelector('#mailEditor:visible');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const field = document.activeElement;
                    return field.matches('#mailThreadReply [name=to]') &&
                        getComputedStyle(field).outlineStyle === 'none' &&
                        getComputedStyle(field.closest('.mailLine')).borderBottomWidth === '2px';
                }
                JS));
            $editor = $page->locator('#mailEditor');
            $to = $page->locator('#mailThreadReply [name=to]');
            $to->fill('reader@example.invalid, second@example.invalid, READER@example.invalid,');
            self::assertSame(2,$page->locator('#mailToRow .mailChips button')->count());
            $to->press('Backspace');
            self::assertSame(1,$page->locator('#mailToRow .mailChips button')->count());
            $to->fill('second@example.invalid');
            $to->press('Enter');
            $page->click('[aria-controls=mailCcRow]');
            $page->evaluate(<<<'JS'
                () => {
                    const clipboardData = new DataTransfer();
                    clipboardData.setData('text/plain','copy@example.invalid, remove@example.invalid');
                    document.querySelector('#mailCc').dispatchEvent(new ClipboardEvent('paste',{clipboardData,cancelable:true}));
                }
                JS);
            $page->click('#mailCcRow [aria-label="Remove remove@example.invalid"]');
            $page->click('[aria-controls=mailBccRow]');
            $page->locator('#mailBcc')->fill('reader@example.invalid');
            $page->locator('#mailBcc')->press('Enter');
            self::assertTrue($page->evaluate('document.querySelector("#mailBcc").validity.customError'));
            $page->locator('#mailBcc')->fill('blind@example.invalid');
            $page->locator('#mailBcc')->press('Tab');
            self::assertTrue($page->locator('#mailBccRow button[value="blind@example.invalid"]')->isVisible());
            $page->locator('#mailThreadReply [name=subject]')->fill('Project update');
            $editor->fill('Review changes');
            $editor->press('ControlOrMeta+a');
            $page->click('#mailFormatting [aria-label=Bold]');
            self::assertSame('Review changes',$editor->locator('b')->textContent(['timeout'=>2000]));
            $page->click('#mailFormatting [aria-label="Insert link"]');
            $page->locator('#mailLink input')->fill('javascript:void(0)');
            $page->click('#mailLink button:first-of-type');
            self::assertSame(0,$editor->locator('a')->count());
            $page->locator('#mailLink input')->fill('https://example.org/update');
            $page->click('#mailLink button:first-of-type');
            $page->waitForSelector('#mailEditor a');
            $page->click('#mailBack');
            $page->waitForSelector('#mailInbox:visible');
            $page->click('#mailForward');
            $page->waitForSelector('#mailEditor a');
            self::assertTrue($page->locator('#mailForward')->isDisabled());
            $page->click('#mailSaveThreadDraft');
            $page->waitForSelector('#mailThreadStatus:has-text("Conversation saved.")');
            $page->goto($site->url . 'mail');
            $page->click('#mailCompose');
            self::assertSame('Review changes',$editor->locator('b')->textContent(['timeout'=>2000]));
            self::assertSame('https://example.org/update',$editor->locator('a')->getAttribute('href'));
            foreach (['To'=>['reader','second'],'Cc'=>['copy'],'Bcc'=>['blind']] as $row=>$addresses) {
                $chips = $page->locator('#mail' . $row . 'Row .mailChips button');
                self::assertSame(count($addresses),$chips->count());
                foreach ($addresses as $i=>$address) {
                    self::assertTrue($chips->nth($i)->isVisible());
                    self::assertSame($address . '@example.invalid',$chips->nth($i)->textContent());
                }
            }
            foreach ([320,390,768,1600] as $width) {
                $page->setViewportSize($width,850);
                self::assertTrue($page->evaluate('() => {
                    const form = document.querySelector("#mailThreadReply");
                    const main = document.querySelector("main");
                    return main.scrollWidth <= main.clientWidth && form.offsetWidth >= main.clientWidth - 50;
                }'), "Compose at $width px");
            }
            $page->click('#mailThreadReply button.primary:has-text("Capture message")');
            $page->waitForSelector('#mailThreadHistory:has-text("reader@example.invalid")');
            $page->click('[data-mail-view=catcher]');
            $page->click('#refreshHandler');
            $page->click('#mailCaptured button[aria-label*="reader@example.invalid"]');
            $page->waitForSelector('#mailPreviewRecipients:has-text("Cc copy@example.invalid")');
            self::assertStringContainsString('reader@example.invalid, second@example.invalid',$page->locator('#mailPreviewRecipients')->textContent());
            self::assertStringNotContainsString('blind@example.invalid',$page->locator('#mailPreviewRecipients')->textContent());
            $page->click('#mailPreviewViews [data-view=text]');
            $page->waitForSelector('#mailPreviewText:has-text("Review changes")');
            self::assertStringContainsString('https://example.org/update',$page->locator('#mailPreviewText')->textContent());
            self::assertSame([], $page->pageErrors());
        } finally { $driver->close(); }
    }

    public function testMailAndProjectsShareWorkspaceNavigation(): void
    {
        $app = $this->unpack('editor/');
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/editor', 'FM_FORM_ROOT'=>$this->workspace],
            prefix:'editor/', router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $page = $driver->chromium()->launch()->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree');
            $page->click('#profileButton');
            $page->click('#modeSwitch');
            $page->click('#swatches [data-skin=blue]');
            foreach (['mail'=>'subscribers', 'projects'=>'new'] as $route => $target) {
                $page->goto($site->url . '?route=' . $route);
                $page->waitForSelector('html[data-mode=dark][data-skin=blue] #systemSidebar');
                self::assertSame($site->url . $route, $page->url());
                if ($route === 'mail') {
                    $page->waitForSelector('#mailInbox:visible');
                    $page->waitForSelector('.topbar #mailCompose:visible');
                    self::assertTrue($page->evaluate(<<<'JS'
                        () => [...document.querySelectorAll('.topbar #mailActions button')].every(button =>
                            button.title && button.title === button.getAttribute('aria-label')
                            && button.querySelector('svg:only-child') && !button.textContent.trim())
                        JS));
                    self::assertSame('Conversations', $page->locator('.topbar h1')->textContent());
                    self::assertSame(0, $page->locator('#mailOverview, .mailHeading')->count());
                    self::assertSame(0, $page->locator('#systemSidebar h2')->count());
                    $inboxGroup = $page->locator('.mailNav button')->first();
                    self::assertSame('Inbox', trim($inboxGroup->textContent()));
                    $inboxGroup->press('Space');
                    self::assertSame('false', $inboxGroup->getAttribute('aria-expanded'));
                    self::assertTrue($page->locator('[data-mail-view=conversations]')->isHidden());
                    self::assertTrue($page->locator('#mailInbox')->isVisible());
                    $page->locator('[data-mail-view=settings]')->press('Enter');
                    self::assertTrue($page->evaluate('document.activeElement.matches("[data-mail-view=settings]")'));
                    self::assertSame(0, $page->locator('#workspacePageHeading[tabindex]')->count());
                    self::assertSame($site->url . 'mail/settings', $page->url());
                    $page->waitForSelector('#mailSite:visible');
                    self::assertTrue($page->locator('#mailDefaults')->isVisible());
                    self::assertTrue($page->locator('#mailCompose')->isHidden());
                    $page->click('[data-mail-view=history]');
                    $page->waitForSelector('#mailSummary:visible');
                    self::assertTrue($page->locator('#mailSite')->isHidden());
                    $page->goBack();
                    $page->waitForSelector('#mailSite:visible');
                    $page->goBack();
                    $page->waitForSelector('#mailInbox:visible');
                    self::assertSame('true', $inboxGroup->getAttribute('aria-expanded'));
                    $page->click('#mailGroup-templates');
                    self::assertTrue($page->locator('[data-mail-view=subscribers]')->isHidden());
                }
                $page->setViewportSize(1280, 800);
                $page->locator('#sidebarResize')->press('ArrowRight');
                self::assertSame($route === 'mail' ? 320 : 340, $page->evaluate('document.querySelector("#systemSidebar").offsetWidth'));
                $page->click('#toggleExplorer');
                self::assertFalse($page->locator('#systemSidebar')->isVisible());
                self::assertSame('false', $page->locator('#toggleExplorer')->getAttribute('aria-expanded'));
                $page->click('#toggleExplorer');
                foreach ([768, 390] as $width) {
                    $page->setViewportSize($width, 800);
                    self::assertTrue($page->evaluate('document.querySelector("main").scrollWidth <= document.querySelector("main").clientWidth'));
                }
                $page->click('#systemSidebar a[href$="/' . $target . '"]');
                $page->waitForSelector('#systemSidebar a[aria-current=page][href$="/' . $target . '"]');
                self::assertSame($site->url . $route . '/' . $target, $page->url());
                if ($route === 'mail') {
                    $page->waitForSelector('#mailAudience #audienceSearch');
                    self::assertSame(0, $page->locator('.mailNav button:visible')->count());
                    self::assertSame(1, $page->locator('#mailBody > section:visible')->count());
                    self::assertSame(0, $page->locator('#mailBody > details')->count());
                    $page->locator('#audienceSearch [name=q]')->fill('preserve this search');
                    $page->click('[data-mail-view=test]');
                    $page->waitForSelector('#mailTest:visible');
                    self::assertTrue($page->locator('#mailAudience')->isHidden());
                    self::assertTrue($page->locator('#mailTest [name=confirmLive]')->isHidden());
                    $page->goBack();
                    $page->waitForSelector('#mailAudience:visible');
                    self::assertSame('preserve this search', $page->locator('#audienceSearch [name=q]')->inputValue());
                } else {
                    self::assertTrue($page->locator('#projectApproval')->isVisible());
                    self::assertSame(0, $page->locator('.projectsCatalog')->count());
                }
                $page->goBack();
                $page->waitForSelector('#systemSidebar a:first-of-type[aria-current=page]');
                self::assertSame($site->url . $route, $page->url());
                self::assertSame([], $page->pageErrors());
            }
            $page->goto($site->url . 'mail#emailDesigner');
            $page->waitForSelector('#emailDesigner:visible');
            self::assertSame($site->url . 'mail/templates', $page->url());
            $page->goto($site->url . 'projects#approvedProjects');
            $page->waitForSelector('.projectsCatalog:visible');
            self::assertSame($site->url . 'projects', $page->url());

            $page->goto($site->url . 'mail/connections');
            $page->waitForSelector('#mailConnections .listEmpty:visible');
            self::assertTrue($page->locator('#mailConnection')->isHidden());
            self::assertSame('New connection', trim($page->locator('#mailConnections .listEmpty button')->textContent()));
            $page->click('#mailConnections .listEmpty button');
            $page->locator('#mailConnection [name=name]')->fill('Unsaved sender');
            $page->click('[data-mail-view=test]');
            self::assertTrue($page->locator('#mailDiagnose')->isHidden());
            $page->locator('#mailTest [name=to]')->fill('local@example.invalid');
            $page->click('.topbar #mailSendTest[aria-label="Capture test message"]');
            $page->waitForSelector('#mailCaptured button[aria-label*="local@example.invalid"]', ['state'=>'attached']);
            $page->click('[data-mail-view=catcher]');
            $page->click('#mailCaptured button[aria-label*="local@example.invalid"]');
            $page->waitForSelector('#mailPreviewText:has-text("This is a fileMagician transport test.")');
            $page->click('[data-mail-view=connections]');
            self::assertTrue($page->locator('#mailConnection')->isVisible());
            self::assertSame('Unsaved sender', $page->locator('#mailConnection [name=name]')->inputValue());
            $page->click('#mailConnectionsBack');
            self::assertTrue($page->locator('#mailConnections')->isVisible());
            $page->click('[data-mail-view=campaigns]');
            $page->click('#campaignNew');
            $page->waitForSelector('#campaignTemplates:visible');
            self::assertTrue($page->locator('#campaignPreview')->isDisabled());
            $page->click('#campaignConnections');
            $page->click('#mailNew');
            self::assertSame('', $page->locator('#mailConnection [name=name]')->inputValue());
            $page->locator('#mailConnection [name=reference]')->fill('local');
            $page->locator('#mailConnection [name=name]')->fill('Test capture');
            $page->locator('#mailConnection [name=mode]')->selectOption('capture');
            $page->locator('#mailConnection [name=from]')->fill('sender@example.invalid');
            $page->click('#mailSaveConnection');
            $page->waitForSelector('#mailConnections .listLink:has-text("Test capture")');
            self::assertTrue($page->locator('#mailConnection')->isHidden());
            $page->locator('#mailConnections input[type=search]')->fill('capture');
            $page->click('#mailConnections .listLink');
            self::assertSame('local', $page->locator('#mailConnection [name=reference]')->inputValue());
            $page->click('#mailConnectionsBack');
            self::assertSame('capture', $page->locator('#mailConnections input[type=search]')->inputValue());
            $page->click('[data-mail-view=settings]');
            self::assertTrue($page->locator('#mailDefaults [name=webhook]')->isHidden());
            $page->click('#mailDefaults details summary');
            self::assertTrue($page->locator('#mailDefaults [name=webhook]')->isVisible());
            self::assertSame([], $page->pageErrors());
        } finally { $driver->close(); }
    }

    public static function modes(): iterable
    {
        yield 'fallback file-only' => [false, false];
        yield 'clean file-only' => [true, false];
        yield 'clean indexed' => [true, true];
    }

    #[DataProvider('modes')]
    public function testSystemPage(bool $clean, bool $indexed): void
    {
        if ($indexed && !extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
        $app = $this->unpack('manager/');
        preg_match("/const FM_VERSION='([^']+)'/", file_get_contents($app . 'index.php'), $embeddedVersion);
        preg_match("/const FM_BUILD_KIND='([^']+)'/", file_get_contents($app . 'index.php'), $embeddedKind);
        preg_match("/const FM_BUILD_ID='([^']+)'/", file_get_contents($app . 'index.php'), $embeddedId);
        $buildInfo = FileMagician\Modules\Server\Services\BuildInfo::describe($embeddedVersion[1], $embeddedKind[1], $embeddedId[1]);
        // A host variable must never change the version embedded at build time.
        $this->env['FM_VERSION'] = '98.76.54-host';
        $site = $clean
            ? $this->server(['FM_SQLITE'=>$indexed ? '1' : '0', 'FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/', router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'))
            : $this->server(['FM_SQLITE'=>'0'], prefix:'manager/');
        $site->login($this->password);
        $site->request($clean ? 'settings' : '?route=settings', status:404);
        if ($clean) {
            self::assertStringContainsString('id="workspaceFiles"', $site->request('settings/image'));
            $site->request('settings/unknown', status:404);
            $site->request('settings/image', [], 405);
        }
        $html = $site->request($clean ? 'server' : '?route=server');
        self::assertMatchesRegularExpression('~id="sidebarServer"[^>]*aria-current="page"[^>]*><svg\b~', $html);
        self::assertMatchesRegularExpression('~id="toggleExplorer"[^>]*>\s*<svg\b~', $html);
        self::assertMatchesRegularExpression('~id="profileButton"[^>]*>\s*<svg\b~', $html);
        $id = 'scratch/story.txt';
        $site->files('save_content', ['newfile'=>1, 'content'=>base64_encode('Old text'), 'id'=>$id]);
        $file = $site->files('get_content', ['id'=>$id]);
        $site->files('save_content', ['revision'=>$file['info']['revision'], 'content'=>base64_encode('Current text'), 'id'=>$id]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree');
            $page->click('[data-path="scratch"]')->click('[data-path="scratch/story.txt"]');
            $page->waitForSelector('.tab.active');
            self::assertSame(0, $page->locator('.topbar #activityButton')->count());
            $workspaceUrl = $page->url();
            $server = $page->waitForPopup(fn() => $page->keyboard()->press('Control+Shift+h'));
            $server->waitForSelector('.systemNav [data-system-view=history][aria-current=page]');
            $serverPath = $clean ? 'server/' : '?route=server&view=';
            self::assertSame($site->url . $serverPath . 'history', $server->url());
            $server->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $server->click('.systemNav [data-system-view=server]');
            $server->locator('#serverSearch')->fill('memory_limit');
            $server->click('.serverInfoSearch button');
            Expect::locator($server->locator('.serverSetting input[aria-label="Value for memory_limit"]'))->toBeVisible();
            $server->setViewportSize(390, 844);
            $server->click('.systemNav [data-system-view=versions]');
            Expect::locator($server->locator('.topbar #workspacePageHeading'))->toHaveText('Versions');
            self::assertSame($site->url . $serverPath . 'versions', $server->url());
            $server->goBack();
            $server->waitForSelector('#serverReport');
            $server->goForward();
            $server->waitForSelector('#activity[data-activity-view=versions]');
            self::assertSame(0, $server->locator('iframe:visible')->count());
            $server->close();
            self::assertSame($workspaceUrl, $page->url());
            $page->waitForSelector('.editor:visible');
            $page->setViewportSize(1280, 800);
            if ($clean) {
                $page->click('#settingsHandler');
                $page->click('#settingsDrawer [data-settings=image]');
                $page->waitForSelector('#settings[data-ready=true]');
                $drawerUrl = $workspaceUrl . '?settings=image';
                self::assertSame($drawerUrl, $page->url());
                $page->reload();
                $page->waitForSelector('#settingsDrawer [data-settings=image][aria-current=page]');
                $page->waitForSelector('.tab.active .open[title="scratch/story.txt"]');
                self::assertSame($drawerUrl, $page->url());
                $page->click('#settingsDrawer [data-close]');
                $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
                self::assertSame($workspaceUrl, $page->url());
            }
            $page = $page->waitForPopup(fn() => $page->click('#sidebarServer'));
            $page->waitForSelector('#serverReport:visible');
            self::assertSame(1, $page->locator('.topbar')->count());
            $serverUrl = $page->url();
            $page->evaluate('window.originalReport = document.getElementById("serverReport")');
            $page->setViewportSize(390, 844);
            $page->waitForSelector('.sidebarTabs #sidebarServer[aria-current=page]:visible');
            $page->click('.topbar > #settingsHandler');
            $page->waitForSelector('#settingsDrawer #settings[data-ready=true]');
            $page->click('#settingsDrawer [data-settings=appearance]');
            $page->waitForSelector('#settingsDrawer #appearanceMode');
            $drawerUrl = $serverUrl . ($clean ? '?' : '&') . 'settings=appearance';
            self::assertSame($drawerUrl, $page->url());
            self::assertSame(1, $page->locator('#systemSidebar')->count());
            self::assertSame(0, $page->locator('#settingsDrawer iframe')->count());
            $page->keyboard()->press('Escape');
            $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
            self::assertTrue($page->evaluate('window.originalReport === document.getElementById("serverReport")'));
            self::assertSame($serverUrl, $page->url());
            $page->goto($drawerUrl);
            $page->waitForSelector('#settingsDrawer #appearanceMode');
            $page->reload();
            $page->waitForSelector('#settingsDrawer #appearanceMode');
            self::assertSame($drawerUrl, $page->url());
            $page->keyboard()->press('Escape');
            $page->waitForSelector('#settingsDrawer', ['state'=>'hidden']);
            $page->setViewportSize(1280, 800);
            self::assertSame($buildInfo['version'], $page->locator('#buildVersion')->textContent());
            self::assertSame($buildInfo['buildId'], $page->locator('#buildId')->textContent());
            self::assertSame($buildInfo['status'], $page->locator('#buildVerification')->textContent());
            $page->evaluate(<<<'JS'
() => Object.defineProperty(navigator, 'clipboard', {configurable:true, value:{writeText:async text => { window.copiedBuild = text; }}})
JS);
            $page->click('#copyBuildInfo');
            $page->waitForFunction('() => !!window.copiedBuild');
            self::assertSame("fileMagician version: " . $buildInfo['version'] . "\nBuild ID: " . $buildInfo['buildId'] . "\nVerification: " . $buildInfo['status'], $page->evaluate('window.copiedBuild'));
            $page->evaluate(<<<'JS'
() => {
 Object.defineProperty(navigator, 'clipboard', {configurable:true, value:{writeText:async () => { throw new Error('unavailable'); }}});
 document.execCommand = command => { window.fallbackBuild = window.getSelection().toString(); return command === 'copy'; };
}
JS);
            $page->click('#copyBuildInfo');
            $page->waitForFunction('() => !!window.fallbackBuild');
            self::assertSame($page->evaluate('window.copiedBuild'), $page->evaluate('window.fallbackBuild'));
            self::assertStringContainsString('PHP configuration', $page->locator('#serverReport')->textContent());
            $page->click('.systemNav [data-system-view="history"]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $page->click('#activityResults button[aria-label="Compare"]');
            $page->waitForSelector('#activityResults pre:has-text("Old text")');
            $page->click('.systemNav [data-system-view="recent"]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            if (!$indexed) $page->waitForSelector('#shortcutNotice:has-text("Clearing site data")');
            $page->click('#activityResults button[aria-label="Bookmark"]');
            $page->click('.systemNav [data-system-view="bookmarks"]');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $page->click('#activityResults button[aria-label="Open"]');
            $page->waitForSelector('.tab.active .open[title="scratch/story.txt"]');
            $page->goto($site->url . $serverPath . 'bookmarks');
            $page->waitForSelector('#activityResults .activityRecord strong:has-text("story.txt")');
            $page->click('#activityResults button[aria-label="Unbookmark"]');
            $page->waitForSelector('#activityResults .activityEmpty');
            $page->setViewportSize(390, 844);
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
