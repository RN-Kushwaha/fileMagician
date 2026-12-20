<?php
declare(strict_types=1);

/**
 * Prepare disposable documents and verify the packaged editors, host links
 * and command prompt. Never connect to an actual database or shell.
 */
use Playwright\Assertions\Expect;

trait WorkspaceTools
{
    private function terminalLayout(): void
    {
        $page = $this->page;
        $keys = $page->keyboard();
        $text = Expect::locator($page->locator('.terminalView:visible .focused .xterm-rows'));
        $keys->press('Alt+t');
        Expect::locator($page->locator('.terminalTab'))->toHaveCount(2);
        $keys->press('F2');
        $page->locator('.tabRename')->fill('Build');
        $keys->press('Enter');
        Expect::locator($page->locator('#terminalTabs [aria-selected=true]'))->toHaveText('Build');
        $page->locator('#terminalTabs [aria-selected=true]')->dblclick();
        $page->locator('.tabRename')->fill('Draft rename');
        $keys->press('Escape');
        Expect::locator($page->locator('#terminalTabs [aria-selected=true]'))->toHaveText('Build');
        self::assertSame(0, $page->locator('#terminalTabs .activateTerminal svg, #renameConsole, #console > footer')->count());
        self::assertTrue($page->evaluate("document.querySelector('#console > header').getBoundingClientRect().height <= 31"));
        self::assertSame(2, $page->locator('#console > header .terminalModes button')->count());
        $keys->type('pw');
        $keys->press('Tab');
        $text->toContainText('pwd');
        $keys->press('Enter');
        $text->toContainText('/scratch/examples');
        $keys->type('cd /');
        $keys->press('Enter');
        $page->waitForSelector('.terminalView:visible .workspaceScreen[aria-busy=false]');
        $keys->type('draft');
        $page->click('#splitRight');
        $keys->type('ls -la');
        $keys->press('Enter');
        $text->toContainText('scratch/');
        $page->click('#splitDown');
        Expect::locator($page->locator('.terminalView:visible .terminalPane'))->toHaveCount(3);
        $page->click('#terminalFontUp');
        $page->waitForFunction(<<<'JS'
() => {
    const panes = [...document.querySelectorAll('.terminalView:not([hidden]) .xterm-rows')];
    return panes.length === 3 && panes.every(rows => getComputedStyle(rows).fontSize === '15px');
}
JS);
        self::assertSame('15', $page->evaluate("localStorage.getItem('fileMagician.terminalFontSize')"));
        $page->click('#terminalFontDown');
        $page->waitForFunction("getComputedStyle(document.querySelector('.terminalView:not([hidden]) .focused .xterm-rows')).fontSize === '14px'");
        $keys->type('cat');
        $keys->press('Control+u');
        $keys->type('pwd');
        $keys->press('ArrowLeft');
        $keys->press('Backspace');
        $keys->type('w');
        $text->toContainText('pwd');
        $keys->press('Control+c');
        $text->toContainText('^C');
        $keys->type('ls');
        $keys->press('Enter');
        $text->toContainText('scratch/');
        $keys->press('ArrowUp');
        $keys->press('Control+a');
        $keys->type('help ');
        $text->toContainText('help ls');
        $keys->press('Control+c');
        $page->click('#terminalHelp');
        Expect::locator($page->locator('#terminalShortcuts'))->toBeVisible();
        $keys->press('Escape');
        $page->click('#closePane')->click('#closePane');
        $text->toContainText('draft');
        $page->click('#minimizeConsole');
        Expect::locator($page->locator('#console'))->toBeHidden();
        $page->click('#consoleButton');
        $text->toContainText('draft');
        $page->setViewportSize(390, 800);
        $page->waitForSelector('#terminalMore');
        self::assertTrue($page->evaluate('document.querySelector("#console > header").scrollWidth <= innerWidth'));
        $page->click('#terminalMore');
        $page->click('#terminalOverflow #terminalFontUp');
        $page->waitForFunction("getComputedStyle(document.querySelector('.terminalView:not([hidden]) .focused .xterm-rows')).fontSize === '15px'");
        $keys->press('Control+0');
        $page->waitForFunction("getComputedStyle(document.querySelector('.terminalView:not([hidden]) .focused .xterm-rows')).fontSize === '14px'");
        $page->setViewportSize(1280, 800);
        $page->click('.terminalTab:last-child .closeTerminalTab');
        $text->toContainText('sales.xlsx');
    }

