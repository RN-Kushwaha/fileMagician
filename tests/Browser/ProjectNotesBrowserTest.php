<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class ProjectNotesBrowserTest extends SiteTest
{
    public function testNotesAutosaveAndExportTextSafely(): void
    {
        $this->unpack();
        $site = $this->server(['FILEMAGICIAN_PROJECTS'=>json_encode(['Example'=>$this->workspace], JSON_THROW_ON_ERROR)]);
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
            $page->waitForSelector('#projectNotes[contenteditable=true]');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const size = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--toolbar-control-size'));
                    return ['[data-command=bold]', '#notesAddImage', '#notesAddVideo', '#notesHtml']
                        .every(selector => document.querySelector(selector).offsetHeight === size);
                }
                JS));
            $import = $this->home . '/notes.json';
            file_put_contents($import, json_encode(['version'=>2, 'html'=>'<h3>Notes &amp; café</h3><p><strong>Important</strong></p><script>ignored</script>']));
            $page->locator('#notesImportFile')->setInputFiles($import);
            $page->waitForSelector('#projectNotes h3:text-is("Notes & café")');
            $page->waitForSelector('#notesStatus:text-is("Saved privately")');
            $page->reload();
            $page->click('#sidebarNotes');
            $page->waitForSelector('#projectNotes[contenteditable=true]');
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
            $markup = json_decode($json, true)['html'];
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
            $page->waitForSelector('#projectNotes[contenteditable=true]:empty');
            $page->locator('#projectNotes')->fill('For my account');
            $page->waitForSelector('#notesStatus:text-is("Saved privately")');
            $picker->click('.topbar #sidebarNotes');
            $picker->waitForSelector('#projectNotes:text-is("For my account")');
            $page->locator('#notesScope')->selectOption('project');
            $page->waitForSelector('#projectNotes h3:text-is("Notes & café")');
            $browser->close();
        } finally { $driver->close(); }
    }
}
