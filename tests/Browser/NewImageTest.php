<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class NewImageTest extends SiteTest
{
    public static function saveModes(): array
    {
        return ['local'=>[false], 'live'=>[true]];
    }

    #[DataProvider('saveModes')]
    public function testCreatesAndSavesAnExactSizePlaceholderFromTheTitlebar(bool $live): void
    {
        $app = $this->unpack();
        $options = ['FM_TEST_ROOT'=>$app];
        if ($live) $options['FILEMAGICIAN_SAVE_MODE'] = 'review';
        $site = $this->server($options, router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $workspace = $browser->newPage();
            $workspace->goto($site->url . '?open=scratch');
            $workspace->locator('#inputEmail')->fill(self::EMAIL);
            $workspace->locator('#inputPassword')->fill($this->password);
            $workspace->click('[name=signin]');
            $editor = $workspace->waitForPopup(fn() => $workspace->click('#sidebarImageEditor'));
            $editor->setDefaultTimeout(7000);
            $editor->emulateMedia(['reducedMotion'=>'reduce']);
            $editor->waitForSelector('#canvas:visible');
            self::assertTrue($editor->locator('#newCanvasPanel')->isHidden());
            self::assertStringContainsString('1200 × 628',$editor->locator('#details')->textContent());
            self::assertSame($site->url . 'image/new', $editor->url());
            $editor->setViewportSize(390, 680);
            self::assertTrue($editor->locator('.studioBar')->evaluate(
                'bar => bar.scrollWidth <= innerWidth && [...bar.querySelectorAll(".studioModes button")].length === 3'
            ));
            $editor->click('#newCanvas');
            self::assertTrue($editor->locator('#newCanvasPanel')->evaluate(<<<'JS'
                async panel => {
                    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                    const bounds = panel.getBoundingClientRect();
                    return panel.classList.contains('inlinePanel') && bounds.left >= 0
                        && bounds.right <= innerWidth && bounds.height < innerHeight / 2;
                }
                JS));
            $editor->setViewportSize(1280, 800);
            self::assertTrue($editor->locator('#newCanvasForm [value=transparent]')->isChecked());
            $swatch = $editor->locator('#newCanvasForm [type=color]')->boundingBox();
            self::assertEqualsWithDelta($swatch['width'], $swatch['height'], 0.1);
            self::assertLessThanOrEqual(28.1, $swatch['width']);
            self::assertStringContainsString('conic-gradient', $editor->locator('[data-background-swatch=transparent]')
                ->evaluate('swatch => getComputedStyle(swatch).backgroundImage'));
            if ($live) $editor->click('#newCanvasForm label:has([value=white]) > span');
            $editor->locator('#newCanvasForm [name=width]')->fill('640');
            $editor->locator('#newCanvasForm [name=height]')->fill('360');
            $editor->locator('#newCanvasForm [name=label]')->check();
            $editor->click('#newCanvasForm button[type=submit]');
            $editor->waitForSelector('#canvas:visible');
            if (!$live) {
                self::assertTrue($editor->evaluate(<<<'JS'
                    () => {
                        const canvas = document.querySelector('#canvas');
                        const light = getComputedStyle(canvas).backgroundImage;
                        document.documentElement.dataset.mode = 'dark';
                        const dark = getComputedStyle(canvas).backgroundImage;
                        const swatch = document.querySelector('[data-background-swatch=transparent]');
                        return dark !== light && dark === getComputedStyle(swatch).backgroundImage;
                    }
                    JS));
            }
            $editor->click('#saveImage');
            $editor->waitForSelector('#saveCanvasPanel[open]');
            self::assertTrue($editor->locator('#saveCanvasPanel')->evaluate(
                'panel => panel.classList.contains("inlinePanel") && panel.offsetHeight < innerHeight / 2'
            ));
            $editor->keyboard()->press('Escape');
            $editor->waitForSelector('#saveCanvasPanel[hidden]', ['state'=>'attached']);
            self::assertSame('saveImage', $editor->evaluate('document.activeElement.id'));
            $editor->click('#saveImage');
            $folder = $editor->locator('#saveCanvasForm [name=folder]');
            self::assertSame('', $folder->inputValue());
            $folder->fill('scratch');
            $editor->click('#saveCanvasForm button[type=submit]');
            $editor->waitForFunction('() => document.querySelector("#imageName").textContent.startsWith("scratch/")
                || !document.querySelector("#saveCanvasError").hidden');
            self::assertSame('scratch/placeholder-640x360.png', $editor->locator('#imageName')->textContent(),
                $editor->locator('#saveCanvasError')->textContent());
            $file = $this->workspace . '/scratch/placeholder-640x360.png';
            $savedUrl = $site->url . 'image/scratch/placeholder-640x360.png';
            self::assertSame($savedUrl, $editor->url());
            $editor->reload();
            $editor->waitForSelector('#layers button[aria-label^=Dimensions]');
            self::assertSame($savedUrl, $editor->url());
            $editor->click('#tools [data-shape=Rectangle]');
            $editor->click('#saveImage');
            $editor->waitForSelector($live ? ':text-is("Staged image updated in the Publish queue.")' : ':text-is("Image saved.")');
            $editor->reload();
            $editor->waitForSelector('#layers button[aria-label^=Rectangle]');
            $recent = $workspace->context()->newPage();
            $recent->goto($site->url . 'server/changes');
            $open = $recent->getByRole('link', ['name'=>'Open in Image Editor']);
            $open->waitFor();
            self::assertSame('/image/scratch/placeholder-640x360.png', $open->getAttribute('href'));
            self::assertSame(1, $open->count());
            $reopened = $recent->waitForPopup(fn() => $open->click());
            $reopened->waitForSelector('#layers button[aria-label^=Rectangle]');
            $reopened->close();
            $recent->close();
            if ($live) {
                self::assertFileDoesNotExist($file);
                $workspace->click('#explorerMore');
                $workspace->click('#reviewPublish');
                $workspace->waitForSelector('#editorWorkflowBody strong:text-is("scratch/placeholder-640x360.png")');
                $workspace->getByRole('button', ['name'=>'Publish to live site'])->click();
                $workspace->waitForSelector('#editorWorkflowBody :text-is("No staged changes.")');
                $editor->reload();
                $editor->waitForSelector('#layers button[aria-label^=Rectangle]');
            }
            self::assertSame([640, 360, IMAGETYPE_PNG], array_slice(getimagesize($file), 0, 3));
            $pixel = $editor->evaluate(<<<'JS'
                async () => {
                    const image = new Image();
                    image.src = '/api/download?preview=1&id=scratch%2Fplaceholder-640x360.png';
                    await image.decode();
                    const canvas = document.createElement('canvas');
                    canvas.width = canvas.height = 1;
                    const context = canvas.getContext('2d');
                    context.drawImage(image, 0, 0);
                    return [...context.getImageData(0, 0, 1, 1).data];
                }
                JS);
            self::assertSame($live ? [255, 255, 255, 255] : [0, 0, 0, 0], $pixel);
            if (!$live) {
                $editor->click('[data-inspector=size]');
                $editor->click('#editCanvasBackground');
                $editor->locator('#canvasBackgroundForm [type=color]')->fill('#228866');
                $editor->click('#canvasBackgroundForm button[type=submit]');
                $editor->waitForSelector('#layers button[aria-label=Background]');
                $editor->click('#undo');
                $editor->waitForSelector('#layers button[aria-label=Background]', ['state'=>'detached']);

                for ($index = 0; $index < 12; $index++) $editor->click('#tools [data-shape=Rectangle]');
                self::assertTrue($editor->locator('#layers')->evaluate(
                    'layers => layers.clientHeight > 240 && layers.children.length === 14'
                ));
                $editor->click('[data-inspector=export]');
                $editor->click('#optimize');
                $editor->waitForSelector('#optimizer.inlinePanel[open]');
                $editor->waitForSelector('#exportDownload:enabled');
                $editor->click('#closeOptimizer');
                $editor->waitForSelector('#optimizer[hidden]', ['state'=>'attached']);
                $editor->click('#toggleInspector');
                $editor->waitForSelector('#inspector[hidden]', ['state'=>'attached']);
                $editor->click('.studioBar #draw');
                $editor->waitForSelector('#brushPresets:visible');
                self::assertSame(12, $editor->locator('#brushPresets > button')->count());
                self::assertTrue($editor->locator('#brushPresets')->evaluate(<<<'JS'
                    row => [...row.querySelectorAll('button')].every(button => {
                        const icon = button.querySelector('svg');
                        return getComputedStyle(button).borderTopWidth === '0px'
                            && button.offsetWidth > button.offsetHeight
                            && icon.getBoundingClientRect().width > 30;
                    })
                    JS));
                $flat = $editor->getByRole('button', ['name'=>'Flat, 10 px']);
                self::assertSame('butt', $flat->locator('svg')->getAttribute('stroke-linecap'));
                $flat->click();
                self::assertSame('Flat', $editor->locator('#brush')->inputValue());
                $dashDot = $editor->getByRole('button', ['name'=>'Dash-dot, 4 px']);
                self::assertSame('9 7 0 7', $dashDot->locator('svg line')->getAttribute('stroke-dasharray'));
                $dashDot->click();
                self::assertSame('Dash-dot', $editor->locator('#brush')->inputValue());
                $dotted = $editor->getByRole('button', ['name'=>'Dotted, 4 px']);
                self::assertSame('0 7', $dotted->locator('svg line')->getAttribute('stroke-dasharray'));
                $dotted->click();
                self::assertSame('Dotted', $editor->locator('#brush')->inputValue());
                self::assertSame('4', $editor->locator('#brushSize')->inputValue());
                $highlighter = $editor->getByRole('button', ['name'=>'Highlighter, 18 px']);
                self::assertSame('18', $highlighter->locator('svg line')->getAttribute('stroke-width'));
                self::assertSame('0.4', $highlighter->locator('svg line')->getAttribute('stroke-opacity'));
                $highlighter->click();
                self::assertSame('18', $editor->locator('#brushSize')->inputValue());
                self::assertTrue($editor->evaluate(<<<'JS'
                    () => {
                        const draw = document.querySelector('#draw');
                        const title = document.querySelector('#newCanvas');
                        return draw.getBoundingClientRect().height === title.getBoundingClientRect().height
                            && draw.querySelector('svg').getBoundingClientRect().width
                            === title.querySelector('svg').getBoundingClientRect().width;
                    }
                    JS));
                $box = $editor->locator('#canvas .upper-canvas')->boundingBox();
                $mouse = $editor->mouse();
                $mouse->move($box['x'] + $box['width']/4, $box['y'] + $box['height']/4);
                $mouse->down();
                $mouse->move($box['x'] + $box['width']/2, $box['y'] + $box['height']/3, ['steps'=>6]);
                $mouse->up();
                $editor->waitForSelector('#layers button[aria-label=Highlighter]');
                $editor->click('[data-inspector=size]');
                $editor->click('#editCanvasBackground');
                $editor->click('#canvasBackgroundForm label:has([value=white]) > span');
                $editor->click('#canvasBackgroundForm button[type=submit]');
                $editor->click('[data-inspector=tools]');
                $editor->click('#crop');
                $box = $editor->locator('#canvas .upper-canvas')->boundingBox();
                $mouse->move($box['x'] + $box['width']/4, $box['y'] + $box['height']/4);
                $mouse->down();
                $mouse->move($box['x'] + $box['width']*3/4, $box['y'] + $box['height']*3/4, ['steps'=>6]);
                $mouse->up();
                $editor->waitForSelector('#details:has-text("640 × 360")');
                self::assertSame('320', $editor->locator('#cropWidth')->inputValue());
                self::assertSame('180', $editor->locator('#cropHeight')->inputValue());
                $mouse->move($box['x'] + $box['width']/2, $box['y'] + $box['height']/2);
                $mouse->down();
                $mouse->move($box['x'] + $box['width']*.4, $box['y'] + $box['height']*.6, ['steps'=>6]);
                $mouse->up();
                $left = (int) $editor->locator('#cropX')->inputValue();
                self::assertEqualsWithDelta(96, $left, 1);
                self::assertEqualsWithDelta(126, (int) $editor->locator('#cropY')->inputValue(), 1);
                $mouse->move($box['x'] + $box['width']*.65, $box['y'] + $box['height']*.85);
                $mouse->down();
                $mouse->move($box['x'] + $box['width']*.75, $box['y'] + $box['height']*.9, ['steps'=>6]);
                $mouse->up();
                $height = (int) $editor->locator('#cropHeight')->inputValue();
                self::assertEqualsWithDelta(384, (int) $editor->locator('#cropWidth')->inputValue(), 2);
                self::assertEqualsWithDelta(198, $height, 2);
                $editor->keyboard()->press('ArrowRight');
                self::assertSame((string)($left + 1), $editor->locator('#cropX')->inputValue());
                $editor->locator('#cropWidth')->fill('380');
                self::assertSame((string)($left + 1), $editor->locator('#cropX')->inputValue());
                $editor->locator('#cropWidth')->press('Enter');
                $editor->waitForSelector("#details:has-text('380 × $height')");
                $editor->click('#undo');
                $editor->waitForSelector('#details:has-text("640 × 360")');
                $editor->click('#crop');
                $editor->locator('#cropWidth')->fill('200');
                $editor->locator('#cropWidth')->press('Escape');
                $editor->waitForSelector('#cropSettings[hidden]', ['state'=>'attached']);
                $editor->waitForSelector('#details:has-text("640 × 360")');
                foreach ([
                    ['Rectangle', 150, 100], ['Ellipse', 140, 98], ['Rounded rectangle', 120, 98], ['Square', 96, 96],
                    ['Diamond', 94, 94], ['Triangle', 92, 92], ['Hexagon', 90, 90], ['Star', 88, 88],
                    ['Heart', 80, 80], ['Circle', 72, 72],
                ] as [$shape, $w, $h]) {
                    $editor->click('.studioBar #crop');
                    $preset = $editor->locator('#cropSettings')->getByRole('button', ['name'=>$shape, 'exact'=>true]);
                    self::assertSame('true', $preset->locator('svg')->getAttribute('aria-hidden'));
                    self::assertSame('0px', $preset->evaluate('button => getComputedStyle(button).borderTopWidth'));
                    $preset->click();
                    self::assertSame('true', $preset->getAttribute('aria-pressed'));
                    $editor->locator('#cropWidth')->fill((string)$w);
                    if ($w !== $h) $editor->locator('#cropHeight')->fill((string)$h);
                    self::assertSame((string)$h, $editor->locator('#cropHeight')->inputValue());
                    $editor->click('#cropSettings button[type=submit]');
                    $editor->waitForSelector("#details:has-text('$w × $h')");
                }
                $editor->click('#undo');
                $editor->waitForSelector('#details:has-text("80 × 80")');
                $editor->click('#redo');
                $editor->waitForSelector('#details:has-text("72 × 72")');
                $editor->click('#saveImage');
                $editor->waitForSelector(':text-is("Image saved.")');
                self::assertSame([72, 72], array_slice(getimagesize($file), 0, 2));
                $editor->reload();
                $editor->waitForSelector('#details:has-text("72 × 72")');
                self::assertSame([0, 255], $editor->evaluate(<<<'JS'
                    async () => {
                        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                        const canvas = document.querySelector('#canvas .lower-canvas');
                        const ctx = canvas.getContext('2d');
                        return [ctx.getImageData(0, 0, 1, 1).data[3],
                            ctx.getImageData(Math.floor(canvas.width / 2), Math.floor(canvas.height / 2), 1, 1).data[3]];
                    }
                    JS));
                self::assertSame([0, 255], $editor->evaluate(<<<'JS'
                    async () => {
                        const image = new Image();
                        image.src = '/api/download?preview=1&id=scratch%2Fplaceholder-640x360.png';
                        await image.decode();
                        const canvas = document.createElement('canvas');
                        canvas.width = canvas.height = 72;
                        const ctx = canvas.getContext('2d');
                        ctx.drawImage(image, 0, 0);
                        return [ctx.getImageData(0, 0, 1, 1).data[3], ctx.getImageData(36, 36, 1, 1).data[3]];
                    }
                    JS));
                $editor->click('#tools [data-shape=Rectangle]');
                $new = $editor->waitForPopup(fn() => $editor->click('#newCanvas'));
                $new->waitForSelector('#canvas:visible');
                self::assertTrue($new->locator('#newCanvasPanel')->isHidden());
                self::assertSame($site->url . 'image/new', $new->url());
                self::assertTrue($editor->locator('body')->evaluate("body => body.hasAttribute('data-unsaved')"));
            }
            self::assertSame([], $editor->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