    /** Check the exported data as well as what remains selectable on the canvas. */
    private function imageLayers(\Playwright\Page\PageInterface $editor): void
    {
        $image = $this->folder . '/sample.png';
        $hash = hash_file('sha256', $image);
        $editor->click('[data-inspector="size"]')->click('#flip')->click('#rotate');
        $editor->click('[data-library="text"]');
        $editor->click('#libraryAdd');
        $editor->locator('#caption')->fill('Test');
        $editor->locator('#draftFont')->selectOption('Georgia');
        $editor->click('#draftBold')->click('#draftItalic')->click('#draftUnderline')->click('#watermark');
        $editor->click('[data-library="shapes"]');
        foreach (['Rectangle','Triangle','Ellipse','Line','Arrow'] as $shape) {
            $editor->click('[data-shape="' . $shape . '"]');
            Expect::locator($editor->locator('#layers .selected'))->toContainText($shape);
        }
        $layers = Expect::locator($editor->locator('#layers > div'));
        $selection = Expect::locator($editor->locator('#layers .selected'));
        $primary = $editor->evaluate('/Mac|iPhone|iPad/.test(navigator.platform) ? "Meta" : "Control"');
        $editor->click('#layers button[aria-label="Rectangle"]');
        $editor->click('#layers button[aria-label="Triangle"]', ['modifiers'=>['Shift']]);
        $selection->toHaveCount(2);
        $editor->click('#layers button[aria-label="Triangle"]', ['modifiers'=>[$primary]]);
        $selection->toHaveCount(1);
        $editor->click('#layers button[aria-label="Arrow"]', ['modifiers'=>[$primary]]);
        $editor->click('#layers button[aria-label="Arrow"]', ['button'=>'right']);
        $editor->click('#layerMenu [data-layer-action="imageGroup"]');
        $layers->toHaveCount(7);
        $selection->toHaveText('Group');
        $editor->click('#layers button[aria-label="Group"]', ['button'=>'right']);
        $editor->click('#layerMenu [data-layer-action="imageUngroup"]');
        $layers->toHaveCount(8);
        $selection->toHaveCount(2);
        $editor->click('#layers button[aria-label="Rectangle"]');
        $editor->click('#layers button[aria-label="Arrow"]', ['modifiers'=>[$primary]]);
        $editor->keyboard()->press($primary . '+Alt+g');
        $layers->toHaveCount(7);
        $editor->keyboard()->press($primary . '+Alt+Shift+G');
        $layers->toHaveCount(8);
        $editor->click('#undo');
        $layers->toHaveCount(7);
        $editor->click('#redo');
        $layers->toHaveCount(8);
        $editor->click('#layers button[aria-label="Arrow"]');
        $editor->click('#duplicate');
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(9);
        $editor->click('#lower')->click('#raise')->click('#removeLayer');
        $editor->locator('#overlayFile')->setInputFiles([$image]);
        Expect::locator($editor->locator('#layers'))->toContainText('Overlay');
        $editor->click('#layers div:first-child button:nth-child(2)');
        $svg = $this->home . '/art.svg';
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="30"><rect width="10" height="8" fill="red"/><circle cx="24" cy="16" r="8"/></svg>');
        $editor->locator('#svgFile')->setInputFiles([$svg]);
        Expect::locator($editor->locator('#layers .selected'))->toHaveText('SVG artwork');
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>throw 1</script></svg>');
        $editor->locator('#svgFile')->setInputFiles([$svg]);
        Expect::locator($editor->locator('#msg'))->toContainText('simple SVG');
        $box = $editor->locator('#canvas canvas')->first()->boundingBox();
        $editor->click('[data-inspector="tools"]');
        foreach (['Pen','Dashed','Highlighter'] as $brush) {
            $editor->click('#draw');
            $editor->locator('#brush')->selectOption($brush);
            $mouse = $editor->mouse();
            $mouse->move($box['x'] + 16, $box['y'] + 12);
            $mouse->down();
            $mouse->move($box['x'] + 170, $box['y'] + 25, ['steps'=>6]);
            $mouse->up();
            $editor->click('#selectTool');
            Expect::locator($editor->locator('#layers'))->toContainText($brush);
        }
        $editor->click('[data-inspector="export"]')->click('#saveProject');
        Expect::locator($editor->locator('#msg'))->toContainText('sample.fm.json');
        $project = $this->folder . '/sample.fm.json';
        $data = json_decode(file_get_contents($project),true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(13,$data['layers']);
        self::assertSame(['Grayscale'], $data['layers'][0]['effects']);
        self::assertSame('Georgia',$data['layers'][2]['fontFamily']);
        self::assertTrue($data['layers'][2]['underline']);
        self::assertFalse($data['layers'][8]['visible']);
        self::assertSame('Group', $data['layers'][9]['type']);
        self::assertSame(['Rect','Circle'], array_column($data['layers'][9]['objects'], 'type'));
        $editor->click('#saveProject');
        Expect::locator($editor->locator('#msg'))->toContainText('sample (1).fm.json');
        self::assertTrue($editor->evaluate(<<<'JS'
async () => {
    // Capture the download in memory to verify the generated vector file.
    let output;
    const original = HTMLAnchorElement.prototype.click;
    const create = URL.createObjectURL;
    URL.createObjectURL = blob => { output = blob.text(); return create(blob); };
    HTMLAnchorElement.prototype.click = () => {};
    try {
        document.querySelector('#exportSvg').click();
        if (!output) return false;
        const doc = new DOMParser().parseFromString(await output,'image/svg+xml');
        return doc.documentElement.localName === 'svg' && !!doc.querySelector('path') && !!doc.querySelector('image');
    } finally {
        HTMLAnchorElement.prototype.click = original;
        URL.createObjectURL = create;
    }
}
JS));
        $editor->click('#undo');
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(12);
        $editor->click('[data-inspector="export"]');
        $editor->locator('#projectFile')->setInputFiles([$project]);
        $editor->click('.decision [aria-label="Open project"]');
        Expect::locator($editor->locator('#layers > div'))->toHaveCount(13);
        $editor->click('#layers div:first-child button:first-child');
        Expect::locator($editor->locator('#layers .selected'))->toContainText('Highlighter');
        self::assertSame($hash, hash_file('sha256',$image));
        $editor->setViewportSize(390,750);
        $editor->waitForSelector('#toggleExplorer[aria-expanded=false]');
        Expect::locator($editor->locator('#sidebarResize'))->toBeHidden();
        $editor->click('#toggleExplorer');
        Expect::locator($editor->locator('#hideTools'))->toBeInViewport();
        self::assertTrue($editor->evaluate(<<<'JS'
() => {
    const tools = document.querySelector('#tools').getBoundingClientRect();
    const bar = document.querySelector('#metadata').getBoundingClientRect();
    return tools.left === 0 && tools.bottom <= bar.top && bar.bottom <= innerHeight;
}
JS));
        $editor->click('#hideTools');
        Expect::locator($editor->locator('#canvas'))->toBeInViewport();
        $editor->click('#toggleInspector');
        Expect::locator($editor->locator('#inspector #layers'))->toBeInViewport();
        Expect::locator($editor->locator('#tools'))->toBeHidden();
    }

    private function documents(): void
    {
        $dir = $this->folder . '/examples/';
        file_put_contents($dir . 'notes.md', "# Title\n\n**Hello**\n\n<img src=x onerror=alert(1)>\n\n[Bad](javascript:alert(1))");
        file_put_contents($dir . 'items.csv', "Name,ID\r\n\"Tea, green\",001\r\n");
        file_put_contents($dir . 'large.csv', str_repeat("a,b\n", 5001) . "last,row\n");
        $this->zip($dir . 'draft.docx', [
            'word/document.xml'=>'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>First paragraph</w:t></w:r></w:p></w:body></w:document>'
        ]);
        $this->zip($dir . 'sales.xlsx', [
            '[Content_Types].xml'=>'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
            'xl/workbook.xml'=>'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Items" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels'=>'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml'=>'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="str"><v>Stock</v></c></row></sheetData></worksheet>'
        ]);
    }

    /** A second, local origin serving a harmless interactive page with no shell. */
    private function terminalFixture(): string
    {
        $router = $this->home . '/provider.php';
        file_put_contents($router, <<<'HTML'
<!doctype html><title>Test provider</title>
<input aria-label="Sample input">
<script>document.body.dataset.ready = 'yes'</script>
HTML);
        return str_replace('127.0.0.1', 'localhost', $this->server(router:$router)->url);
    }

    private function workspaceTools(string $provider): void
    {
        $page = $this->page;
        $dir = $this->folder . '/examples/';
        $page->click('[data-path="scratch/examples/notes.md"]');
        Expect::locator($page->locator('#livePreview h1'))->toHaveText('Title');
        Expect::locator($page->locator('#livePreview strong'))->toHaveText('Hello');
        Expect::locator($page->locator('#livePreview img, #livePreview a'))->toHaveCount(0);
        $page->click('.editor:visible');
        $page->keyboard()->press('ControlOrMeta+a');
        $page->keyboard()->press('Backspace');
        $page->keyboard()->insertText('## Live preview');
        Expect::locator($page->locator('#livePreview h2'))->toHaveText('Live preview');
        $page->click('#saveTab');
        $page->waitForSelector('.tab.active:not(.unsaved)');
        self::assertSame('## Live preview',file_get_contents($dir . 'notes.md'));
        $page->click('[data-path="scratch/examples/items.csv"]');
        $cell = $page->locator('#livePreview [aria-label="A2"]');
        Expect::locator($cell)->toBeVisible();
        self::assertSame('Tea, green', $cell->inputValue());
        $cell->fill('Milk, fresh');
        $page->click('#saveTab');
        $page->waitForSelector('.tab.active:not(.unsaved)');
        self::assertSame("Name,ID\r\n\"Milk, fresh\",001\r\n", file_get_contents($dir . 'items.csv'));
        $page->click('[data-path="scratch/examples/large.csv"]');
        Expect::locator($page->locator('#livePreview'))->toContainText('5,000 rows');
        Expect::locator($page->locator('#livePreview textarea'))->toHaveCount(0);
        self::assertStringEndsWith("last,row\n", file_get_contents($dir . 'large.csv'));
        foreach (['draft.docx'=>'First paragraph','sales.xlsx'=>'Stock'] as $name=>$content) {
            $before = hash_file('sha256',$dir . $name);
            $page->click('[data-path="scratch/examples/' . $name . '"]');
            Expect::locator($page->locator('.office'))->toContainText($content);
            $page->click('.office button.primary');
            $field = $page->locator('.officeDraft textarea')->first();
            $field->fill('New value');
            $page->click('.officeDraft button.primary');
            Expect::locator($page->locator('.officeDraft'))->toHaveCount(0);
            $copy = str_replace('.', '-edited.', $name);
            self::assertFileExists($dir . $copy);
            self::assertSame($before, hash_file('sha256', $dir . $name));
            $page->click('[data-path="scratch/examples/' . $copy . '"]');
            Expect::locator($page->locator('.office'))->toContainText('New value');
        }
        $page->click('#consoleButton');
        $keyboard = $page->keyboard();
        Expect::locator($page->locator('#transcript .xterm'))->toBeVisible();
        Expect::locator($page->locator('#console input'))->toHaveCount(0);
        foreach (['touch "local test.txt"'=>'Created /scratch/examples/local test.txt',
                  'cp "local test.txt" sample.txt'=>'Copied to /scratch/examples/sample.txt',
                  'cat sample.txt'=>'(empty file)', 'cd ..'=>'/scratch', 'cd examples'=>'/scratch/examples',
                  'cat missing.txt'=>'/scratch/examples/missing.txt', 'git status'=>'requires a shell',
                  'ls -la'=>'sales.xlsx'] as $line=>$result) {
            $keyboard->type($line);
            $keyboard->press('Enter');
            $page->waitForSelector('.workspaceScreen[aria-busy=false]');
            Expect::locator($page->locator('#transcript'))->toContainText($result);
        }
        self::assertFileExists($dir . 'local test.txt');
        self::assertFileExists($dir . 'sample.txt');
        Expect::locator($page->locator('#transcript'))->toContainText('sales.xlsx');
        $page->click('#profileButton')->click('#modeSwitch');
        $page->click('.focused .xterm-screen');
        $this->terminalLayout();
        $frame = $page->locator('#console iframe');
        Expect::locator($frame)->toHaveCount(0);
        $page->click('#systemMode');
        self::assertSame($provider, $frame->getAttribute('src'));
        Expect::locator($page->locator('#terminalFontUp'))->toBeDisabled();
        $sample = $page->frameLocator('#console iframe')->locator('body[data-ready=yes] input');
        $sample->fill('draft');
        $page->click('#expandConsole');
        Expect::locator($page->locator('#console.expanded'))->toBeVisible();
        $page->click('#expandConsole');
        Expect::locator($page->locator('#console.expanded'))->toHaveCount(0);
        $page->click('#workspaceMode');
        Expect::locator($page->locator('#terminalFontUp'))->toBeEnabled();
        Expect::locator($frame)->toBeHidden();
        Expect::locator($page->locator('#transcript'))->toContainText('sales.xlsx');
        $page->click('#systemMode');
        self::assertSame('draft', $sample->inputValue());
        $page->click('#closeConsole');
        Expect::locator($frame)->toHaveCount(0);
        $page->click('#profileButton')->click('#configureTools');
        $page->locator('#databaseUrl')->fill('javascript:alert(1)');
        $page->click('#hosting .primary');
        Expect::locator($page->locator('#hosting [role=alert]'))->toContainText('HTTPS');
        $page->locator('#databaseUrl')->fill('https://db.example.test/adminer.php');
        $page->locator('#terminalUrl')->fill('http://localhost:7777/');
        $page->click('#hosting .primary');
        self::assertSame('https://db.example.test/adminer.php', $page->locator('#databaseLink')->getAttribute('href'));
        self::assertSame('http://localhost:7777/', $page->locator('#terminalLink')->getAttribute('href'));
        self::assertSame($provider, $page->locator('#providerLink')->getAttribute('href'));
    }
}
