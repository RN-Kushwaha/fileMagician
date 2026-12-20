<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class ImageUngroupTest extends SiteTest
{
    public function testPaintAppliesToMultipleLayersAndSurvivesUndo(): void
    {
        copy(self::PROJECT . '/public/favicon-512x512.png', $this->workspace . '/sample.png');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1500, 900)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=image&image=sample.png');
            $page->waitForSelector('#tools:not([disabled])');
            self::assertSame('Select', $page->locator('#selectTool')->textContent());
            self::assertFalse($page->locator('#rotate')->isVisible());
            $page->click('[data-inspector="size"]');
            self::assertTrue($page->locator('#rotate')->isVisible());
            $page->click('[data-library="components"]');
            $page->locator('#librarySearch')->fill('bar chart');
            $page->click('[aria-label="Add Bar chart"]');
            $page->click('#ungroup');
            $page->click('#layers button[aria-label="First bar"]');
            $page->locator('#fillColor')->fill('#00aa44');
            self::assertNotSame('#00aa44', $page->locator('#color')->inputValue());
            $page->locator('#color')->fill('#663399');
            self::assertSame('#00aa44', $page->locator('#fillColor')->inputValue());
            $page->locator('#fillStrength')->fill('40');
            $page->locator('#fillColor')->fill('#00bb55');
            self::assertSame('40', $page->locator('#fillStrength')->inputValue());
            $page->locator('#fillStrength')->fill('100');
            $primary = $page->evaluate('/Mac|iPhone|iPad/.test(navigator.platform) ? "Meta" : "Control"');
            $page->click('#layers button[aria-label="First bar"]');
            $page->click('#layers button[aria-label="Second bar"]', ['modifiers'=>[$primary]]);
            self::assertTrue($page->locator('#fillColor')->isVisible());
            $page->locator('#fillColor')->fill('#ff3300');
            self::assertSame(2, $page->locator('#layers .selected')->count());
            $page->click('#undo');
            $page->click('#redo');
            $page->click('[data-library="shapes"]');
            $page->click('[data-shape="Rectangle"]');
            $page->click('[data-shape="Triangle"]');
            $page->click('#layers button[aria-label="Rectangle"]');
            $page->click('#layers button[aria-label="Triangle"]', ['modifiers'=>[$primary]]);
            $page->locator('#fillColor')->fill('#77aa33');
            $page->locator('#color')->fill('#123456');
            $page->locator('#brushSize')->fill('7');
            $page->locator('#brushSize')->press('Tab');
            self::assertSame(2, $page->locator('#layers .selected')->count());
            $page->click('[data-inspector="export"]');
            $page->click('#saveProject');
            $page->waitForSelector('#msg:has-text("Saved sample.fm.json")');
            self::assertSame(2, $page->locator('#layers .selected')->count());
            self::assertSame('true', $page->locator('[data-inspector="export"]')->getAttribute('aria-pressed'));
            $project = json_decode(file_get_contents($this->workspace . '/sample.fm.json'), true, flags:JSON_THROW_ON_ERROR);
            $layers = array_column($project['layers'], null, 'label');
            self::assertSame('#ff3300', $layers['First bar']['fill']);
            self::assertSame('#663399', $layers['First bar']['stroke']);
            self::assertSame('#ff3300', $layers['Second bar']['fill']);
            self::assertSame('#416bb6', $layers['Third bar']['fill']);
            foreach (['Rectangle', 'Triangle'] as $label) {
                self::assertSame('#77aa33', $layers[$label]['fill']);
                self::assertSame('#123456', $layers[$label]['stroke']);
                self::assertSame(7, $layers[$label]['strokeWidth']);
            }
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testMixedGroupAndImagePaintCanBeAppliedAndReopened(): void
    {
        copy(self::PROJECT . '/public/favicon-512x512.png', $this->workspace . '/sample.png');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1500, 900)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=image&image=sample.png');
            $page->waitForSelector('#tools:not([disabled])');
            $page->click('[data-library="components"]');
            $page->locator('#librarySearch')->fill('bar chart');
            $page->click('[aria-label="Add Bar chart"]');
            $page->click('[data-library="shapes"]');
            $page->click('[data-shape="Rectangle"]');
            $page->locator('#layers > div')->last()->locator('[aria-label="Unlock layer"]')->click();
            $primary = $page->evaluate('/Mac|iPhone|iPad/.test(navigator.platform) ? "Meta" : "Control"');
            $page->click('#layers button[aria-label="Bar chart"]');
            $page->click('#layers button[aria-label="Rectangle"]', ['modifiers'=>[$primary]]);
            $page->click('#layers button[aria-label="Original"]', ['modifiers'=>[$primary]]);
            self::assertSame(3, $page->locator('#layers .selected')->count());
            self::assertStringContainsString('Mixed colors', $page->locator('#multiPaintHint')->textContent());
            $chosen = $page->locator('#fillColor')->inputValue();
            $page->click('#applyFill');
            self::assertSame(3, $page->locator('#layers .selected')->count());
            $page->click('[data-inspector="export"]');
            $page->click('#saveProject');
            $page->waitForSelector('#msg:has-text("Saved sample.fm.json")');
            self::assertSame(3, $page->locator('#layers .selected')->count());
            $project = json_decode(file_get_contents($this->workspace . '/sample.fm.json'), true, flags:JSON_THROW_ON_ERROR);
            $layers = array_column($project['layers'], null, 'label');
            self::assertSame($chosen, $layers['Rectangle']['fill']);
            foreach ($layers['Bar chart']['objects'] as $part) self::assertSame($chosen, $part['fill']);
            self::assertStringStartsWith('data:image/png;base64,', $layers['Original']['src']);
            $page->click('#undo');
            $page->click('[data-inspector="export"]');
            $page->click('#saveProject');
            $page->waitForSelector('#msg:has-text("Saved sample (1).fm.json")');
            $before = json_decode(file_get_contents($this->workspace . '/sample (1).fm.json'), true, flags:JSON_THROW_ON_ERROR);
            $beforeLayers = array_column($before['layers'], null, 'label');
            self::assertNotSame($chosen, $beforeLayers['Bar chart']['objects'][1]['fill']);
            $page->click('#redo');
            $page->click('[data-inspector="export"]');
            $page->click('#saveProject');
            $page->waitForSelector('#msg:has-text("Saved sample (2).fm.json")');
            $redone = json_decode(file_get_contents($this->workspace . '/sample (2).fm.json'), true, flags:JSON_THROW_ON_ERROR);
            $redoneLayers = array_column($redone['layers'], null, 'label');
            self::assertSame($chosen, $redoneLayers['Bar chart']['objects'][1]['fill']);
            $page->goto($site->url . '?route=image&image=sample.fm.json');
            $page->waitForSelector('#tools:not([disabled])');
            $page->click('#layers button[aria-label="Bar chart"]');
            self::assertSame($chosen, $page->locator('#fillColor')->inputValue());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testUngroupedComponentCanBeSelectedAndMovedOnCanvas(): void
    {
        copy(self::PROJECT . '/public/favicon-512x512.png', $this->workspace . '/sample.png');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1500, 900)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=image&image=sample.png');
            $page->waitForSelector('#tools:not([disabled])');
            $page->click('[data-library="components"]');
            $page->locator('#librarySearch')->fill('bar chart');
            $page->click('[aria-label="Add Bar chart"]');
            $canvas = $page->locator('#canvas .upper-canvas');
            $box = $canvas->boundingBox();
            $point = ['x'=>$box['width'] * .269, 'y'=>$box['height'] * .591];
            $canvas->click(['button'=>'right', 'position'=>$point]);
            $page->waitForSelector('#layerMenu:popover-open');
            $page->click('#layerMenu [data-layer-action="imageUngroup"]');
            $parts = $page->locator('#layers > div')->count() - 1;
            self::assertGreaterThan(1, $parts);
            self::assertSame($parts, $page->locator('#layers .selected')->count());
            self::assertSame($parts . ' selected', $page->locator('#layerCount')->textContent());
            $canvas->click(['button'=>'right', 'position'=>$point]);
            $page->waitForSelector('#layerMenu:popover-open [data-layer-action="imageGroup"]');
            $page->keyboard()->press('Escape');
            $page->click('#groupLayers');
            self::assertSame('Group', $page->locator('#layers .selected')->textContent());
            self::assertSame(2, $page->locator('#layers > div')->count());
            $page->click('#undo');
            self::assertTrue($page->locator('#selectTool')->evaluate('button => button.classList.contains("active")'));
            $canvas->click(['button'=>'right', 'position'=>$point]);
            $page->waitForSelector('#layerMenu:popover-open');
            self::assertSame('First bar', $page->locator('#layers .selected')->textContent());
            self::assertTrue($page->locator('#layerMenu [data-layer-action="imageDuplicate"]')->isVisible());
            self::assertFalse($page->locator('#layerMenu [data-layer-action="imageUngroup"]')->isVisible());
            $page->locator('#layerMenu [data-layer-action="imageDuplicate"]')->press('Escape');
            $canvas->press('Shift+F10');
            $page->waitForSelector('#layerMenu:popover-open');
            $page->click('#layerMenu [data-layer-action="properties"]');
            self::assertSame('properties', $page->evaluate('document.activeElement.dataset.inspector'));
            $mouse = $page->mouse();
            $mouse->move($box['x'] + $box['width'] * .269, $box['y'] + $box['height'] * .591);
            $mouse->down();
            $mouse->move($box['x'] + $box['width'] * .289, $box['y'] + $box['height'] * .591, ['steps'=>3]);
            $mouse->up();
            self::assertSame('First bar', $page->locator('#layers .selected')->textContent());
            $canvas->click(['position'=>['x'=>5, 'y'=>5]]);
            self::assertSame(0, $page->locator('#layers .selected')->count());
            $page->click('#undo');
            $page->click('#undo');
            self::assertSame(1, $page->locator('#layers button[aria-label="Bar chart"]')->count());
            $page->click('#redo');
            self::assertSame(1, $page->locator('#layers button[aria-label="First bar"]')->count());
            $page->click('#layerMultiSelect');
            $page->click('#layers button[aria-label="First bar"]');
            $page->click('#layers button[aria-label="Second bar"]');
            self::assertSame(2, $page->locator('#layers .selected')->count());
            self::assertTrue($page->locator('#groupLayers')->isEnabled());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
