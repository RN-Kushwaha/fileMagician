<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class BrandAssetsTest extends SiteTest
{
    public function testThemeWordmarksAndStandardIcons(): void
    {
        $app = $this->unpack('manager/');
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/sample.png');
        $site = $this->server(prefix:'manager/');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->waitForSelector('.loginBrand img:visible');
            self::assertSame(1, $page->locator('link[rel="icon"]')->count());
            self::assertStringEndsWith('/manager/' . $this->assetPath($app,'img/favicon-32x32.png'), $page->locator('link[rel="icon"][type="image/png"]')->getAttribute('href'));
            self::assertTrue($page->evaluate(<<<'JS'
() => new Promise(resolve => {
    const icon = new Image();
    icon.onload = () => resolve(icon.naturalWidth > 0 && icon.naturalHeight > 0);
    icon.onerror = () => resolve(false);
    icon.src = document.querySelector('link[rel="icon"][type="image/png"]').href;
})
JS));
            $light = $page->locator('.loginBrand span')->evaluate('label => getComputedStyle(label).color');
            $page->click('#modeSwitch');
            self::assertNotSame($light, $page->locator('.loginBrand span')->evaluate('label => getComputedStyle(label).color'));
            self::assertTrue($page->evaluate('document.querySelector(".loginBrand img").naturalWidth > 0'));
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#metadata');
            $logo = $page->locator('.footerBrand img');
            self::assertSame(1, $logo->count());
            self::assertStringEndsWith('/manager/' . $this->assetPath($app,'img/logo.png'), $logo->getAttribute('src'));
            self::assertSame(119, $logo->boundingBox()['width']);
            self::assertSame(20, $page->locator('#metadata')->boundingBox()['height']);
            $page->setViewportSize(390, 844);
            self::assertSame(88, $logo->boundingBox()['width']);
            self::assertSame(20, $page->locator('#metadata')->boundingBox()['height']);
            self::assertTrue($page->evaluate(<<<'JS'
() => {
    const bar = document.querySelector('#metadata').getBoundingClientRect();
    const icon = document.querySelector('.footerBrand img').getBoundingClientRect();
    const center = rect => (rect.top + rect.bottom) / 2;
    return Math.abs(center(icon) - center(bar)) <= 1 && icon.left >= 0 && icon.right <= innerWidth;
}
JS));
            $page->goto($site->url . '?route=image&image=sample.png');
            $page->waitForSelector('.topbar #profileButton:visible');
            $page->waitForSelector('#metadata .footerBrand img:visible');
            self::assertSame(88, $logo->boundingBox()['width']);
            self::assertSame(44, $page->locator('#metadata')->boundingBox()['height']);
            self::assertStringEndsWith('/manager/' . $this->assetPath($app,'img/logo.png'), $logo->getAttribute('src'));
            $dark = $page->locator('#imageName')->evaluate('label => getComputedStyle(label).color');
            $page->click('#profileButton')->click('#profileMenu #modeSwitch');
            self::assertNotSame($dark, $page->locator('#imageName')->evaluate('label => getComputedStyle(label).color'));
            $page->keyboard()->press('Escape');
            $page->click('.topbar > #settingsHandler');
            $page->waitForSelector('#settingsDrawer #settings[data-ready=true]');
            self::assertTrue($page->locator('#canvas:visible')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
