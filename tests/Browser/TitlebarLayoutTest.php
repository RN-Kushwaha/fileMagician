<?php
declare(strict_types=1);

use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class TitlebarLayoutTest extends SiteTest
{
    public function testWorkspaceNavigationAndFooterBrand(): void
    {
        $app = $this->unpack();
        preg_match("/const FM_VERSION='([^']+)'/", file_get_contents($app . 'index.php'), $version);
        preg_match("/const FM_BUILD_KIND='([^']+)'/", file_get_contents($app . 'index.php'), $kind);
        preg_match("/const FM_BUILD_ID='([^']+)'/", file_get_contents($app . 'index.php'), $build);
        $expectedVersion = $kind[1] === 'development' ? 'Dev ' . $build[1] : ($kind[1] === 'override' ? 'Unverified v' : 'v') . $version[1];
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->emulateMedia(['reducedMotion'=>'reduce']);
            $page->setViewportSize(1280, 800)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree');
            self::assertTrue($page->evaluate(<<<'JS'
() => {
  const top = document.querySelector('.topbar');
  return ['#sidebarExplorer', '#sidebarSource', '#sidebarBookmarks', '#settingsHandler', '#sidebarServer', '#consoleButton'].every(id => top.contains(document.querySelector(id))) && !top.querySelector('.brand');
}
JS));
            self::assertTrue($page->evaluate(<<<'JS'
() => {
 const bar = document.querySelector('#metadata').getBoundingClientRect(), brand = document.querySelector('.footerBrand').getBoundingClientRect();
 return bar.right - brand.right <= 12 && brand.right <= bar.right && !!document.querySelector('.footerBrand img').naturalWidth;
}
JS));
            self::assertSame('Copyright ©', trim($page->locator('.footerBrand > span')->textContent()));
            self::assertSame('https://github.com/RN-Kushwaha/fileMagician', $page->locator('.footerBrand a')->getAttribute('href'));
            $page->click('#toggleExplorer');
            Expect::locator($page->locator('#explorer'))->toBeHidden();
            $page->click('#sidebarSource');
            Expect::locator($page->locator('#sourcePanel'))->toBeVisible();
            $page->locator('#sourceHistory')->hover();
            $page->locator('#sourceHistory')->focus();
            self::assertTrue($page->evaluate(<<<'JS'
() => {
    const active = document.querySelector('#sidebarSource[aria-selected=true]');
    const inactive = document.querySelector('#sidebarBookmarks[aria-selected=false]');
    const toggle = document.querySelector('#toggleExplorer[aria-expanded=true]');
    const underline = getComputedStyle(active, '::after');
    return document.activeElement.id === 'sourceHistory' &&
        [active, inactive, toggle].every(button => getComputedStyle(button).backgroundColor === 'rgba(0, 0, 0, 0)') &&
        underline.height === '2px' && underline.borderRadius === '0px' &&
        getComputedStyle(inactive, '::after').content === 'none';
}
JS));
            foreach ([320, 390, 600, 760, 761, 1024, 1280] as $width) {
                $page->setViewportSize($width, 844);
                $page->evaluate('() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))');
                $layout = $page->evaluate(<<<'JS'
() => {
 const rect = element => element.getBoundingClientRect();
 const bar = rect(document.querySelector('#metadata'));
 const status = rect(document.querySelector('.footerStatus'));
 const links = rect(document.querySelector('.footerLinks'));
 const brand = rect(document.querySelector('.footerBrand'));
 const top = document.querySelector('.topbar');
 const controls = [...new Set([...top.querySelectorAll('button, a')])].filter(el => el.getClientRects().length && !el.closest('[popover]')).map(el => ({id:el.id, rect:rect(el)}));
 const collisions = controls.flatMap((one, i) => controls.slice(i + 1).filter(two => !(one.rect.right <= two.rect.left + 1 || two.rect.right <= one.rect.left + 1 || one.rect.bottom <= two.rect.top + 1 || two.rect.bottom <= one.rect.top + 1)).map(two => [one.id,two.id]));
 return {documentWidth:document.documentElement.scrollWidth, viewport:innerWidth, topWidth:top.scrollWidth,
 statusRight:status.right, linksLeft:links.left, linksRight:links.right, brandLeft:brand.left, brandRight:brand.right, barRight:bar.right, collisions};
}
JS);
                self::assertTrue($layout['documentWidth'] <= $width && $layout['topWidth'] <= $width &&
                    $layout['statusRight'] <= $layout['linksLeft'] + 1 && $layout['linksRight'] <= $layout['brandLeft'] + 1 &&
                    $layout['brandRight'] <= $layout['barRight'] && $layout['barRight'] - $layout['brandRight'] <= 12 && !$layout['collisions'],
                    'Layout at ' . $width . 'px: ' . json_encode($layout));
            }
            self::assertSame(1, $page->locator('.footerLinks a')->count());
            self::assertSame($expectedVersion, $page->locator('.appVersion')->textContent());
            self::assertSame($kind[1], $page->locator('.appVersion')->getAttribute('data-build-kind'));
            self::assertStringContainsString($build[1], $page->locator('.appVersion')->getAttribute('title'));
            self::assertSame(0, $page->locator('.footerLinks a:text-is("About")')->count());
            self::assertSame(0, $page->locator('.footerLinks a:text-is("Releases")')->count());
            $page->setViewportSize(390, 844);
            Expect::locator($page->locator('#sidebarMore'))->toBeVisible();
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            $page->click('#sidebarMore');
            Expect::locator($page->locator('#sidebarOverflow #settingsHandler'))->toBeVisible();
            Expect::locator($page->locator('#sidebarOverflow #sidebarServer'))->toBeVisible();
            $page->click('#sidebarOverflow #consoleButton');
            $page->waitForSelector('#transcript .xterm');
            $page->click('#closeConsole');
            self::assertTrue($page->evaluate('document.activeElement.id === "sidebarMore"'));
            self::assertTrue($page->evaluate('document.querySelector("#sidebarOverflow").matches(":popover-open") === false'));
            $page->setViewportSize(1280, 800);
            Expect::locator($page->locator('.sidebarTabs > #settingsHandler'))->toBeVisible();
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
