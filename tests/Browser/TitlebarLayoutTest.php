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
        $program = file_get_contents($app . 'index.php');
        preg_match("/const FM_VERSION='([^']+)'/", $program, $version);
        preg_match("/const FM_BUILD_KIND='([^']+)'/", $program, $kind);
        preg_match("/const FM_BUILD_ID='([^']+)'/", $program, $build);
        preg_match("/const FM_RELEASE_TAG='([^']*)'/", $program, $tag);
        $expectedVersion = $kind[1] === 'development' ? 'Dev ' . $build[1] : ($kind[1] === 'override' ? 'Unverified v' : 'v') . $version[1];
        mkdir($this->workspace . '/target');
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
  return ['#sidebarImageEditor', '#sidebarNotes', '#sidebarBuilder', '#sidebarServer', '#consoleButton'].every(id => top.querySelector('.sidebarTabs ' + id))
    && ['#sidebarExplorer', '#sidebarSource', '#sidebarBookmarks'].every(id => document.querySelector('.explorerTabs ' + id))
    && top.querySelector(':scope > #settingsHandler') && !top.querySelector('.brand, #newImage');
}
JS));
            self::assertTrue($page->evaluate(<<<'JS'
() => {
 const bar = document.querySelector('#metadata').getBoundingClientRect(), brand = document.querySelector('.footerBrand').getBoundingClientRect();
 return bar.right - brand.right <= 12 && brand.right <= bar.right && !!document.querySelector('.footerBrand img').naturalWidth;
}
JS));
            self::assertSame('©', trim($page->locator('.footerBrand > span')->textContent()));
            self::assertSame('https://github.com/RN-Kushwaha/fileMagician', $page->locator('.footerBrand a')->getAttribute('href'));
            self::assertSame(0,$page->locator('#projectContextButton code, #treeNewFile, #treeNewFolder')->count());
            $folder = $page->locator('.entry:has(> [data-path="target"])');
            $folder->hover();
            $folder->locator('[aria-label="New file in target"]')->click();
            $page->locator('#entryName')->fill('created.txt');
            $page->locator('#entryName')->press('Enter');
            $page->waitForSelector('[data-path="target/created.txt"]');
            $folder->hover();
            $folder->locator('[aria-label="New folder in target"]')->click();
            $page->locator('#entryName')->fill('nested');
            $page->locator('#entryName')->press('Enter');
            $page->waitForSelector('[data-path="target/nested"]');
            self::assertFileExists($this->workspace . '/target/created.txt');
            self::assertDirectoryExists($this->workspace . '/target/nested');
            self::assertSame(0,$folder->locator('.entry-delete')->count());
            $folder->hover();
            $folder->locator('[aria-label="Actions for target"]')->click();
            $page->waitForSelector('#actions:popover-open button:text-is("Delete")');
            $page->keyboard()->press('Escape');
            $page->click('#toggleExplorer');
            Expect::locator($page->locator('#explorer'))->toBeHidden();
            $page->click('#toggleExplorer');
            $page->locator('#sidebarExplorer')->press('ArrowRight');
            Expect::locator($page->locator('#sourcePanel'))->toBeVisible();
            $page->locator('#sourceHistory')->hover();
            $page->locator('#sourceHistory')->focus();
            self::assertTrue($page->evaluate(<<<'JS'
() => {
    const active = document.querySelector('#sidebarSource[aria-selected=true]');
    const inactive = document.querySelector('#sidebarBookmarks[aria-selected=false]');
    const toggle = document.querySelector('#toggleExplorer[aria-expanded=true]');
    const underline = getComputedStyle(active, '::after');
    const root = getComputedStyle(document.documentElement);
    const control = parseFloat(root.getPropertyValue('--toolbar-control-size'));
    const icon = parseFloat(root.getPropertyValue('--toolbar-icon-size'));
    const actions = [active, inactive, toggle, document.querySelector('#sourceHistory')];
    return document.activeElement.id === 'sourceHistory' &&
        actions.every(button => button.offsetHeight === control && button.querySelector('svg').getBoundingClientRect().width === icon) &&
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
            self::assertSame(1, $page->locator('.footerLinks a:not(.appVersion)')->count());
            self::assertSame($expectedVersion, $page->locator('.appVersion')->textContent());
            self::assertSame($kind[1], $page->locator('.appVersion')->getAttribute('data-build-kind'));
            self::assertSame(
                $tag[1] === '' ? null : 'https://github.com/RN-Kushwaha/fileMagician/releases/tag/' . rawurlencode($tag[1]),
                $page->locator('.appVersion')->getAttribute('href'),
            );
            self::assertStringContainsString($build[1], $page->locator('.appVersion')->getAttribute('title'));
            self::assertSame(0, $page->locator('.footerLinks a:text-is("About")')->count());
            self::assertSame(0, $page->locator('.footerLinks a:text-is("Releases")')->count());
            $page->setViewportSize(390, 844);
            self::assertTrue($page->evaluate('document.documentElement.scrollWidth <= innerWidth'));
            Expect::locator($page->locator('.topbar > #settingsHandler'))->toBeVisible();
            Expect::locator($page->locator('.sidebarTabs #sidebarServer'))->toBeVisible();
            $page->click('.sidebarTabs #consoleButton');
            $page->waitForSelector('#transcript .xterm');
            $page->click('#closeConsole');
            self::assertTrue($page->evaluate('document.activeElement.id === "consoleButton"'));
            $page->setViewportSize(1280, 800);
            Expect::locator($page->locator('.topbar > #settingsHandler'))->toBeVisible();
            self::assertSame([], $page->pageErrors());
            $toolOrder = '.sidebarTabs > :is(button,a)';
            $names = 'elements => elements.map(item => item.getAttribute("aria-label").replace(" (opens in a new tab)", ""))';
            $expectedTools = $page->locator($toolOrder)->evaluateAll($names);
            foreach (['sidebarDatabase','sidebarImageEditor','sidebarBuilder'] as $tool) {
                $toolPage = $page->waitForPopup(fn() => $page->click('#' . $tool));
                $toolPage->setViewportSize(320,800);
                $active = $toolPage->locator('.sidebarTabs #' . $tool . '[aria-current=page]');
                $active->waitFor();
                self::assertSame($expectedTools,$toolPage->locator($toolOrder)->evaluateAll($names));
                self::assertSame('2px',$active->evaluate('node => getComputedStyle(node,"::after").height'));
                $layout = $toolPage->locator('.topbar')->evaluate(<<<'JS'
                    async bar => {
                        await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                        return {width:bar.scrollWidth, viewport:innerWidth,
                            items:[...bar.children].map(item => [item.id || item.className,item.getBoundingClientRect().right])};
                    }
                    JS);
                self::assertLessThanOrEqual($layout['viewport'],$layout['width'],$tool . ' ' . json_encode($layout));
                $toolPage->click('#sidebarNotes');
                $toolPage->waitForSelector('#notesPanel[open]');
                $toolPage->waitForSelector('#notesEmpty');
                $toolPage->click('#notesNew');
                $toolPage->waitForSelector('#projectNotes[contenteditable=true]');
                $toolPage->close();
            }
            $browser->close();
        } finally { $driver->close(); }
    }
}
