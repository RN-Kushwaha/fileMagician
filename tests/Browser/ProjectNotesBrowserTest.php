<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class ProjectNotesBrowserTest extends SiteTest
{
    public function testNotesAutosaveAndExportTextSafely(): void
    {
        $this->unpack();
        $site = $this->server(['FM_PROJECTS'=>json_encode(['Example'=>$this->workspace], JSON_THROW_ON_ERROR)]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $picker = $browser->newPage();
            $picker->setDefaultTimeout(7000);
            $picker->goto($site->url);
            $picker->locator('#inputEmail')->fill(self::EMAIL);
            $picker->locator('#inputPassword')->fill($this->password);
            $picker->click('[name=signin]');
            $page = $picker->waitForPopup(fn() => $picker->click('.projectLaunch a[aria-label="Open workspace for Example"]'));
            $page->setDefaultTimeout(7000);
            $page->click('#sidebarNotes');
            $page->waitForSelector('#notesEmpty');
            $page->click('#notesNew');
            $page->waitForSelector('#projectNotes[contenteditable=true]');
            self::assertTrue($page->locator('#notesDetails .noteByline #notesSave')->isVisible());
            self::assertTrue($page->locator('#notesDetails .noteByline #notesImport')->isVisible());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const size = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--toolbar-control-size'));
                    return ['[data-command=bold]', '#notesAddImage', '#notesAddVideo', '#notesHtml']
                        .every(selector => document.querySelector(selector).offsetHeight === size);
                }
                JS));
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const buttons = [...document.querySelectorAll('#notesFormat button, #notesFiles button')];
                    return buttons.length >= 20 && buttons.every(button => !button.textContent.trim()
                        && button.querySelector('svg') && button.title === button.getAttribute('aria-label') && !!button.title);
                }
                JS));
            $import = $this->home . '/notes.json';
            file_put_contents($import, json_encode(['version'=>2, 'html'=>'<h3>Notes &amp; café</h3><p><strong>Important</strong></p><script>ignored</script>']));
            $page->locator('#notesImportFile')->setInputFiles($import);
            $page->waitForSelector('#projectNotes h3:text-is("Notes & café")');
            $page->waitForSelector('#notesStatus:text-is("Saved privately")');
            $page->reload();
            $page->click('#sidebarNotes');
            $page->waitForSelector('#projectNotes[contenteditable=false] strong');
            self::assertSame('Important', $page->locator('#projectNotes strong')->textContent());

            $captureDownloads = <<<'JS'
                () => {
                    const create = URL.createObjectURL.bind(URL);
                    window.notesDownloads = [];
                    URL.createObjectURL = blob => {
                        window.notesDownloads.push(blob.text());
                        return create(blob);
                    };
                }
                JS;
            $page->evaluate($captureDownloads);
            $page->click('#notesJson');
            $page->click('#notesHtml');
            [$json, $html] = $page->evaluate('Promise.all(window.notesDownloads)');
            self::assertSame(['version'=>2, 'project'=>'Example', 'html'=>'<h3>Notes &amp; café</h3><p><strong>Important</strong></p>'], json_decode($json, true));
            self::assertStringNotContainsString('<script>', $html);
            self::assertStringContainsString('<strong>Important</strong>', $html);

            $page->click('#notesEdit');
            $page->waitForSelector('#projectNotes[contenteditable=true]');
            $page->locator('#noteCategory')->fill('Launch');
            $page->locator('#noteTags')->fill('Review, QA');
            $page->locator('#projectNotes')->focus();
            $page->evaluate(<<<'JS'
                () => {
                    const editor = document.querySelector('#projectNotes');
                    const range = document.createRange();
                    range.selectNodeContents(editor);
                    range.collapse(false);
                    editor.focus();
                    getSelection().removeAllRanges();
                    getSelection().addRange(range);
                }
                JS);
            $page->click('#notesAddTable');
            $page->waitForSelector('#projectNotes table tbody td');
            self::assertSame(4, $page->locator('#projectNotes table tbody td')->count());
            $page->click('#notesAddColumns');
            $page->waitForSelector('#projectNotes .noteColumns > div');
            $page->evaluate(<<<'JS'
                async () => {
                    const editor = document.querySelector('#projectNotes');
                    const canvas = document.createElement('canvas');
                    canvas.width = canvas.height = 32;
                    canvas.getContext('2d').fillRect(0, 0, 32, 32);
                    const frame = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
                    const range = document.createRange();
                    range.selectNodeContents(editor.lastElementChild);
                    range.collapse(false);
                    getSelection().removeAllRanges();
                    getSelection().addRange(range);
                    const clipboardData = new DataTransfer();
                    clipboardData.items.add(new File([frame], 'frame.png', {type:'image/png'}));
                    editor.dispatchEvent(new ClipboardEvent('paste', {clipboardData, cancelable:true}));
                }
                JS);
            $page->waitForSelector('#projectNotes img[alt="frame.png"]');
            foreach (['https://media.example.test/clip.mp4', 'https://youtu.be/7cjVj1ZyzyE'] as $video) {
                $page->click('#notesAddVideo');
                $page->locator('#notesLinkForm input')->fill($video);
                $page->click('#notesInsertUrl');
            }
            $page->waitForSelector('#projectNotes video[controls]');
            $page->waitForSelector('#projectNotes a.noteVideo');
            self::assertSame('', $page->evaluate("document.querySelector('#notesVideoPreview iframe').getAttribute('src') ?? ''"));
            $page->waitForSelector('#notesStatus:text-is("Saved privately")');
            $page->reload();
            $page->click('#sidebarNotes');
            $page->waitForSelector('#projectNotes img[alt="frame.png"]');
            self::assertSame(2, $page->locator('#projectNotes .noteColumns > div')->count());
            self::assertSame(1, $page->locator('#projectNotes video')->count());
            $page->evaluate($captureDownloads);
            $page->click('#notesJson');
            $page->click('#notesHtml');
            [$json, $html] = $page->evaluate('Promise.all(window.notesDownloads)');
            $export = json_decode($json, true);
            self::assertSame('Launch', $export['category']);
            self::assertSame(['Review', 'QA'], $export['tags']);
            self::assertStringContainsString('Launch · #Review · #QA', $html);
            $markup = $export['html'];
            foreach (['<table>', 'class="noteColumns"', 'data:image/webp;base64,', '<video', 'class="noteVideo"'] as $content) {
                self::assertStringContainsString($content, $markup);
                self::assertStringContainsString($content, $html);
            }
            $page->locator('#projectNotes a.noteVideo')->click();
            self::assertSame('https://www.youtube-nocookie.com/embed/7cjVj1ZyzyE', $page->evaluate("document.querySelector('#notesVideoPreview iframe').getAttribute('src')"));
            $page->click('#notesCloseVideo');
            $page->waitForSelector('#notesVideoPreview[hidden]', ['state'=>'attached']);
            $drawer = $page->evaluate(<<<'JS'
                () => {
                    const bounds = document.querySelector('#notesPanel').getBoundingClientRect();
                    return {width: bounds.width, right: bounds.right, viewport: innerWidth};
                }
                JS);
            self::assertGreaterThan(600, $drawer['width']);
            self::assertEqualsWithDelta($drawer['viewport'], $drawer['right'], 2);
            $page->keyboard()->press('Escape');
            $page->waitForSelector('#notesPanel[hidden]', ['state'=>'attached']);
            self::assertSame('sidebarNotes', $page->evaluate('document.activeElement.id'));
            $page->click('.topbar #sidebarNotes');
            $page->locator('#notesScope')->selectOption('account');
            $page->waitForSelector('#notesEmpty');
            $page->click('#notesNew');
            $page->waitForSelector('#projectNotes[contenteditable=true]:empty');
            self::assertSame(0, $page->locator('#noteTagOptions option')->count());
            $page->locator('#projectNotes')->fill('For my account');
            $page->click('#notesFormat [data-block=h2]');
            $page->waitForSelector('#projectNotes h2:text-is("For my account")');
            $page->waitForSelector('#notesStatus:text-is("Saved privately")');
            $picker->click('.topbar #sidebarNotes');
            $picker->waitForSelector('#projectNotes h2:text-is("For my account")');
            $picker->click('#notesNew');
            file_put_contents($import, $json);
            $picker->locator('#notesImportFile')->setInputFiles($import);
            $picker->waitForSelector('#noteTagChips [aria-label="Remove tag QA"]');
            self::assertSame('Launch', $picker->locator('#noteCategory')->inputValue());
            $picker->click('#notesDone');
            $picker->waitForSelector('#notesLabels button:text-is("Launch")');
            $page->locator('#notesScope')->selectOption('project');
            $page->waitForSelector('#projectNotes h3:text-is("Notes & café")');
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testTouchActionsAndPinningWhileEditing(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newContext(['hasTouch'=>true, 'viewport'=>['width'=>320, 'height'=>680]])->newPage();
            $page->setDefaultTimeout(7000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#sidebarNotes');
            $file = $this->home . '/state/notes-account-' . hash('sha256', self::EMAIL) . '.txt';
            $entries = [
                ['title'=>'Alpha', 'text'=>'First', 'updated'=>1734523200000],
                ['title'=>'Beta', 'text'=>'Second', 'updated'=>1734523100000],
            ];
            file_put_contents($file, "fileMagician:notebook:1\n" . json_encode($entries, JSON_THROW_ON_ERROR));
            $page->locator('#sidebarNotes')->tap();
            $page->waitForSelector('#notesList li');
            $page->evaluate("async () => { await Promise.all(document.querySelector('#notesPanel').getAnimations().map(a => a.finished)); }");
            self::assertTrue($page->evaluate(<<<'JS'
                () => [...document.querySelectorAll('.noteRowActions')].every(actions => {
                    const rect = actions.getBoundingClientRect();
                    return getComputedStyle(actions).opacity === '1' && rect.right <= innerWidth
                        && rect.top >= actions.parentElement.querySelector('time').getBoundingClientRect().bottom;
                })
                JS));
            $beta = $page->locator('#notesList li:has(strong:text-is("Beta"))');
            $beta->locator('[aria-label="Pin note"]')->tap();
            $page->waitForSelector('#notesStatus:text-is("Note pinned")');
            self::assertSame('Beta', $page->locator('#notesList strong')->first()->textContent());
            $beta->locator('[aria-label="Edit note"]')->tap();
            $page->locator('#projectNotes')->fill('New body');
            $page->locator('#notesDone')->tap();
            $page->waitForSelector('#notesPin[aria-label="Unpin note"]');
            $page->locator('#notesPin')->tap();
            $page->waitForSelector('#notesStatus:text-is("Note unpinned")');
            self::assertTrue($page->locator('#notesHeading')->isVisible());
            $page->locator('#notesBack')->tap();
            $page->locator('#notesSort')->selectOption('az');
            self::assertSame('Alpha', $page->locator('#notesList strong')->first()->textContent());

            file_put_contents($file, 'Saved in a different tab');
            $beta->locator('[aria-label="Pin note"]')->tap();
            $page->waitForSelector('#notesReload');
            self::assertSame('Saved in a different tab', file_get_contents($file));
            self::assertTrue($beta->locator('[aria-label="Pin note"]')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public static function browsers(): iterable
    {
        foreach (['chromium', 'firefox', 'webkit'] as $engine) yield $engine => [$engine];
    }

    #[DataProvider('browsers')]
    public function testBrowseSearchSortEditAndDeleteSavedNotes(string $engine): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000, env:$this->browserEnvironment($engine)));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(7000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#sidebarNotes');
            $file = $this->home . '/state/notes-account-' . hash('sha256', self::EMAIL) . '.txt';
            $legacy = "Meeting notes\nDiscuss the <strong>schedule</strong> with Sam.";
            file_put_contents($file, $legacy);
            $page->click('#sidebarNotes');
            $page->waitForSelector('#notesList strong:text-is("Meeting notes")');
            self::assertSame(0, $page->locator('#projectNotes strong')->count());
            self::assertStringContainsString('<strong>schedule</strong>', $page->locator('#projectNotes')->textContent());
            self::assertSame($legacy, file_get_contents($file));
            $page->click('#notesNew');
            $page->click('#notesDone');
            self::assertSame(1, $page->locator('#notesList li')->count());

            foreach (['Zebra'=>'Design review on Friday', 'Agenda'=>'Prepare the café launch checklist.'] as $title => $body) {
                $page->click('#notesNew');
                $page->locator('#noteTitle')->fill($title);
                $page->locator('#noteCategory')->fill($title === 'Agenda' ? 'Work' : 'Projects');
                $page->locator('#noteTags')->fill('Review');
                $page->keyboard()->press('Enter');
                $page->locator('#noteTags')->fill($title === 'Agenda' ? 'review, Priority' : 'Design');
                $page->locator('#projectNotes')->fill($body);
                $page->click('#notesDone');
                $page->waitForSelector('#notesHeading:text-is("' . $title . '")');
            }
            $page->reload();
            $page->click('#sidebarNotes');
            $page->waitForSelector('#projectNotes[contenteditable=false]:text-is("Prepare the café launch checklist.")');
            self::assertFalse($page->locator('#notesFormat')->isVisible());
            $titles = fn() => $page->locator('#notesList strong')->evaluateAll('items => items.map(item => item.textContent)');
            self::assertSame(['Agenda','Zebra','Meeting notes'], $titles());
            self::assertSame(['Work','Review','Priority'], $page->locator('#notesLabels button')->evaluateAll('items => items.map(item => item.textContent)'));
            self::assertTrue($page->evaluate(<<<'JS'
                () => ['light', 'dark'].every(mode => {
                    document.documentElement.dataset.mode = mode;
                    const shadow = getComputedStyle(document.querySelector('#settingsDrawer')).boxShadow;
                    return shadow !== 'none' && getComputedStyle(document.querySelector('#notesPanel')).boxShadow === shadow;
                })
                JS));
            $page->evaluate("document.documentElement.dataset.skin='blue'");
            $page->evaluate("async () => { await Promise.all(document.querySelector('#notesPanel').getAnimations().map(a => a.finished)); }");
            $fileActionsFit = <<<'JS'
                () => {
                    const edit = document.querySelector('#notesEdit').getBoundingClientRect();
                    return !document.querySelector('#notesPanel footer')
                        && !document.querySelector('#notesStatus').textContent
                        && ['notesHtml', 'notesJson'].every(id => {
                            const button = document.getElementById(id);
                            const box = button.getBoundingClientRect();
                            return button.closest('#notesReading') && box.width > 0 && box.right <= edit.left
                                && Math.abs(box.top - edit.top) < 1;
                        });
                }
                JS;
            self::assertTrue($page->evaluate($fileActionsFit));
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const header = document.querySelector('.notesHeader');
                    const row = document.querySelector('#notesList [aria-current]');
                    return header.contains(document.querySelector('#notesSearch'))
                        && !header.textContent.includes('Account')
                        && header.offsetHeight <= 50
                        && document.querySelector('#notesReading').offsetHeight <= 84
                        && [...header.querySelectorAll('button')].every(button => !button.textContent.trim()
                            && button.querySelector('svg') && button.title && button.getAttribute('aria-label') === button.title)
                        && getComputedStyle(row).borderTopLeftRadius === '0px'
                        && row.offsetWidth === document.querySelector('#notesList').clientWidth;
                }
                JS));
            $rowDate = $page->locator('#notesList [aria-current] time');
            $detailDate = $page->locator('#notesUpdated time');
            self::assertMatchesRegularExpression('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$~', $rowDate->textContent());
            self::assertSame('Updated ' . $rowDate->textContent(), $detailDate->textContent());
            $page->evaluate(<<<'JS'
                () => {
                    localStorage.setItem('fileMagician.datetime.dateFormat', 'dmy');
                    localStorage.setItem('fileMagician.datetime.timeFormat', '12');
                    window.dispatchEvent(new StorageEvent('storage', {key:'fileMagician.datetime.timeFormat'}));
                }
                JS);
            self::assertMatchesRegularExpression('~^\d{2}/\d{2}/\d{4} \d{2}:\d{2}:\d{2} [ap]m$~i', $rowDate->textContent());
            self::assertSame('Updated ' . $rowDate->textContent(), $detailDate->textContent());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const row = document.querySelector('#notesList [aria-current]');
                    const title = row.querySelector('strong').getBoundingClientRect();
                    const time = row.querySelector('time').getBoundingClientRect();
                    return time.left >= title.right && time.top < title.bottom && time.bottom > title.top
                        && row.offsetHeight <= 64 && row.scrollWidth <= row.clientWidth;
                }
                JS));
            $actions = $page->locator('#notesList li')->first()->locator('.noteRowActions');
            $page->locator('#notesTitle')->hover();
            self::assertSame('0', $actions->evaluate('node => getComputedStyle(node).opacity'));
            $page->locator('#notesList li')->first()->hover();
            self::assertSame('1', $actions->evaluate('node => getComputedStyle(node).opacity'));
            $page->click('#notesLabels button:has-text("Review")');
            self::assertSame(['Agenda','Zebra'], $titles());
            $page->locator('#notesCategoryFilter')->selectOption('projects');
            self::assertSame(['Zebra'], $titles());
            $page->locator('#notesTagFilter')->selectOption('priority');
            $page->waitForSelector('#notesEmpty');
            $page->click('#notesClear');
            $page->locator('#notesSearch')->fill('priority');
            self::assertSame(['Agenda'], $titles());
            $page->locator('#notesSearch')->fill('PROJECTS');
            self::assertSame(['Zebra'], $titles());
            $page->locator('#notesSearch')->fill('');
            $page->click('#notesEdit');
            $page->click('#notesDone');
            $page->locator('#notesSort')->selectOption('oldest');
            self::assertSame(['Meeting notes','Zebra','Agenda'], $titles());
            $page->locator('#notesSort')->selectOption('az');
            self::assertSame(['Agenda','Meeting notes','Zebra'], $titles());
            $page->locator('#notesSort')->selectOption('za');
            self::assertSame(['Zebra','Meeting notes','Agenda'], $titles());
            $page->locator('#notesSearch')->fill('CAFÉ');
            self::assertSame(['Agenda'], $titles());
            $page->locator('#notesSearch')->fill('zeb');
            self::assertSame(['Zebra'], $titles());
            $page->locator('#notesSearch')->fill('missing');
            $page->waitForSelector('#notesEmpty');
            $page->click('#notesClear');
            $page->setViewportSize(768, 900);
            $page->click('#notesList button:has-text("Zebra")');
            $page->waitForSelector('#projectNotes:text-is("Design review on Friday")');
            self::assertTrue($page->evaluate($fileActionsFit));
            $fits = '() => ["#notesPanel","#notesWorkspace","#notesDocument"].every(id => {
                const el = document.querySelector(id);
                return el.scrollWidth <= el.clientWidth + 1;
            })';
            self::assertTrue($page->evaluate($fits));
            $page->setViewportSize(320, 680);
            self::assertTrue($page->locator('#notesTitle')->isVisible());
            $page->click('#notesBack');
            $page->waitForSelector('#notesList');
            self::assertTrue($page->evaluate($fits));
            $page->click('#notesList button:has-text("Zebra")');
            $page->click('#notesEdit');
            $page->click('#noteTagChips [aria-label="Remove tag Design"]');
            $page->locator('#noteCategory')->fill('Milestones');
            $page->locator('#noteTitle')->fill('Release plan');
            $page->locator('#projectNotes')->fill('Updated timeline');
            self::assertTrue($page->evaluate($fits));
            $page->click('#notesDone');
            $page->waitForSelector('#notesHeading:text-is("Release plan")');
            self::assertTrue($page->evaluate($fileActionsFit));
            self::assertTrue($page->evaluate($fits));
            $page->reload();
            $page->click('#sidebarNotes');
            $page->click('#notesList button:has-text("Release plan")');
            $page->waitForSelector('#projectNotes:text-is("Updated timeline")');
            self::assertSame(['Milestones','Review'], $page->locator('#notesLabels button')->evaluateAll('items => items.map(item => item.textContent)'));
            $pointsToDelete = <<<'JS'
                async button => {
                    const panel = document.getElementById(button.getAttribute('aria-controls'));
                    if (!panel || button.getAttribute('aria-expanded') !== 'true') return false;
                    await Promise.all(panel.getAnimations().map(animation => animation.finished));
                    const arrow = getComputedStyle(panel, '::before');
                    const box = button.getBoundingClientRect();
                    const rect = panel.getBoundingClientRect();
                    if (arrow.content === 'none' || getComputedStyle(panel).overflow !== 'visible'
                        || rect.left < 0 || rect.right > innerWidth || rect.top < 0 || rect.bottom > innerHeight) return false;
                    if (rect.left > box.right) {
                        return parseFloat(arrow.left) < 0
                            && Math.abs(rect.top + parseFloat(arrow.top) - box.top - box.height / 2) < 2;
                    }
                    return (rect.top > box.bottom ? parseFloat(arrow.top) < 0 : rect.bottom < box.top && parseFloat(arrow.bottom) < 0)
                        && Math.abs(rect.left + parseFloat(arrow.left) - box.left - box.width / 2) < 2;
                }
                JS;
            $page->click('#notesDelete');
            self::assertTrue($page->locator('#notesDelete')->evaluate($pointsToDelete));
            $page->click('.decision [aria-label="Cancel"]');
            self::assertCount(3, $titles());
            $page->click('#notesDelete');
            $page->click('.decision:not([inert]) [aria-label="Delete note"]');
            $page->waitForSelector('#notesStatus:text-is("Note deleted")');
            $page->reload();
            $page->click('#sidebarNotes');
            $page->waitForSelector('#notesList');
            self::assertSame(['Agenda','Meeting notes'], $titles());

            // A stale delete must leave both the visible copy and the newer revision intact.
            $page->click('#notesList button:has-text("Agenda")');
            $newer = "fileMagician:rich-notes:1\n<h3>Other tab</h3><p>Newer content</p>";
            file_put_contents($file, $newer);
            $page->click('#notesDelete');
            $page->click('.decision:not([inert]) [aria-label="Delete note"]');
            $page->waitForSelector('#notesReload');
            self::assertSame($newer, file_get_contents($file));
            self::assertCount(2, $titles());
            $page->click('#notesReload');
            $page->click('#notesList button:has-text("Other tab")');
            $page->waitForSelector('#projectNotes h3:text-is("Other tab")');
            $page->click('#notesDelete');
            $page->click('.decision:not([inert]) [aria-label="Delete note"]');
            $page->waitForSelector('#notesEmpty');
            self::assertSame('', file_get_contents($file));

            $entries = array_map(static fn(int $index): array => [
                'title'=>'Note ' . $index, 'text'=>'Body ' . $index, 'updated'=>$index,
            ], range(1, 51));
            file_put_contents($file, "fileMagician:notebook:1\n" . json_encode($entries, JSON_THROW_ON_ERROR));
            $page->reload();
            $page->click('#sidebarNotes');
            $page->waitForSelector('#notesNext');
            self::assertCount(50, $titles());
            $page->click('#notesNext');
            self::assertSame(['Note 1'], $titles());
            $page->click('#notesPrevious');
            $page->locator('#notesSearch')->fill('Body 10');
            self::assertSame(['Note 10'], $titles());
            $page->locator('#notesSearch')->fill('');
            $bottom = $page->locator('#notesList li:last-child');
            $bottom->hover();
            $bottomDelete = $bottom->locator('[aria-label="Delete note"]');
            $bottomDelete->click();
            self::assertTrue($bottomDelete->evaluate($pointsToDelete));
            $page->locator('#notesList')->evaluate('list => { list.scrollTop = 0; }');
            $page->waitForSelector('.decision:not([inert])', ['state'=>'hidden']);
            $page->setViewportSize(1280, 800);
            $page->click('#notesNext');
            $last = $page->locator('#notesList li:has(strong:text-is("Note 1"))');
            $last->hover();
            $stamp = $last->locator('time')->textContent();
            $last->locator('[aria-label="Pin note"]')->click();
            $page->waitForSelector('#notesStatus:text-is("Note pinned")');
            self::assertSame('Note 1', $titles()[0]);
            self::assertSame($stamp, $last->locator('time')->textContent());
            $page->reload();
            $page->click('#sidebarNotes');
            $page->waitForSelector('#notesHeading:text-is("Note 1")');
            $page->locator('#notesSort')->selectOption('za');
            self::assertSame(['Note 1', 'Note 51'], array_slice($titles(), 0, 2));

            $other = $page->locator('#notesList li:has(strong:text-is("Note 51"))');
            $other->hover();
            $other->locator('[aria-label="Edit note"]')->click();
            self::assertSame('Note 51', $page->locator('#noteTitle')->inputValue());
            $page->locator('#projectNotes')->fill('Edited from the list');
            $page->click('#notesDone');
            $page->waitForSelector('#notesHeading:text-is("Note 51")');
            $page->evaluate("document.documentElement.dataset.mode = 'dark'");
            $last->hover();
            $delete = $last->locator('[aria-label="Delete note"]');
            $delete->click();
            $page->locator('.decision p')->hover();
            self::assertSame('1', $last->locator('.noteRowActions')->evaluate('node => getComputedStyle(node).opacity'));
            self::assertTrue($delete->evaluate($pointsToDelete));
            $page->click('.decision [aria-label="Cancel"]');
            self::assertNull($delete->getAttribute('aria-expanded'));
            self::assertSame('Note 51', $page->locator('#notesHeading')->textContent());
            $page->locator('#notesTitle')->hover();
            $last->locator('button')->first()->focus();
            // macOS WebKit uses Option-Tab to include buttons in keyboard navigation.
            $page->keyboard()->press($engine === 'webkit' && PHP_OS_FAMILY === 'Darwin' ? 'Alt+Tab' : 'Tab');
            $page->waitForSelector('#notesList [aria-label="Unpin note"]:focus');
            self::assertSame('1', $last->locator('.noteRowActions')->evaluate('node => getComputedStyle(node).opacity'));
            $page->keyboard()->press('Enter');
            $page->waitForSelector('#notesStatus:text-is("Note unpinned")');
            self::assertSame('Note 51', $titles()[0]);
            $second = $page->locator('#notesList li:has(strong:text-is("Note 50"))');
            $second->hover();
            $second->locator('[aria-label="Delete note"]')->click();
            $page->click('.decision:not([inert]) [aria-label="Delete note"]');
            $page->waitForSelector('#notesStatus:text-is("Note deleted")');
            self::assertNotContains('Note 50', $titles());
            self::assertSame('Edited from the list', $page->locator('#projectNotes')->textContent());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
