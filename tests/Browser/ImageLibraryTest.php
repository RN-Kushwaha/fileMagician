<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class ImageLibraryTest extends SiteTest
{
    public static function browsers(): iterable
    {
        foreach (['chromium', 'firefox', 'webkit'] as $engine) yield $engine => [$engine];
    }

    #[DataProvider('browsers')]
    public function testLibraryOrganizesEditableAssetsAndKeepsImportsCompact(string $engine): void
    {
        copy(self::PROJECT . '/public/favicon-512x512.png', $this->workspace . '/sample.png');
        $site = $this->server();
        $env = [];
        if ($engine === 'firefox' && PHP_OS_FAMILY === 'Darwin') {
            $home = $this->home . '/firefox';
            mkdir($home . '/Library/Application Support/Firefox/Profiles', 0700, true);
            mkdir($home . '/Downloads', 0700);
            mkdir($home . '/Documents', 0700);
            $env = ['CFFIXED_USER_HOME'=>$home, 'PLAYWRIGHT_BROWSERS_PATH'=>getenv('PLAYWRIGHT_BROWSERS_PATH')
                ?: getenv('HOME') . '/Library/Caches/ms-playwright'];
        }
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000, env:$env));
        try {
            $browser = $driver->$engine()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1280, 800)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#profileButton');
            $page->goto($site->url . '?route=image&image=sample.png', ['waitUntil'=>'domcontentloaded']);
            $page->waitForSelector('#tools:not([disabled])');
            self::assertTrue($page->evaluate(<<<'JS'
() => {
    const tabs = [...document.querySelectorAll('.inspectorTabs button')];
    return tabs.map(button => button.dataset.inspector).join(' ') === 'properties grade size tools export' &&
        tabs.every(button => button.getAttribute('aria-label') === button.title &&
        button.querySelector('svg')?.getBoundingClientRect().width > 0 && button.offsetTop === tabs[0].offsetTop);
}
JS));
            $this->checkCenteredZoom($page);
            $fitted = $page->locator('#zoomLevel')->textContent();
            $page->click('#zoomIn');
            self::assertNotSame($fitted,$page->locator('#zoomLevel')->textContent());
            $page->click('#zoomFit');
            Expect::locator($page->locator('#zoomLevel'))->toHaveText($fitted);
            $page->click('[data-inspector="size"]');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const resize = document.querySelector('#canvasResize button[type=submit]');
                    const background = document.querySelector('#editCanvasBackground');
                    const rotate = document.querySelector('#rotate');
                    const size = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--toolbar-control-size'));
                    return [resize, background, rotate].every(button => button.offsetHeight === size)
                        && resize.offsetWidth + background.offsetWidth < resize.parentElement.clientWidth
                        && resize.offsetTop === background.offsetTop;
                }
                JS));
            $page->locator('#canvasWidth')->fill('256');
            Expect::locator($page->locator('#canvasHeight'))->toHaveValue('256');
            $page->click('#canvasResize button[type="submit"]');
            Expect::locator($page->locator('#canvasDimensions'))->toHaveText('256 × 256 px');
            $page->click('#undo');
            Expect::locator($page->locator('#canvasWidth'))->toHaveValue('512');
            $page->click('[data-library="text"]');
            $page->click('#libraryAdd');
            Expect::locator($page->locator('#textComposer'))->toBeVisible();
            $page->click('#cancelTextComposer');
            $page->click('[data-library="shapes"]');
            $results = $page->locator('#libraryResults');
            Expect::locator($page->locator('#tools .libraryHeading'))->toHaveCount(0);
            Expect::locator($page->locator('#libraryFinish'))->toHaveValue('all');
            self::assertTrue($page->locator('.assetLibrary')->evaluate(<<<'JS'
                library => {
                    const header = library.querySelector('.libraryHeader').getBoundingClientRect();
                    const filters = library.querySelector('.libraryFilters').getBoundingClientRect();
                    const results = library.querySelector('#libraryResults').getBoundingClientRect();
                    const tabs = library.querySelector('.libraryTabs').getBoundingClientRect();
                    const add = library.querySelector('#libraryAdd').getBoundingClientRect();
                    return header.top === tabs.top && tabs.top === add.top && header.bottom <= filters.top
                        && results.top - header.top < 65;
                }
                JS));
            self::assertTrue($page->locator('.assetLibrary')->evaluate(<<<'JS'
                library => {
                    const root = document.documentElement.style;
                    const original = root.getPropertyValue('--sidebar-width');
                    root.setProperty('--sidebar-width', '190px');
                    try {
                        const header = library.querySelector('.libraryHeader');
                        const filters = library.querySelector('.libraryFilters');
                        const tabs = [...library.querySelectorAll('.libraryTabs button')];
                        return header.scrollWidth === header.clientWidth && filters.scrollWidth === filters.clientWidth
                            && tabs.every(button => getComputedStyle(button.querySelector('span')).display === 'none'
                                && button.querySelector('svg').getBoundingClientRect().width > 0);
                    } finally {
                        if (original) root.setProperty('--sidebar-width', original);
                        else root.removeProperty('--sidebar-width');
                    }
                }
                JS));
            $page->click('[data-inspector="grade"]');
            $page->click('[aria-label="Decrease brightness"]');
            Expect::locator($page->locator('output[for="grade-brightness"]'))->toHaveText('-1%');
            $page->click('[aria-label="Increase brightness"]');
            Expect::locator($page->locator('output[for="grade-brightness"]'))->toHaveText('0%');
            $page->evaluate("window.testBeforeGrade = document.querySelector('#canvas .lower-canvas').toDataURL()");
            $page->locator('#grade-brightness')->fill('30');
            Expect::locator($page->locator('output[for="grade-brightness"]'))->toHaveText('30%');
            self::assertTrue($page->evaluate(<<<'JS'
async () => {
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    return document.querySelector('#canvas .lower-canvas').toDataURL() !== window.testBeforeGrade;
}
JS));
            $page->click('#undo');
            Expect::locator($page->locator('#grade-brightness'))->toHaveValue('0');
            $page->click('[data-grade-look="Warm"]');
            Expect::locator($page->locator('#grade-warmth'))->toHaveValue('32');
            $action = $page->locator('.libraryHeader > #libraryAdd');
            Expect::locator($action->locator('svg'))->toBeVisible();
            Expect::locator($action)->toHaveAttribute('aria-label','Add SVG shape');
            self::assertLessThanOrEqual(30, $action->boundingBox()['width']);
            self::assertSame('4px', $page->locator('#tools')->evaluate(
                'sidebar => getComputedStyle(sidebar).paddingInlineStart'
            ));
            $page->evaluate(<<<'JS'
() => document.addEventListener('click', event => {
    if (!event.target.matches('#tools input[type="file"]')) return;
    event.preventDefault();
    document.body.dataset.testFilePicker = event.target.id;
})
JS);
            $action->click();
            Expect::locator($page->locator('body'))->toHaveAttribute('data-test-file-picker','svgFile');
            self::assertGreaterThanOrEqual(300, $results->locator('.libraryItem')->count());
            $page->locator('#libraryFamily')->selectOption('Geometry');
            Expect::locator($results->locator('[aria-label="Add Trapezoid · Solid"]'))->toBeVisible();
            $page->locator('#libraryFinish')->selectOption('tinted');
            $page->click('[aria-label="Add Trapezoid"]');
            Expect::locator($page->locator('#layers .selected'))->toHaveText('Trapezoid');
            Expect::locator($page->locator('#fillStrength'))->toHaveValue('22');
            $page->locator('#fillStrength')->fill('35');
            $before = $page->locator('#layerDimensions')->textContent();
            $page->click('#growLayer');
            self::assertNotSame($before, $page->locator('#layerDimensions')->textContent());
            $page->locator('#canvas .upper-canvas')->click(['button'=>'right']);
            Expect::locator($page->locator('#layerMenu:popover-open [data-layer-action="properties"]'))->toBeVisible();
            $page->keyboard()->press('Escape');
            Expect::locator($page->locator('#layerMenu'))->toBeHidden();

            $page->click('[data-library="icons"]');
            Expect::locator($page->locator('#libraryFinish'))->toBeHidden();
            Expect::locator($action)->toHaveAttribute('aria-label','Add icon or image');
            foreach (['libraryIconFile','overlayFile'] as $field) {
                $action->click();
                $page->click('#libraryAddMenu:popover-open [data-library-file="' . $field . '"]');
                Expect::locator($page->locator('body'))->toHaveAttribute('data-test-file-picker',$field);
                Expect::locator($page->locator('#libraryAddMenu'))->toBeHidden();
            }
            self::assertGreaterThanOrEqual(500, $results->locator('.libraryItem')->count());
            $page->locator('#libraryFamily')->selectOption('Documents');
            Expect::locator($results->locator('[aria-label="Add Folder Archive"]'))->toBeVisible();
            $page->locator('#libraryFamily')->selectOption('Commerce');
            $page->click('[aria-label="Add Coins"]');
            Expect::locator($page->locator('#layers .selected'))->toHaveText('Coins');

            $page->click('[data-library="text"]');
            Expect::locator($action)->toHaveAttribute('aria-label','Add text');
            $action->click();
            self::assertSame('caption', $page->evaluate('document.activeElement.id'));
            Expect::locator($page->locator('#tools #textComposer'))->toBeVisible();
            Expect::locator($page->locator('#inspector #textComposer'))->toHaveCount(0);
            $page->locator('#caption')->fill('Left sidebar caption');
            $page->locator('#draftFont')->selectOption('Georgia');
            $page->click('#draftBold')->click('#addText');
            Expect::locator($page->locator('#textComposer'))->toBeHidden();
            Expect::locator($page->locator('#layerText'))->toHaveValue('Left sidebar caption');
            Expect::locator($page->locator('#font'))->toHaveValue('Georgia');
            Expect::locator($results->locator('.libraryPreset'))->toHaveCount(0);
            $page->click('[aria-label="Add Heading"]');
            Expect::locator($page->locator('#layerText'))->toHaveValue('Make a statement');
            $page->click('#saveTextPreset');
            Expect::locator($page->locator('#tools #libraryPresetForm'))->toBeVisible();
            $page->click('#cancelLibraryPreset');
            $page->click('[data-library="components"]');
            Expect::locator($action)->toHaveAttribute('aria-label','Save selection as component');
            $action->click();
            Expect::locator($page->locator('#libraryPresetForm'))->toBeVisible();
            $page->locator('#libraryPresetName')->fill('Caption from library');
            $page->click('#libraryPresetForm button[type="submit"]');
            Expect::locator($results->locator('[aria-label="Add Caption from library"]'))->toBeVisible();
            $page->locator('#libraryFamily')->selectOption('Typography');
            Expect::locator($results->locator('.libraryItem'))->toHaveCount(8);
            $page->click('[aria-label="Add Editorial headline"]');
            Expect::locator($page->locator('#layers .selected'))->toHaveText('Editorial headline');
            Expect::locator($page->locator('#msg .toastMessage:text-is("Editorial headline added.")'))->toHaveCount(0);
            $page->click('#ungroup');
            Expect::locator($page->locator('#layers'))->toContainText('A closer look');
            $page->click('[data-library="shapes"]');
            $page->locator('#libraryFamily')->selectOption('Lines');
            $linePresets = ['Thin line'=>[1, null], 'Medium line'=>[3, null], 'Thick line'=>[6, null],
                'Extra-thick line'=>[12, null], 'Dashed line'=>[2, [6, 4]], 'Dotted line'=>[2, [0, 5]],
                'Dash-dot line'=>[2, [6, 4, 0, 4]]];
            foreach ($linePresets as $label=>[$width, $dash]) {
                $button = $results->getByRole('button', ['name'=>'Add ' . $label, 'exact'=>true]);
                self::assertSame($dash === null ? null : implode(' ', $dash), $button->locator('svg')->getAttribute('stroke-dasharray'));
                $button->click();
                Expect::locator($page->locator('#layers .selected'))->toHaveText($label);
                Expect::locator($page->locator('#brushSize'))->toHaveValue((string)$width);
            }
            $page->locator('#libraryFamily')->selectOption('');
            foreach ([['Rectangle', 120, 160], ['Ellipse', 392, 350]] as [$name, $x, $y]) {
                $results->getByRole('button', ['name'=>'Add ' . $name, 'exact'=>true])->click();
                foreach (['X'=>$x, 'Y'=>$y] as $axis=>$position) {
                    $page->locator('#layer' . $axis)->fill((string)$position);
                    $page->locator('#layer' . $axis)->press('Tab');
                }
            }
            $page->locator('#libraryFamily')->selectOption('Connectors');
            $results->getByRole('button', ['name'=>'Add Straight connector', 'exact'=>true])->click();
            Expect::locator($page->locator('#connectorSettings'))->toBeVisible();
            $page->locator('#connectorStartHead')->selectOption('circle');
            $page->locator('#connectorEndHead')->selectOption('arrow');
            $page->click('#connectorAddBend');
            $artboard = $page->locator('#canvas .upper-canvas')->boundingBox();
            $move = static function (float $x, float $y) use ($page, $artboard): void {
                $page->mouse()->move($artboard['x'] + $x*$artboard['width']/512,
                    $artboard['y'] + $y*$artboard['height']/512, ['steps'=>5]);
            };
            foreach ([[256,256,256,220], [128,256,235,160], [384,256,277,350]] as [$x,$y,$nextX,$nextY]) {
                $move($x,$y);
                $page->mouse()->down();
                $move($nextX,$nextY);
                $page->mouse()->up();
            }
            $move(266.5,285);
            $page->mouse()->down();
            $page->mouse()->up();
            $move(266.5,285);
            $page->mouse()->down();
            $move(312,273);
            $page->mouse()->up();
            $page->click('#connectorAddBend');
            $page->click('#connectorAddBend');

            $results->getByRole('button', ['name'=>'Add Curved connector', 'exact'=>true])->click();
            Expect::locator($page->locator('#connectorPath'))->toHaveValue('curved');
            foreach ([[213.3,184.3,185,120], [128,256,235,160], [384,256,277,350]] as [$x,$y,$nextX,$nextY]) {
                $move($x,$y);
                $page->mouse()->down();
                $move($nextX,$nextY);
                $page->mouse()->up();
            }
            $page->locator('#connectorPath')->selectOption('straight');
            $page->locator('#connectorPath')->selectOption('curved');
            $page->click('#layers button[aria-label="Ellipse"]');
            $page->locator('#layerX')->fill('410');
            $page->locator('#layerX')->press('Tab');
            $page->click('[data-inspector="export"]')->click('#saveProject');
            Expect::locator($page->locator('#msg'))->toContainText('sample.fm.json');
            $project = json_decode(file_get_contents($this->workspace . '/sample.fm.json'),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame(32,$project['layers'][0]['grade']['warmth']);
            self::assertStringContainsString(',0.35)',$project['layers'][1]['fill']);
            $layers = array_column($project['layers'], null, 'label');
            foreach ($linePresets as $label=>[$width, $dash]) {
                self::assertSame($width, $layers[$label]['strokeWidth']);
                self::assertSame($dash, $layers[$label]['strokeDashArray'] ?? null);
            }
            $connector = $layers['Straight connector'];
            self::assertSame(['circle','arrow'], $connector['connector']['heads']);
            self::assertCount(6, $connector['points']);
            self::assertTrue(in_array(312, array_map(static fn($point) => (int)round($point['x']), $connector['points']), true));
            self::assertSame([
                ['id'=>$layers['Rectangle']['layerId'], 'side'=>'right'],
                ['id'=>$layers['Ellipse']['layerId'], 'side'=>'left'],
            ], $connector['connector']['links']);
            self::assertEqualsWithDelta(295, end($connector['points'])['x'], 2);
            $curve = $layers['Curved connector'];
            self::assertTrue($curve['connector']['curved']);
            self::assertEqualsWithDelta(-136, $curve['connector']['curves'][0][0]['y'], 2);
            self::assertSame($connector['connector']['links'], $curve['connector']['links']);
            $reopened = $page->context()->newPage();
            $reopened->goto($site->url . '?route=image&image=sample.fm.json');
            $reopened->click('#layers button[aria-label="Straight connector"]');
            Expect::locator($reopened->locator('#connectorEndHead'))->toHaveValue('arrow');
            $reopened->click('#layers button[aria-label="Curved connector"]');
            Expect::locator($reopened->locator('#connectorPath'))->toHaveValue('curved');
            $reopened->click('#layers button[aria-label="Ellipse"]');
            $reopened->locator('#layerX')->fill('385');
            $reopened->locator('#layerX')->press('Tab');
            $reopened->click('[data-inspector="export"]')->click('#saveProject');
            Expect::locator($reopened->locator('#msg'))->toContainText('sample (1).fm.json');
            $copy = json_decode(file_get_contents($this->workspace . '/sample (1).fm.json'),true,flags:JSON_THROW_ON_ERROR);
            $copiedLayers = array_column($copy['layers'],null,'label');
            foreach (['Straight connector','Curved connector'] as $label) {
                self::assertEqualsWithDelta(270, $copiedLayers[$label]['points'][array_key_last($copiedLayers[$label]['points'])]['x'], 2);
            }
            self::assertSame($curve['connector']['curves'], $copiedLayers['Curved connector']['connector']['curves']);
            $reopened->click('#layers button[aria-label="Curved connector"]');
            $reopened->click('#connectorAddBend');
            $reopened->click('#connectorAddBend');
            $reopened->click('#connectorRemoveBend');
            Expect::locator($reopened->locator('#connectorRemoveBend'))->toBeEnabled();
            $reopened->click('#connectorRemoveBend');
            Expect::locator($reopened->locator('#connectorRemoveBend'))->toBeDisabled();
            $reopened->close();
            $this->checkColorReplacement($page,$site->url);
            $page->setViewportSize(700, 750);
            $this->checkCenteredZoom($page);
            $page->setViewportSize(390, 750);
            $this->checkCenteredZoom($page);
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    private function checkCenteredZoom(\Playwright\Page\PageInterface $page): void
    {
        Expect::locator($page->locator('.studioBar #zoomControls'))->toHaveCount(0);
        self::assertTrue($page->locator('#metadata #zoomControls')->evaluate(<<<'JS'
controls => {
    const zoom = controls.getBoundingClientRect();
    const bar = controls.closest('footer');
    const footer = bar.getBoundingClientRect();
    return Math.abs((zoom.left + zoom.right) / 2 - (footer.left + footer.right) / 2) < 1
        && zoom.top >= footer.top && zoom.bottom <= footer.bottom && footer.bottom <= innerHeight
        && bar.querySelector('.footerBrand').getBoundingClientRect().right <= footer.right;
}
JS));
    }

    private function checkColorReplacement(\Playwright\Page\PageInterface $page, string $url): void
    {
        $chunk = static fn(string $type,string $data): string =>
            pack('N',strlen($data)) . $type . $data . pack('N',crc32($type . $data));
        $row = "\0" . str_repeat(hex2bin('d04030ff'),6) . str_repeat(hex2bin('da4231ff'),6) . str_repeat(hex2bin('0046c8ff'),6);
        file_put_contents($this->workspace . '/color-sample.png', "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR',pack('NNCCCCC',18,6,8,6,0,0,0)) . $chunk('IDAT',gzcompress(str_repeat($row,6))) . $chunk('IEND',''));
        $page->goto($url . '?route=image&image=color-sample.png');
        $page->waitForSelector('#tools:not([disabled])');
        $page->click('[data-inspector="grade"]');
        $pixel = fn(float $column) => $page->evaluate(<<<'JS'
async column => {
    await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
    const canvas = document.querySelector('#canvas .lower-canvas');
    return [...canvas.getContext('2d').getImageData(Math.floor(canvas.width * column), Math.floor(canvas.height / 2),1,1).data];
}
JS,$column);
        $canvas = $page->locator('#canvas .upper-canvas')->boundingBox();
        $sample = function () use ($page,$canvas): void {
            $page->click('#pickReplaceColor');
            $page->mouse()->click($canvas['x'] + $canvas['width'] / 6, $canvas['y'] + $canvas['height'] / 2);
            Expect::locator($page->locator('#replaceColorSource'))->toHaveValue('#d04030');
            Expect::locator($page->locator('#pickReplaceColor'))->toHaveAttribute('aria-pressed','false');
        };
        $sample();
        $page->locator('#replaceColorTarget')->fill('#22aa66');
        $page->locator('#replaceColorTolerance')->fill('0');
        $page->click('#applyReplaceColor');
        self::assertSame([34,170,102,255],$pixel(1/6));
        self::assertSame([218,66,49,255],$pixel(1/2));
        $sample();
        $page->locator('#replaceColorTolerance')->fill('10');
        $page->click('#applyReplaceColor');
        self::assertSame([44,172,103,255],$pixel(1/2));
        self::assertSame([0,70,200,255],$pixel(5/6));
        $page->click('#undo');
        Expect::locator($page->locator('#replaceColorTolerance'))->toHaveValue('0');
        self::assertSame([218,66,49,255],$pixel(1/2));
        $page->click('#redo');
        self::assertSame([44,172,103,255],$pixel(1/2));
        $page->click('[data-inspector="export"]')->click('#saveProject');
        Expect::locator($page->locator('#msg'))->toContainText('color-sample.fm.json');
        $page->goto($url . '?route=image&image=color-sample.fm.json');
        $page->waitForSelector('#tools:not([disabled])');
        $page->click('[data-inspector="grade"]');
        Expect::locator($page->locator('#replaceColorTarget'))->toHaveValue('#22aa66');
        Expect::locator($page->locator('#replaceColorTolerance'))->toHaveValue('10');
        self::assertSame([34,170,102,255],$pixel(1/6));
        $page->click('#resetReplaceColor');
        self::assertSame([208,64,48,255],$pixel(1/6));
    }
}
