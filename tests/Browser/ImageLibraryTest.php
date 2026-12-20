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
            $this->checkCenteredZoom($page);
            $fitted = $page->locator('#zoomLevel')->textContent();
            $page->click('#zoomIn');
            self::assertNotSame($fitted,$page->locator('#zoomLevel')->textContent());
            $page->click('#zoomFit');
            Expect::locator($page->locator('#zoomLevel'))->toHaveText($fitted);
            $page->click('[data-inspector="size"]');
            $page->locator('#canvasWidth')->fill('256');
            Expect::locator($page->locator('#canvasHeight'))->toHaveValue('256');
            $page->click('#canvasResize button[type="submit"]');
            Expect::locator($page->locator('#canvasDimensions'))->toHaveText('256 × 256 px');
            $page->click('#undo');
            Expect::locator($page->locator('#canvasWidth'))->toHaveValue('512');
            $page->click('[data-inspector="create"]');
            $page->click('#createText');
            Expect::locator($page->locator('#textComposer'))->toBeVisible();
            $page->click('#cancelTextComposer');
            $page->click('[data-browse-assets="shapes"]');
            $results = $page->locator('#libraryResults');
            Expect::locator($page->locator('#tools .libraryHeading'))->toHaveCount(0);
            Expect::locator($page->locator('#tools [data-shape-finish="all"]'))->toHaveAttribute('aria-pressed','true');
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
            $action = $page->locator('.libraryFilters > #libraryAdd');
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
            $page->click('[data-shape-finish="tinted"]');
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
            $page->click('#ungroup');
            Expect::locator($page->locator('#layers'))->toContainText('A closer look');
            $page->click('[data-inspector="export"]')->click('#saveProject');
            Expect::locator($page->locator('#msg'))->toContainText('sample.fm.json');
            $project = json_decode(file_get_contents($this->workspace . '/sample.fm.json'),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame(32,$project['layers'][0]['grade']['warmth']);
            self::assertStringContainsString(',0.35)',$project['layers'][1]['fill']);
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
