<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class PageBuilderTest extends SiteTest
{
    public function testBuilderReordersPreviewsPersistsAndExportsWithoutPublishing(): void
    {
        $app = $this->unpack();
        copy(self::PROJECT . '/public/images/logo.png', $this->workspace . '/logo.png');
        $site = $this->server(['FM_PROJECTS'=>json_encode(['Example'=>$this->workspace], JSON_THROW_ON_ERROR)]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $picker = $browser->newPage();
            $picker->goto($site->url);
            $picker->locator('#inputEmail')->fill(self::EMAIL);
            $picker->locator('#inputPassword')->fill($this->password);
            $picker->click('[name=signin]');
            $project = $picker->waitForPopup(fn() => $picker->click('.projectLaunch a[aria-label="Open workspace for Example"]'));
            $page = $project->waitForPopup(fn() => $project->click('a[aria-label="Page builder (opens in a new tab)"]'));
            $page->setViewportSize(1440, 900);
            $page->setDefaultTimeout(7000);
            $page->waitForSelector('#builder[aria-busy=false]');
            self::assertTrue($page->locator('.topbar #profileButton')->isVisible());
            self::assertTrue($page->locator('#metadata .footerBrand img')->isVisible());
            self::assertTrue($page->locator('#metadata #builderDesktop')->isVisible());
            self::assertTrue($page->locator('#metadata #builderClearPage')->isVisible());
            self::assertSame(0,$page->locator('.studioBar #builderClearPage')->count());
            $sidebarWidth = $page->locator('#tools')->boundingBox()['width'];
            self::assertLessThan(270, $sidebarWidth);
            self::assertLessThan(270, $page->locator('#inspector')->boundingBox()['width']);
            self::assertSame(0, $page->locator('#inspector [aria-label="Duplicate block"], #inspector [aria-label="Delete block"]')->count());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const tabs = document.querySelector('.studioBar #builderPages');
                    const actions = document.querySelector('.studioBar .builderBarActions');
                    const add = document.querySelector('.studioBar #builderNewPage');
                    const center = element => {
                        const {top,height} = element.getBoundingClientRect();
                        return top + height / 2;
                    };
                    return !!(tabs && actions && add?.querySelector('svg')) && Math.abs(center(tabs) - center(actions)) < 2
                        && Math.abs(center(tabs) - center(add)) < 2 && !document.querySelector('.builderWorkspace #builderPages');
                }
                JS));
            $page->locator('#sidebarResize')->press('ArrowRight');
            self::assertSame($sidebarWidth + 20, $page->locator('#tools')->boundingBox()['width']);
            $page->locator('#sidebarResize')->press('ArrowLeft');
            self::assertSame(0, $page->locator('.studioBar h1')->count());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const size = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--toolbar-control-size'));
                    return [...document.querySelectorAll('.builderBarActions > button')]
                        .every(button => button.offsetHeight === size && button.querySelector('svg') && button.getAttribute('aria-label'));
                }
                JS));
            $page->click('#settingsHandler');
            $page->waitForSelector('#settingsDrawer[open]');
            $page->click('#settingsDrawer button[aria-label="Close settings"]');
            $page->setViewportSize(390, 844);
            self::assertTrue($page->locator('.studioBar #builderNewPage')->isVisible());
            $page->waitForSelector('#tools[hidden]', ['state'=>'attached']);
            $page->waitForSelector('#inspector[hidden]', ['state'=>'attached']);
            $page->click('#toggleExplorer');
            self::assertTrue($page->locator('#tools')->isVisible());
            $page->click('#toggleInspector');
            self::assertFalse($page->locator('#tools')->isVisible());
            self::assertTrue($page->locator('#inspector')->isVisible());
            $page->click('#hideInspector');
            self::assertFalse($page->locator('#inspector')->isVisible());
            $page->setViewportSize(1440, 900);
            $frame = $page->frameLocator('#builderPreview');
            $previewBlocks = $frame->locator('main > section');
            $previewBlocks->first()->waitFor();
            $originalBlocks = $previewBlocks->count();
            self::assertGreaterThan(0,$originalBlocks);
            $page->click('#builderClearPage');
            $confirm = $page->locator('.decision:not([inert])');
            self::assertSame('Are you sure?',$confirm->locator('p')->textContent());
            self::assertLessThan(200,$confirm->boundingBox()['width']);
            self::assertTrue($confirm->evaluate('popup => popup.getBoundingClientRect().bottom <= document.getElementById("metadata").getBoundingClientRect().top'));
            $page->click('.decision:not([inert]) button[aria-label="Cancel"]');
            self::assertSame($originalBlocks,$previewBlocks->count());
            $page->click('#builderClearPage');
            $page->click('.decision:not([inert]) button[aria-label="Delete all components"]');
            $page->waitForSelector('#builderClearPage:disabled', ['state'=>'attached']);
            $frame->locator('main:not(:has(> section))')->waitFor(['state'=>'attached']);
            $page->click('#builderUndo');
            $previewBlocks->first()->waitFor();
            self::assertSame($originalBlocks,$previewBlocks->count());
            $page->locator('#builderPresetSearch')->fill('Quote');
            $quoteCard = $page->locator('#builderPresets button[aria-label="Add quote"]');
            $quoteCard->locator('[data-rendered]')->waitFor();
            $quoteCard->dragTo($page->locator('#builderCanvas'), [
                'targetPosition'=>['x'=>120,'y'=>28],
            ]);
            $page->locator('#builderPresetSearch')->fill('');
            $page->click('#builderOutlineTab');
            $page->waitForSelector('#builderOutline li:first-child button:has-text("Quote")');
            $page->mouse()->move(700,120);
            $page->waitForFunction("() => getComputedStyle(document.querySelector('#builderOutlineTab')).boxShadow.includes('-2px')");
            $gutter = $page->evaluate(<<<'JS'
                () => {
                    const active = document.querySelector('#builderOutlineTab');
                    const inactive = document.querySelector('#builderBlockTab');
                    const row = document.querySelector('#builderOutline button[aria-pressed=true]').parentElement;
                    return {
                        inspector:active.closest('aside')?.id,
                        assetTab:document.querySelector('#builderPresetsTab').getAttribute('aria-selected'),
                        underline:getComputedStyle(active).boxShadow,
                        inactiveIndicator:getComputedStyle(inactive).boxShadow,
                        tabBackground:getComputedStyle(active).backgroundColor,
                        rowBorder:getComputedStyle(row).borderInlineStartWidth,
                        rowColor:getComputedStyle(row).borderInlineStartColor,
                        indicatorColor:getComputedStyle(active).color,
                    };
                }
                JS);
            self::assertSame('inspector', $gutter['inspector']);
            self::assertSame('true', $gutter['assetTab']);
            self::assertStringContainsString('-2px', $gutter['underline']);
            self::assertSame('none', $gutter['inactiveIndicator']);
            self::assertSame('rgba(0, 0, 0, 0)', $gutter['tabBackground']);
            self::assertSame('2px', $gutter['rowBorder']);
            self::assertSame($gutter['indicatorColor'], $gutter['rowColor']);
            $frame->locator('section:first-child button[aria-label="Move block down"]')->click();
            $page->waitForSelector('#builderOutline li:nth-child(2) button:has-text("Quote")');
            $handle = $frame->locator('section:nth-child(2) button[aria-label="Drag block"]');
            $handle->waitFor();
            $source = $handle->boundingBox();
            $target = $frame->locator('section:nth-child(3)')->boundingBox();
            $mouse = $page->mouse();
            $mouse->move($source['x'] + 10, $source['y'] + 10);
            $mouse->down();
            $mouse->move($target['x'] + 30, $target['y'] + $target['height'] - 8);
            $mouse->move($target['x'] + 35, $target['y'] + $target['height'] - 8);
            $mouse->up();
            $page->waitForSelector('#builderOutline li:last-child button:has-text("Quote")');
            $frame->locator('section:last-child button[aria-label="Move block up"]')->click();
            $frame->locator('section:nth-child(2) button[aria-label="Duplicate block"]')->click();
            $page->waitForSelector('#builderOutline li:nth-child(3) button:has-text("Quote")');
            $frame->locator('section:nth-child(3) button[aria-label="Delete block"]')->click();
            self::assertSame('Are you sure?',$page->locator('.decision:not([inert]) p')->textContent());
            $page->click('.decision:not([inert]) button[aria-label="Cancel"]');
            self::assertStringContainsString('Quote', $page->locator('#builderOutline li:nth-child(3)')->textContent());
            $frame->locator('section:nth-child(3) button[aria-label="Delete block"]')->click();
            $page->click('.decision:not([inert]) button[aria-label="Delete block"]');
            $page->waitForSelector('#builderOutline li:nth-child(3) button:has-text("Columns")');
            $quote = $frame->locator('blockquote [data-field=text]');
            $quote->dblclick();
            $quote->fill('Example quotation');
            $quote->press('Escape');
            self::assertSame('Example quotation', $page->locator('#builderProperties textarea')->inputValue());
            $page->click('#builderPresetsTab');
            $page->click('#builderPresets button[aria-label="Add image"]');
            $page->locator('#builderProperties label:has-text("Project image path") input')->fill('logo.png');
            $frame->locator('img')->waitFor();
            $page->waitForFunction('document.querySelector("#builderPreview").contentDocument.querySelector("img")?.naturalWidth > 0');
            $page->click('#builderMobile');
            self::assertSame('true', $page->locator('#builderMobile')->getAttribute('aria-pressed'));
            self::assertSame(390, $page->locator('#builderPreview')->evaluate('frame => frame.clientWidth'));
            $page->click('#builderDesktop');
            self::assertGreaterThan(390, $page->locator('#builderPreview')->evaluate('frame => frame.offsetWidth'));
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->frameLocator('#builderPreview')->locator('blockquote p [data-field=text]:text-is("Example quotation")')->waitFor();
            $page->evaluate(<<<'JS'
                () => {
                    const create = URL.createObjectURL.bind(URL);
                    window.pageDownloads = [];
                    URL.createObjectURL = blob => {
                        window.pageDownloads.push(blob.text());
                        return create(blob);
                    };
                }
                JS);
            $page->click('#builderJson');
            [$json] = $page->evaluate('Promise.all(window.pageDownloads)');
            $zip = $this->exportSite($page);
            $html = $zip->getFromName('home.html');
            self::assertStringContainsString('href="css/site.css"', $html);
            self::assertStringContainsString('src="js/site.js"', $html);
            self::assertFalse($zip->getFromName('img/mountain.webp'));
            self::assertNotFalse($zip->getFromName('img/asset-0-logo.png'));
            $zip->close();
            self::assertSame('quote', json_decode($json, true)['blocks'][1]['type']);
            self::assertStringContainsString('<blockquote><p>Example quotation</p></blockquote>', $html);
            self::assertStringNotContainsString('data-field', $html);
            self::assertStringContainsString('src="img/asset-0-logo.png"', $html);
            $page->click('.builderScopes a[aria-label="Account sandbox"]');
            $page->waitForSelector('body[data-builder-scope="account"] #builder[aria-busy=false]');
            $page->click('#builderPageTab');
            $page->locator('#builderTitle')->fill('Account test layout');
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $account = $picker->waitForPopup(fn() => $picker->click('a[aria-label="Page builder (opens in a new tab)"]'));
            $account->waitForSelector('#builder[aria-busy=false]');
            $account->click('#builderPageTab');
            self::assertSame('Account test layout', $account->locator('#builderTitle')->inputValue());
            $account->close();
            $page->click('.builderScopes a[aria-label="Project draft"]');
            $page->waitForSelector('body[data-builder-scope="project"] #builder[aria-busy=false]');
            $page->frameLocator('#builderPreview')->locator('blockquote p [data-field=text]:text-is("Example quotation")')->waitFor();
            $import = $this->home . '/import-layout.json';
            $layout = json_decode($json, true);
            $layout['title'] = 'Imported layout';
            file_put_contents($import, json_encode($layout, JSON_THROW_ON_ERROR));
            $page->locator('#builderFile')->setInputFiles($import);
            $page->click('.decision button[aria-label="Import layout"]');
            $page->click('#builderPageTab');
            self::assertSame('Imported layout', $page->locator('#builderTitle')->inputValue());
            $page->locator('#builderSiteName')->fill('Bookshop site');
            $page->click('#builderThemeTab');
            $page->click('#builderSkin [aria-label="Apply Garden theme"]');
            $page->click('#builderThemeControls summary:text-is("Buttons")');
            $page->getByLabel('Button radius', ['exact'=>true])->fill('0');
            $page->getByLabel('Button border width', ['exact'=>true])->fill('2');
            $samples = $page->locator('.builderButtonSamples');
            $normal = $samples->getByRole('button',['name'=>'Normal','exact'=>true]);
            self::assertSame('true',$normal->getAttribute('aria-pressed'));
            $large = $samples->getByRole('button',['name'=>'Large','exact'=>true]);
            $large->click();
            $page->locator('label:has(span:text-is("Button vertical padding (px)")) input')->fill('15');
            $page->locator('label:has(span:text-is("Button horizontal padding (px)")) input')->fill('25');
            self::assertSame('15px',$large->evaluate('button => getComputedStyle(button).paddingTop'));
            self::assertSame('9px',$normal->evaluate('button => getComputedStyle(button).paddingTop'));
            $page->click('#builderThemeControls summary:text-is("Cards")');
            $page->locator('label:has(span:text-is("Card vertical padding (px)")) input')->fill('0');
            $page->locator('label:has(span:text-is("Card horizontal padding (px)")) input')->fill('28');
            $page->click('#builderThemeControls summary:text-is("Gradients")');
            foreach (['Buttons','Cards','Headings'] as $target) {
                $page->getByRole('checkbox', ['name'=>$target,'exact'=>true])->check();
            }
            $themeControls = $page->locator('#builderThemeControls');
            $gradients = $themeControls->locator('.builderGradientGallery');
            self::assertCount(30, $gradients->locator('.builderGradientSwatches button')->all());
            $themeControls->locator('select[aria-label="Gradient target"]')->selectOption('sectionGradient');
            $gradients->getByRole('button', ['name'=>'Use Ocean floor gradient'])->click();
            self::assertTrue($page->getByRole('checkbox', ['name'=>'Sections','exact'=>true])->isChecked());
            $themeControls->locator('select[aria-label="Gradient target"]')->selectOption('buttonGradient');
            $gradients->getByRole('button', ['name'=>'Use Aurora gradient'])->click();
            $themeControls->locator('select[aria-label="Gradient target"]')->selectOption('cardGradient');
            $previewSwatch = $page->locator('#builderThemeControls .builderGradientPreview');
            $defaultSwatch = $previewSwatch->getAttribute('style');
            $gradients->getByRole('button', ['name'=>'Generate gradient'])->click();
            self::assertNotSame($defaultSwatch, $previewSwatch->getAttribute('style'));
            $themeControls->locator('select[aria-label="Gradient type"]')->selectOption('radial');
            $themeControls->locator('label:has(span:text-is("Add middle color")) input')->check();
            $themeControls->locator('label:has(span:text-is("Middle color")) input')->fill('#80aabb');
            self::assertStringContainsString('radial-gradient', $previewSwatch->getAttribute('style'));
            $page->click('#builderNewPage');
            $page->locator('#builderIndustry')->selectOption('bookstore');
            $page->click('#builderPageTemplates button[data-template="contact"]');
            $page->locator('#builderPageForm button[type=submit]')->click();
            self::assertStringContainsString('page=contact', $page->url());
            $page->waitForSelector('#builderPages button[aria-current=page]:text-is("Contact us")');
            $page->frameLocator('#builderPreview')->locator('header strong [data-field=heading]:text-is("The Reading Room")')->waitFor();
            $page->click('#builderPresetsTab');
            self::assertSame(['top','menu','hero','banner','content'], $page->evaluate(
                "() => [...document.querySelectorAll('#builderPresets > [data-category]')].slice(0,5).map(group => group.dataset.category)"
            ));
            $page->locator('#builderPresetSearch')->fill('Heading');
            self::assertSame(0, $page->locator('#builderComponents .builderPalette')->count());
            $page->locator('#builderPresets button[aria-label="Add heading"] h2')->waitFor();
            $page->locator('#builderPresetSearch')->fill('Centered hero');
            $page->locator('#builderPresets button[aria-label="Add centered hero"] h1')->waitFor();
            $page->locator('#builderPresetSearch')->fill('Newsletter signup');
            $page->locator('#builderPresets button[aria-label="Add newsletter signup"] [data-rendered]')->waitFor();
            $page->locator('#builderPresets button[aria-label="Add newsletter signup"]')->dragTo($page->locator('#builderCanvas'),
                ['targetPosition'=>['x'=>120,'y'=>28]]);
            $page->locator('#builderPresetSearch')->fill('');
            $page->click('#builderOutlineTab');
            $page->waitForSelector('#builderOutline li:first-child button:has-text("Newsletter")');
            $page->frameLocator('#builderPreview')->locator('main > section:first-child form')->waitFor();
            $page->click('#builderBlockTab');
            $page->getByLabel('Form submission URL')->fill('https://example.com/signup');
            $page->click('#builderThemeTab');
            $page->locator('#builderThemeControls select[aria-label="Gradient scope"]')->selectOption('block');
            $page->getByRole('checkbox', ['name'=>'Block background','exact'=>true])->check();
            $page->locator('#builderThemeControls select[aria-label="Gradient scope"]')->selectOption('site');
            $page->waitForFunction(<<<'JS'
                () => {
                    const frame = document.querySelector('#builderPreview');
                    const doc = frame.contentDocument;
                    const form = doc.querySelector('main > section:first-child form');
                    const heading = doc.querySelector('h1');
                    if (!form || !heading) return false;
                    const css = frame.contentWindow.getComputedStyle(form.querySelector('button'));
                    return !form.hasAttribute('action') && form.querySelector('button').type === 'button'
                        && css.borderTopLeftRadius === '0px' && css.borderTopWidth === '2px'
                        && css.backgroundImage.startsWith('linear-gradient')
                        && frame.contentWindow.getComputedStyle(form).backgroundImage.startsWith('linear-gradient')
                        && frame.contentWindow.getComputedStyle(heading).backgroundClip === 'text';
                }
                JS);
            $page->click('#builderImagesTab');
            $page->click('#builderImages button[aria-label="Add lost compass"]');
            $frame->locator('img[alt="Lost Compass"]')->waitFor(['state'=>'attached']);
            $page->click('#builderProperties button:text-is("Choose from image library")');
            $page->click('#builderImages button[aria-label="Use abstract 3d"]');
            $frame->locator('img[alt="Abstract 3D"]')->waitFor(['state'=>'attached']);
            self::assertSame(0, $page->locator('#tools #builderMotionTab')->count());
            $page->click('#builderMotionTab');
            $page->locator('#builderMotionEffect')->selectOption('zoom');
            $page->getByLabel('Stagger between sections (ms)')->fill('140');
            $page->getByLabel('Stagger between sections (ms)')->press('Tab');
            $imageMotion = $page->locator('#builderMotionBlock option')->last()->getAttribute('value');
            $page->locator('#builderMotionBlock')->selectOption($imageMotion);
            $page->locator('#builderMotionEffect')->selectOption('rise');
            $page->getByLabel('Duration (ms)')->fill('900');
            $page->getByLabel('Replay on re-entry')->check();
            $page->click('#builderMotionPreview');
            $frame->locator('section[data-motion=rise][data-revealing]')->waitFor();
            $page->locator('#builderMotionBlock')->selectOption('0');
            $page->locator('#builderMotionEffect')->selectOption('fade');
            $page->locator('#builderMotionTrigger')->selectOption('load');
            $page->locator('#builderMotionBlock')->selectOption('1');
            $page->locator('#builderMotionEffect')->selectOption('');

            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builderPages button[aria-current=page]:text-is("Contact us")');
            $page->frameLocator('#builderPreview')->locator('main > section:first-child form')->waitFor();
            $page->evaluate(<<<'JS'
                () => {
                    const create = URL.createObjectURL.bind(URL);
                    window.siteDownloads = [];
                    URL.createObjectURL = blob => {
                        window.siteDownloads.push(blob.text());
                        return create(blob);
                    };
                }
                JS);
            $page->click('#builderPageTab');
            $page->click('#builderSiteJson');
            [$siteJson] = $page->evaluate('Promise.all(window.siteDownloads)');
            $zip = $this->exportSite($page);
            $contactHtml = $zip->getFromName('contact.html');
            $css = $zip->getFromName('css/site.css');
            $js = $zip->getFromName('js/site.js');
            $zip->close();
            $siteDraft = json_decode($siteJson, true, flags:JSON_THROW_ON_ERROR);
            self::assertSame('Bookshop site', $siteDraft['name']);
            self::assertSame(['home','contact'], array_column($siteDraft['pages'],'id'));
            self::assertSame(0, $siteDraft['theme']['buttonRadius']);
            self::assertSame('large', $siteDraft['theme']['buttonSize']);
            self::assertSame(['block'=>15,'inline'=>25],$siteDraft['theme']['buttonPadding']['large']);
            self::assertStringContainsString('--card-padding-block:0px;--card-padding-inline:28px',$css);
            self::assertSame('#087b7f', $siteDraft['theme']['buttonGradient']['middle']);
            self::assertSame('#102238', $siteDraft['theme']['sectionGradient']['start']);
            self::assertSame('radial', $siteDraft['theme']['cardGradient']['type']);
            self::assertSame('#80aabb', $siteDraft['theme']['cardGradient']['middle']);
            self::assertStringContainsString('radial-gradient(circle,', $css);
            self::assertStringContainsString('action="https://example.com/signup"', $contactHtml);
            self::assertStringContainsString('linear-gradient(', $contactHtml);
            self::assertStringContainsString('src="img/blog-cover-abstract-3d.webp"', $contactHtml);
            self::assertStringNotContainsString('base64,', $contactHtml);
            self::assertSame('placeholder:blog-cover-abstract-3d', end($siteDraft['pages'][1]['blocks'])['url']);
            self::assertSame(['effect'=>'rise','trigger'=>'scroll','duration'=>900,'delay'=>0,'repeat'=>true],
                end($siteDraft['pages'][1]['blocks'])['motion']);
            self::assertSame('load', $siteDraft['pages'][1]['blocks'][0]['motion']['trigger']);
            self::assertFalse($siteDraft['pages'][1]['blocks'][1]['motion']);
            self::assertSame('zoom', $siteDraft['motion']['effect']);
            self::assertStringContainsString('data-motion="zoom"', $contactHtml);
            self::assertStringContainsString('data-motion-stagger="140"', $contactHtml);
            $export = $browser->newPage();
            $export->setViewportSize(800, 330);
            $export->emulateMedia(['reducedMotion'=>'no-preference']);
            $export->setContent(str_replace(
                ['<link rel="stylesheet" href="css/site.css">','<script src="js/site.js" defer></script>','</body>'],
                ['<style>' . $css . '</style>','','<script>' . $js . '</script></body>'],
                $contactHtml,
            ));
            self::assertSame('15px 25px',$export->locator('main .button')->first()->evaluate('button => getComputedStyle(button).padding'));
            $export->locator('[data-motion-trigger=load][data-revealing]')->waitFor();
            $reveal = $export->locator('[data-motion=rise]');
            self::assertNull($reveal->getAttribute('data-revealing'));
            $reveal->evaluate('block => block.scrollIntoView()');
            $export->locator('[data-motion=rise][data-revealing]')->waitFor();
            $export->evaluate('scrollTo(0,0)');
            $export->waitForFunction("!document.querySelector('[data-motion=rise]').hasAttribute('data-revealing')");
            $reveal->evaluate('block => block.scrollIntoView()');
            $export->locator('[data-motion=rise][data-revealing]')->waitFor();
            self::assertSame('fm-reveal', $reveal->evaluate('block => getComputedStyle(block).animationName'));
            $export->emulateMedia(['reducedMotion'=>'reduce']);
            self::assertSame('none', $reveal->evaluate('block => getComputedStyle(block).animationName'));
            $export->emulateMedia(['reducedMotion'=>'no-preference']);
            foreach (['load','scroll'] as $trigger) {
                $section = '<section data-motion="rise" data-motion-trigger="' . $trigger
                    . '" style="--motion-delay:100ms;--motion-duration:550ms">Preview</section>';
                $export->setContent('<html data-motion-stagger="140"><head><style>' . $css . '</style></head><body><main>'
                    . str_repeat($section,3) . '</main><script>' . $js . '</script></body></html>');
                $export->waitForFunction('() => document.querySelectorAll("[data-revealing]").length === 3');
                self::assertSame(['0.1s','0.24s','0.38s'],$export->evaluate('() => [...document.querySelectorAll("[data-revealing]")]'
                    . '.map(block => getComputedStyle(block).animationDelay)'));
            }
            $export->close();

            $page->click('#builderPresetsTab');
            $video = $page->evaluate(<<<'JS'
                async () => {
                    const canvas = document.createElement('canvas');
                    canvas.width = canvas.height = 32;
                    const context = canvas.getContext('2d');
                    const stream = canvas.captureStream(20);
                    const recorder = new MediaRecorder(stream, {mimeType:'video/webm;codecs=vp8'});
                    const data = [];
                    recorder.ondataavailable = event => data.push(event.data);
                    const finished = new Promise(resolve => { recorder.onstop = resolve; });
                    recorder.start();
                    for (const color of ['red','blue','green']) {
                        context.fillStyle = color;
                        context.fillRect(0,0,32,32);
                        await new Promise(resolve => setTimeout(resolve,80));
                    }
                    recorder.stop();
                    await finished;
                    stream.getTracks().forEach(track => track.stop());
                    const bytes = new Uint8Array(await new Blob(data).arrayBuffer());
                    return btoa(String.fromCharCode(...bytes));
                }
                JS);
            file_put_contents($this->workspace . '/sample.webm',base64_decode($video));
            foreach (['image gallery','video gallery','image card','video card','banner slider'] as $preset) {
                $page->click('#builderPresets .builderComponentCard > button:first-child[aria-label="Add ' . $preset . '"]');
                if ($preset === 'video gallery') {
                    $page->locator('#builderProperties label:has-text("Video file path") input')->first()->fill('sample.webm');
                }
            }
            $page->click('#builderProperties button:text-is("Add slide")');
            $page->locator('#builderProperties details[open] select')->first()->selectOption('text');
            $page->locator('#builderProperties details[open] label:has(span:text-is("Heading")) input')->fill('Text slide');
            $page->click('#builderProperties button:text-is("Add slide")');
            $page->click('#builderProperties details[open] button:text-is("Remove slide")');
            $page->click('.decision:not([inert]) button[aria-label="Cancel"]');
            $frame->locator('.mediaTrack .mediaItem:nth-child(4)')->waitFor(['state'=>'attached']);
            $page->click('#builderProperties details[open] button:text-is("Remove slide")');
            $page->click('.decision:not([inert]) button[aria-label="Delete slide"]');
            $present = $page->waitForPopup(fn() => $page->click('#builderPresent'));
            self::assertStringStartsWith('blob:', $present->url());
            self::assertSame(0, $present->locator('#builder, #builderPresentation')->count());
            self::assertTrue($present->evaluate('() => window.opener === null'));
            $present->locator('[data-motion-trigger=load][data-revealing]')->waitFor();
            $workspaceVideo = $present->locator('video[src*="sample.webm"]');
            self::assertSame('none', $workspaceVideo->getAttribute('preload'));
            $workspaceVideo->evaluate('video => video.scrollIntoView({block:"center"})');
            $present->waitForFunction(<<<'JS'
                () => document.querySelector('video[src*="sample.webm"]')?.readyState >= 1
                JS);
            self::assertSame([206,'bytes 0-7/'], $workspaceVideo->evaluate(<<<'JS'
                async video => {
                    const response = await fetch(video.src,{headers:{Range:'bytes=0-7'}});
                    return [response.status,response.headers.get('Content-Range')?.split('/')[0] + '/'];
                }
                JS));
            self::assertSame(3, $present->locator('.mediaTrack .mediaItem')->count());
            $present->locator('[data-slide-next]')->click();
            $present->locator('[data-slide-status]:text-is("2 / 3")')->waitFor();
            $present->reload();
            $present->locator('[data-motion-trigger=load][data-revealing]')->waitFor();
            $present->locator('[data-slide-status]:text-is("1 / 3")')->waitFor();
            $present->close();
            $frame->locator('.mediaGrid img')->first()->waitFor();
            $page->click('#builderPages button:text-is("Imported layout")');
            $page->frameLocator('#builderPreview')->locator('blockquote p [data-field=text]:text-is("Example quotation")')->waitFor();
            self::assertStringContainsString('page=home', $page->url());
            self::assertFileDoesNotExist($this->workspace . '/page.html');
            self::assertFileDoesNotExist($this->workspace . '/page-layout.json');
            $page->click('#builderSource');
            $page->waitForSelector('#builderSourceEditor.ace_editor');
            $page->waitForFunction("() => ace.edit('builderSourceEditor').getValue().includes('<!doctype html>')");
            $page->click('#builderBlockSource');
            $frame->locator('blockquote p')->click();
            $page->waitForFunction("ace.edit('builderSourceEditor').getValue().includes('Example quotation')");
            $inlineQuote = $frame->locator('blockquote [data-field=text]');
            $inlineQuote->dblclick();
            $inlineQuote->fill('Synced from the canvas');
            $inlineQuote->press('Escape');
            $page->waitForFunction("ace.edit('builderSourceEditor').getValue().includes('Synced from the canvas')");
            $page->evaluate(<<<'JS'
                () => ace.edit('builderSourceEditor').setValue(
                    '<article class="surface"><h2 style="color:#315981">Edited in HTML</h2><p>Live preview</p></article><script></script>', -1)
                JS);
            $frame->locator('h2:text-is("Edited in HTML")')->waitFor();
            self::assertStringContainsString('Unsupported tags', $page->locator('#builderSourceStatus')->textContent());
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $frame->locator('h2:text-is("Edited in HTML")')->waitFor();
            $zip = $this->exportSite($page);
            $sourceExport = $zip->getFromName('home.html');
            $zip->close();
            self::assertStringContainsString('Edited in HTML', $sourceExport);
            self::assertStringNotContainsString('<script></script>', $sourceExport);
            $page->click('#builderSource');
            $page->click('#builderBlockSource');
            $frame->locator('h2:text-is("Edited in HTML")')->click();
            $page->click('#builderSourceReset');
            $page->click('.decision [aria-label="Restore generated HTML"]');
            $frame->locator('blockquote p [data-field=text]:text-is("Synced from the canvas")')->waitFor();
            $frame->locator('blockquote [data-field=text]')->dblclick();
            $frame->locator('blockquote [data-field=text]')->fill('Recovered from this browser');
            $page->waitForFunction(<<<'JS'
                () => Object.keys(localStorage).some(key => key.startsWith('fileMagician.builderDraft.v1:')
                    && localStorage.getItem(key).includes('Recovered from this browser'))
                JS);
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            self::assertSame('Restored unsaved edits from this browser', $page->locator('#builderStatus')->textContent());
            $frame->locator('blockquote [data-field=text]:text-is("Recovered from this browser")')->waitFor();
            $page->click('#builderSource');
            $page->waitForSelector('#builderProjectFiles [aria-label="home.html"]');
            $page->click('#builderProjectFiles [aria-label="home.html"]');
            $page->evaluate(<<<'JS'
                () => ace.edit('builderSourceEditor').setValue(
                    '<!doctype html><html><head><link rel="stylesheet" href="css/site.css"></head>'
                    + '<body><main><h1>Full source page</h1><img src="img/mountain.webp"><img src="img/stitch-animated-svg-hero-waves.svg"></main></body></html>\n', -1)
                JS);
            $frame->locator('h1:text-is("Full source page")')->waitFor();
            // A project parameter can follow the media filename in the preview URL.
            $page->waitForFunction(<<<'JS'
                () => {
                    const images = document.querySelector('#builderPreview').contentDocument.images;
                    return ['Error pages/404-lost-compass.webp','Animated graphics/animated-svg-hero-waves.svg']
                        .every(file => Array.from(images).some(image => image.naturalWidth > 0
                            && new URL(image.src).searchParams.get('file') === file));
                }
                JS);
            $page->click('#builderProjectFiles [aria-label="css/site.css"]');
            $page->evaluate("ace.edit('builderSourceEditor').setValue('h1 { color: rgb(30, 60, 90); }', -1)");
            $page->waitForFunction(<<<'JS'
                () => {
                    const heading = document.querySelector('#builderPreview').contentDocument?.querySelector('h1');
                    return heading && getComputedStyle(heading).color === 'rgb(30, 60, 90)';
                }
                JS);
            $page->click('#builderProjectFiles [aria-label="js/site.js"]');
            $page->evaluate("ace.edit('builderSourceEditor').setValue('// Site JavaScript', -1)");
            $page->click('#builderAddSourceFile');
            $page->locator('#builderNewSourceFile input')->fill('css/components/custom.css');
            $page->locator('#builderNewSourceFile button')->click();
            $page->evaluate("ace.edit('builderSourceEditor').setValue('.custom { color: teal; }', -1)");
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $frame->locator('h1:text-is("Full source page")')->waitFor();
            $page->click('#builderSource');
            $page->locator('#builderFileSearch')->fill('custom.css');
            self::assertSame(1,$page->locator('#builderProjectFiles button')->count());
            $page->click('#builderProjectFiles [aria-label="css/components/custom.css"]');
            $page->waitForFunction("() => ace.edit('builderSourceEditor').getValue() === '.custom { color: teal; }'");
            $zip = $this->exportSite($page);
            self::assertStringContainsString('Full source page', $zip->getFromName('home.html'));
            self::assertSame('h1 { color: rgb(30, 60, 90); }', $zip->getFromName('css/site.css'));
            self::assertSame('// Site JavaScript', $zip->getFromName('js/site.js'));
            self::assertSame('.custom { color: teal; }', $zip->getFromName('css/components/custom.css'));
            self::assertSame($zip->getFromName('home.html'), $zip->getFromName('index.html'));
            self::assertNotFalse($zip->getFromName('contact.html'));
            $zip->close();
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testProjectPickerReusableComponentsIconsAndFormFields(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->setViewportSize(1440,480);
            $page->click('#builderIconsTab');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const search = document.querySelector('#builderIconSearch').getBoundingClientRect();
                    const category = document.querySelector('#builderIconCategory').getBoundingClientRect();
                    return search.top === category.top && search.right <= category.left;
                }
                JS));
            $iconGrid = $page->locator('#builderIconChoices button');
            $initialIcons = $iconGrid->count();
            self::assertGreaterThan(0,$initialIcons);
            $page->locator('#builderIconResults')->evaluate('node => { node.scrollTop = node.scrollHeight; }');
            $page->waitForFunction('(initial) => document.querySelector("#builderIconChoices").children.length > initial',$initialIcons);
            self::assertTrue($page->locator('#builderIconSearch')->isVisible());
            $page->setViewportSize(1440,900);
            $page->locator('#builderIconTarget')->selectOption('heading');
            $page->locator('#builderIconSearch')->fill('Sparkles');
            $page->click('#builderIconChoices button[aria-label="Use Sparkles icon"]');
            $frame = $page->frameLocator('#builderPreview');
            $frame->locator('h1 [data-fm-icon=Sparkles]')->waitFor();
            $frame->getByRole('button',['name'=>'Save as component'])->click();
            $page->locator('#builderComponentName')->fill('Reusable hero');
            $page->click('#builderSaveComponentForm button[type=submit]');
            $page->waitForSelector('#builderSaveComponentPanel[hidden]', ['state'=>'attached']);

            $page->click('#builderNewProject');
            $page->locator('#builderProjectName')->fill('Studio launch');
            $page->click('#builderStarterSites button[data-template="blank"]');
            $page->click('#builderProjectForm button[type=submit]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->waitForFunction("() => /site=[a-f0-9]{32}/.test(location.search)");
            $page->waitForFunction("() => document.querySelector('#builderProjectPicker').selectedOptions[0]?.textContent === 'Studio launch'");
            $page->locator('#builderPresetSearch')->fill('Reusable hero');
            $page->click('#builderPresets [data-category=hero] button[aria-label="Add reusable hero"]');
            $frame->locator('h1 [data-fm-icon=Sparkles]')->waitFor();
            $page->click('#builderPresets [data-category=hero] button[aria-label="Remove saved component Reusable hero"]');
            $page->click('.decision button[aria-label="Delete saved component"]');
            $page->locator('#builderPresets button[aria-label="Add reusable hero"]')->waitForHidden();
            $frame->locator('h1 [data-fm-icon=Sparkles]')->waitFor();
            $page->locator('#builderPresetSearch')->fill('');

            $page->click('#builderIconsTab');
            $page->locator('#builderIconSearch')->fill('Trapezoid');
            $page->locator('#builderIconChoices button[aria-label="Use Trapezoid icon"]')->waitFor();
            $page->evaluate(<<<'JS'
                () => new Promise((resolve,reject) => {
                    const request = indexedDB.open('fileMagician.imageIcons',1);
                    request.onupgradeneeded = () => request.result.createObjectStore('libraries');
                    request.onerror = () => reject(request.error);
                    request.onsuccess = () => {
                        const db = request.result;
                        const transaction = db.transaction('libraries','readwrite');
                        const data = document.createElement('canvas').toDataURL('image/png');
                        transaction.objectStore('libraries').put([{id:'1-2-3-4',name:'Shared graphic',data}],document.body.dataset.routeBase || '/');
                        transaction.oncomplete = () => { db.close(); resolve(); };
                        transaction.onerror = () => reject(transaction.error);
                    };
                })
                JS);
            $page->click('#builderImagesTab');
            $page->click('#builderImages button[aria-label="Add shared graphic"]');
            $frame->locator('img[alt="Shared graphic"]')->waitFor();
            $zip = $this->exportSite($page);
            self::assertStringStartsWith("\x89PNG",$zip->getFromName('img/library-1-2-3-4.png'));
            self::assertStringContainsString('src="img/library-1-2-3-4.png"',$zip->getFromName('index.html'));
            self::assertStringNotContainsString('base64,',$zip->getFromName('index.html'));
            $zip->close();
            $page->click('#builderPresetsTab');

            $page->click('#builderNewPage');
            $page->click('#builderPageTemplates button[data-template="blank"]');
            $page->locator('#builderPageName')->fill('Inquiry');
            $page->click('#builderPageForm button[type=submit]');
            $page->click('#builderPresets button[aria-label="Add contact form"]');
            $page->locator('#builderProperties details[open] label:has(span:text-is("Placeholder")) input')->fill('Your full name');
            $formSettings = $page->locator('#builderProperties');
            $addField = $formSettings->getByRole('button',['name'=>'Add field','exact'=>true]);
            $addField->locator('svg')->waitFor();
            $addField->click();
            $formSettings->locator('details[open] select[aria-label="Field type"]')->selectOption('select');
            $page->locator('#builderProperties details[open] label:has(span:text-is("Label")) input')->fill('Topic');
            $page->locator('#builderProperties details[open] label:has(span:text-is("Placeholder")) input')->fill('Choose a topic');
            $page->locator('#builderProperties details[open] textarea')->fill("Sales\nSupport");
            $page->locator('#builderProperties details[open] label:has(span:text-is("Required")) input')->check();
            $formSettings->locator('details[open] button[aria-label="Move up"]:has(svg)')->click();
            $formSettings->locator('select[aria-label="Form columns"]')->selectOption('3');
            $formSettings->locator('select[aria-label="Form labels"]')->selectOption('beside');
            $formSettings->locator('select[aria-label="Field style"]')->selectOption('filled');
            $formSettings->locator('select[aria-label="Choice style"]')->selectOption('pills');
            foreach (['date'=>'Appointment date','time'=>'Appointment time'] as $type => $label) {
                $addField->click();
                $activeField = $formSettings->locator('details[open]');
                $activeField->locator('select[aria-label="Field type"]')->selectOption($type);
                $activeField->locator('label:has(span:text-is("Label")) input')->fill($label);
                $activeField->locator('label:has(span:text-is("Submission name")) input')->fill('appointment_' . $type);
                $activeField->locator('select[aria-label="Field width"]')->selectOption('half');
                if ($type === 'date') $activeField->locator('label:has(span:text-is("Start on a new row")) input')->check();
            }
            $page->getByLabel('Form submission URL')->fill('https://example.com/contact');
            $frame->locator('input[name=name][placeholder="Your full name"]')->waitFor();
            $frame->locator('select[required] option:text-is("Support")')->waitFor(['state'=>'attached']);
            $grid = $frame->locator('.formFieldsGrid.formColumns-3');
            $grid->locator('.formWidth-half input[type=time]')->waitFor();
            self::assertTrue($grid->evaluate(<<<'JS'
                grid => {
                    const box = selector => grid.querySelector(selector).closest('.formFieldSlot').getBoundingClientRect();
                    const first = box('[name=name]'), second = box('[name=email]'), third = box('select');
                    const date = box('[type=date]'), time = box('[type=time]');
                    const label = grid.querySelector('[type=date]').previousElementSibling.getBoundingClientRect();
                    return first.y === second.y && second.y === third.y && first.x < second.x && second.x < third.x
                        && date.y === time.y && date.x < time.x && Math.abs(date.width - time.width) < 1
                        && label.right <= grid.querySelector('[type=date]').getBoundingClientRect().left;
                }
                JS));
            $page->click('#builderMobile');
            $page->waitForFunction('() => document.getElementById("builderPreview")?.contentWindow?.innerWidth <= 390');
            $mobileForm = $grid->evaluate(<<<'JS'
                grid => {
                    const date = grid.querySelector('[type=date]'), time = grid.querySelector('[type=time]');
                    const label = date.previousElementSibling.getBoundingClientRect();
                    const input = date.getBoundingClientRect();
                    return {labelBottom:label.bottom,inputTop:input.top,inputBottom:input.bottom,timeTop:time.getBoundingClientRect().top,
                        width:innerWidth,contentWidth:document.documentElement.scrollWidth};
                }
                JS);
            self::assertTrue($mobileForm['labelBottom'] <= $mobileForm['inputTop'] && $mobileForm['inputBottom'] < $mobileForm['timeTop']
                && $mobileForm['contentWidth'] <= $mobileForm['width'],json_encode($mobileForm));
            $page->click('#builderDesktop');
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $id = $page->locator('#builderProjectPicker')->inputValue();
            $page->locator('#builderProjectPicker')->selectOption('');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->locator('#builderProjectPicker')->selectOption($id);
            $page->waitForSelector('.studioBar #builderPages[role=tablist] button:text-is("Inquiry")');
            $page->locator('#builderPages button[aria-selected=true]')->press('End');
            $page->waitForSelector('#builderPages [role=tab][aria-selected=true]:text-is("Inquiry")');
            self::assertStringContainsString('page=inquiry', $page->url());
            $page->locator('#builderPages button[aria-selected=true]')->press('ArrowLeft');
            $page->waitForSelector('#builderPages [role=tab][aria-selected=true]:text-is("Home")');
            $page->click('#builderPages button:text-is("Inquiry")');
            $frame->locator('select[required] option:text-is("Support")')->waitFor(['state'=>'attached']);
            $page->click('#builderPages [role=tab]:text-is("Home")');
            $inquiry = $page->locator('#builderPages [role=tab]:text-is("Inquiry")');
            $inquiry->dblclick();
            $page->locator('#builderPages input[aria-label="Page name"]')->fill('Client inquiry');
            $page->locator('#builderPages input[aria-label="Page name"]')->press('Enter');
            $page->waitForSelector('#builderPages [role=tab][aria-selected=true]:text-is("Client inquiry")');
            self::assertStringContainsString('page=inquiry', $page->url());
            $page->locator('#builderPages [role=tab]:text-is("Client inquiry")')->dragTo(
                $page->locator('#builderPages [role=tab]:text-is("Home")'),
                ['targetPosition'=>['x'=>2,'y'=>12]]
            );
            $page->waitForSelector('#builderPages [role=tab]:first-child:text-is("Client inquiry")');
            $page->locator('#builderPages [role=tab]:first-child')->click(['button'=>'right']);
            $page->click('#builderPageMenu button[data-page-action=duplicate]');
            $copy = $page->locator('#builderPages [role=tab]:text-is("Client inquiry copy")');
            $copy->waitFor();
            $frame->locator('input[name=name][placeholder="Your full name"]')->waitFor();
            $copy->click(['button'=>'right']);
            $page->click('#builderPageMenu button[data-page-action=delete]');
            $page->click('.decision:not([inert]) button[aria-label="Cancel"]');
            self::assertSame(1,$copy->count());
            $copy->click(['button'=>'right']);
            $page->click('#builderPageMenu button[data-page-action=delete]');
            $page->click('.decision:not([inert]) button[aria-label="Delete page"]');
            $copy->waitFor(['state'=>'detached']);
            $zip = $this->exportSite($page);
            self::assertStringContainsString('data-fm-icon="Sparkles"', $zip->getFromName('index.html'));
            self::assertStringContainsString('<title>Client inquiry</title>', $zip->getFromName('inquiry.html'));
            self::assertStringContainsString('placeholder="Your full name"', $zip->getFromName('inquiry.html'));
            self::assertStringContainsString('<option>Support</option>', $zip->getFromName('inquiry.html'));
            self::assertStringContainsString('formFieldsLayout fields-filled choices-pills', $zip->getFromName('inquiry.html'));
            self::assertStringContainsString('class="formFieldsGrid formColumns-3"', $zip->getFromName('inquiry.html'));
            self::assertStringContainsString('formWidth-half formNewRow formLabels-beside', $zip->getFromName('inquiry.html'));
            self::assertStringContainsString('type="time" name="appointment_time"', $zip->getFromName('inquiry.html'));
            self::assertStringContainsString('data-fm-icon="Sparkles"', $zip->getFromName('home.html'));
            $zip->close();
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testPublishingSeoColorModesNavigationAndDeployedInsights(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderPresets button[aria-label="Add dropdown navigation"]');
            $dropdownTrigger = $page->locator('#builderProperties label:has(span:text-is("Open dropdowns")) select');
            self::assertSame('hover',$dropdownTrigger->inputValue());
            $dropdownTrigger->selectOption('click');
            $canvas = $page->frameLocator('#builderPreview');
            $dropdownIcon = $page->locator('#builderProperties label:has(span:text-is("Dropdown icon")) select');
            $dropdownIconPosition = $page->locator('#builderProperties label:has(span:text-is("Dropdown icon position")) select');
            $clickOnly = $canvas->locator('.siteDropdown:not(.dropdown-hover) summary');
            $clickOnly->hover();
            self::assertSame(false,$clickOnly->evaluate('summary => summary.parentElement.open'));
            $clickOnly->locator('[data-fm-icon="ChevronDown"]:last-child')->waitFor();
            $dropdownIcon->selectOption('none');
            $clickOnly->locator('[data-fm-icon]')->waitForHidden();
            $dropdownIcon->selectOption('ArrowDown');
            $dropdownIconPosition->selectOption('left');
            $clickOnly->locator('[data-fm-icon="ArrowDown"]')->waitFor();
            $firstMenuLabel = $canvas->locator('.siteHeader nav > a [data-field=menu-0]');
            $firstMenuLabel->dblclick();
            $firstMenuLabel->fill('Start here');
            $firstMenuLabel->press('Enter');
            self::assertSame('Start here',$page->locator('#builderProperties input[data-property=menu-0]')->inputValue());
            $page->click('#builderProperties summary:text-is("Menu spacing and corners")');
            $page->locator('label:has(span:text-is("Menu radius (px)")) input')->fill('20');
            $page->locator('label:has(span:text-is("Menu horizontal padding (px)")) input')->fill('24');
            $dropdownTrigger->selectOption('hover');
            $menuSearch = $page->locator('#builderProperties label:has(span:text-is("Menu search")) select');
            $menuSearch->selectOption('bar');
            $searchPosition = $page->locator('#builderProperties label:has(span:text-is("Search position")) select');
            $searchPosition->selectOption('header-start');
            $searchField = $canvas->locator('.siteHeader > .siteSearch:first-child .siteSearchField');
            $searchField->waitFor();
            self::assertTrue($searchField->evaluate(<<<'JS'
                field => {
                    const outer = field.getBoundingClientRect();
                    const icon = field.querySelector('button').getBoundingClientRect();
                    const input = field.querySelector('input').getBoundingClientRect();
                    return icon.left >= outer.left && icon.right <= input.left && input.right <= outer.right
                        && getComputedStyle(field.querySelector('button')).borderLeftWidth === '0px';
                }
                JS));
            $dragControl = function ($trigger,string $slot, int $gap = 0) use ($page,$canvas): void {
                $trigger->evaluate('node => node.scrollIntoView({block:"center"})');
                $from = $trigger->boundingBox();
                $header = $canvas->locator('.siteHeader');
                $header->evaluate('node => { node.dataset.dragCheck = "same"; }');
                $before = $header->boundingBox();
                $mouse = $page->mouse();
                $mouse->move($from['x'] + $from['width'] / 2,$from['y'] + $from['height'] / 2);
                $mouse->down();
                $mouse->move($from['x'] + $from['width'] / 2 + 8,$from['y'] + $from['height'] / 2);
                $markers = $canvas->locator('[data-control-slot="' . $slot . '"]');
                $target = $gap < 0 ? $markers->last() : $markers->nth($gap);
                $target->waitFor();
                self::assertSame($before['height'],$header->boundingBox()['height']);
                $to = $target->boundingBox();
                $mouse->move($to['x'] + $to['width'] / 2,$to['y'] + $to['height'] / 2);
                $canvas->locator('[data-control-slot="' . $slot . '"][data-drop-active]')->waitFor();
                $mouse->up();
                self::assertSame('same',$header->getAttribute('data-drag-check'));
            };
            $dragControl($searchField->locator('button'),'menu-start');
            $canvas->locator('.siteNavigation > .siteSearch:first-child input')->waitFor();
            self::assertSame('menu-start',$searchPosition->inputValue());
            $dragControl($canvas->locator('.siteNavigation .siteSearch button[type=submit]'),'menu-custom');
            $canvas->locator('.siteNavigation > a:first-child + .siteSearch')->waitFor();
            self::assertSame('menu-custom',$searchPosition->inputValue());
            $page->locator('#builderProperties label:has(span:text-is("Search icon side")) select')->selectOption('right');
            $canvas->locator('.siteSearchField.search-icon-right > input + button')->waitFor();
            $page->getByLabel('Menu font size (px)', ['exact'=>true])->fill('14');
            $searchPosition->selectOption('menu-end');
            $menuSearch->selectOption('icon');
            $page->click('#builderProperties summary:text-is("Top ribbon")');
            $ribbon = $page->getByLabel('Ribbon style');
            self::assertCount(11,$ribbon->locator('option')->all());
            $ribbon->selectOption('gradient');
            $page->getByLabel('Top bar font size (px)', ['exact'=>true])->fill('12');
            $page->getByLabel('Ribbon corner radius (px)', ['exact'=>true])->fill('0');
            $page->getByLabel('Space below ribbon (px)', ['exact'=>true])->fill('8');
            $page->getByLabel('Ribbon link border width (px)', ['exact'=>true])->fill('0');
            $page->getByLabel('Contact email')->fill('hello@example.test');
            $page->getByLabel('Contact phone')->fill('+1 202 555 0123');
            $page->locator('#builderProperties')->getByRole('button',['name'=>'Add ribbon link'])->click();
            $page->getByLabel('Link label',['exact'=>true])->fill('Help center');
            $page->getByLabel('Link URL',['exact'=>true])->fill('https://example.test/help');
            $canvas->locator('.ribbon-gradient a[href="mailto:hello@example.test"]')->waitFor();
            $ribbonLink = $canvas->locator('.siteRibbon [data-field="ribbon-link-0"]');
            $ribbonLink->dblclick();
            $ribbonLink->fill('Order help');
            $ribbonLink->press('Enter');
            self::assertSame('Order help',$page->locator('#builderProperties input[data-property="ribbon-link-0"]')->inputValue());
            $menuSettings = $page->locator('#builderProperties');
            $menuSettings->locator('label:has(span:text-is("Default dropdown layout")) select')->selectOption('mega');
            $explore = $menuSettings->locator('summary[data-menu-label=menu-1]');
            $explore->evaluate('node => { node.parentElement.open = true; }');
            $explore->locator('..')->locator('label:has(span:text-is("Dropdown layout")) select')->selectOption('standard');
            $about = $menuSettings->locator('summary[data-menu-label=menu-2]');
            $about->evaluate('node => { node.parentElement.open = true; }');
            $about->locator('..')->getByRole('button',['name'=>'Add dropdown link'])->click();
            $canvas->locator('.siteDropdown:not(.siteDropdownMega) > summary:has([data-field=menu-1])')->waitFor();
            $canvas->locator('.siteDropdownMega > summary:has([data-field=menu-2])')->waitFor();
            $page->click('#builderPresets button[aria-label="Add editorial hero"]');
            $page->click('#builderProperties summary:text-is("Spacing")');
            self::assertSame('',$page->getByLabel('Vertical padding (px)', ['exact'=>true])->inputValue());
            $canvas->locator('.splitHero')->waitFor();
            self::assertTrue($canvas->locator('.splitHero')->evaluate(<<<'JS'
                node => {
                    const style = getComputedStyle(node);
                    return parseFloat(style.paddingTop) >= 28 && style.borderTopLeftRadius === '12px';
                }
                JS));
            $page->getByLabel('Vertical padding (px)', ['exact'=>true])->fill('6');
            $page->getByLabel('Component corner radius (px)', ['exact'=>true])->fill('0');
            $heroSurface = $canvas->locator('section[style*="--component-radius:0px"] > .splitHero');
            $heroSurface->waitFor();
            self::assertSame(['6px','0px'],$heroSurface->evaluate('node => [getComputedStyle(node).paddingTop,getComputedStyle(node).borderTopLeftRadius]'));
            $page->getByLabel('Top margin (px)', ['exact'=>true])->fill('24');
            $page->getByLabel('Bottom margin (px)', ['exact'=>true])->fill('12');
            $heroButton = $canvas->locator('.splitHero .button [data-field=button]');
            $heroButton->dblclick();
            $heroButton->fill('See the studio');
            $heroButton->press('Enter');
            $page->click('#builderIconsTab');
            $page->locator('#builderIconSearch')->fill('Sparkles');
            $icon = $page->locator('#builderIconChoices button[aria-label="Use Sparkles icon"]');
            $icon->evaluate('node => node.scrollIntoView({block:"nearest"})');
            $heroButton->evaluate('node => node.scrollIntoView({block:"nearest"})');
            $source = $icon->boundingBox();
            $target = $heroButton->boundingBox();
            $mouse = $page->mouse();
            $mouse->move($source['x'] + $source['width'] / 2,$source['y'] + $source['height'] / 2);
            $mouse->down();
            $mouse->move($target['x'] + 2,$target['y'] + 4);
            $mouse->move($target['x'] + 6,$target['y'] + 4);
            $mouse->up();
            $canvas->locator('.splitHero .button [data-fm-icon=Sparkles]')->waitFor();
            $page->locator('#builderIconTarget')->selectOption('button');
            $page->locator('#builderIconPosition')->selectOption('inside');
            $page->locator('#builderIconOffset')->fill('3');
            $page->locator('#builderIconOffset')->press('Tab');
            $page->locator('#builderIconAnimation')->selectOption('lift');
            $canvas->locator('.splitHero .button [data-icon-position=inside][data-icon-animation=lift]')->waitFor();
            $page->click('#builderPresetsTab');
            $buttonIcon = $canvas->locator('.splitHero .button [aria-label="Edit Sparkles icon"]');
            $buttonIcon->click();
            self::assertTrue($page->locator('#builderIconOptions')->isVisible());
            self::assertSame('button',$page->locator('#builderIconTarget')->inputValue());
            self::assertSame('3',$page->locator('#builderIconOffset')->inputValue());
            $page->locator('#builderIconPosition')->selectOption('after');
            $canvas->locator('.splitHero .button [data-edit-icon=button][data-icon-position=after]')->waitFor();
            self::assertSame('See the studio',$heroButton->textContent());
            $page->click('#builderPresetsTab');
            $buttonIcon->press('Enter');
            $page->click('#builderClearIcon');
            $buttonIcon->waitForHidden();
            self::assertSame('See the studio',$heroButton->textContent());
            $page->click('#builderUndo');
            $canvas->locator('.splitHero .button [data-edit-icon=button][data-icon-position=after]')->waitFor();
            $buttonIcon->click();
            $page->locator('#builderIconPosition')->selectOption('inside');
            $canvas->locator('.splitHero .button [data-icon-position=inside][data-icon-animation=lift]')->waitFor();
            $page->click('#builderImagesTab');
            $page->click('#builderImages button[aria-label="Add lost compass"]');
            $page->locator('label:has(span:text-is("Opacity (%)")) input')->fill('60');
            $page->locator('label:has(span:text-is("Padding (px)")) input')->fill('12');
            $page->locator('label:has(span:text-is("Border width (px)")) input')->fill('3');
            $page->locator('label:has(span:text-is("Corner radius (px)")) input')->fill('16');
            $page->locator('#builderProperties label:has-text("Use as block background") input')->check();
            $page->locator('label:has(span:text-is("Fit")) select')->selectOption('cover');
            $page->locator('label:has(span:text-is("Parallax strength (%)")) input')->fill('40');
            $canvas->locator('.builderImageBackground [data-image-parallax="40"] img')->waitFor();
            $page->click('#builderPresetsTab');
            $page->click('#builderPresets button[aria-label="Add pricing plans"]');
            $canvas->locator('.splitHero h1')->waitFor();
            $canvas->locator('.collection-pricingGrid .planPrice')->first()->waitFor();
            $page->click('#builderPresets button[aria-label="Add site footer"]');

            $page->click('#builderThemeTab');
            $page->click('#builderThemePanel summary:text-is("Component defaults")');
            $page->locator('#builderComponentRadius')->fill('8');
            $page->locator('#builderComponentRadius')->press('Tab');
            $page->locator('#builderFooterRadius')->fill('3');
            $page->locator('#builderFooterRadius')->press('Tab');
            $page->waitForFunction('() => {
                const frame = document.querySelector("#builderPreview");
                const footer = frame.contentDocument?.querySelector(".siteFooter");
                return footer && frame.contentWindow.getComputedStyle(footer).borderTopLeftRadius === "3px";
            }');
            self::assertSame('0px',$canvas->locator('.siteRibbonContent')->first()->evaluate('node => getComputedStyle(node).borderTopLeftRadius'));
            $page->locator('#builderComponentPaddingBlock')->fill('4');
            $page->locator('#builderComponentPaddingBlock')->press('Tab');
            $page->locator('#builderSiteFontSize')->fill('15');
            $page->locator('#builderSiteFontSize')->press('Tab');
            $page->locator('#builderSiteWidth')->selectOption('full');
            $page->locator('#builderAppearanceMode')->selectOption('system');
            $page->locator('#builderAppearanceToggle')->check();
            $page->locator('#builderPreviewTheme')->selectOption('dark');
            $canvas->locator('html[data-site-theme=dark]')->waitFor();
            $canvas->locator('header button[data-site-theme-switch][aria-label="Switch to light mode"]')->click();
            $canvas->locator('html[data-site-theme=light]')->waitFor();
            $page->locator('#builderThemeControl')->selectOption('system');
            $canvas->locator('header [data-theme-trigger]')->waitFor();
            $page->locator('#builderThemePlacement')->selectOption('header-start');
            $canvas->locator('header > [data-site-theme-switch]:first-child')->waitFor();
            $dragControl($canvas->locator('header > [data-site-theme-switch] [data-theme-trigger]'),'menu-start');
            $canvas->locator('.siteNavigation > [data-site-theme-switch]:first-child')->waitFor();
            self::assertSame('menu-start',$page->locator('#builderThemePlacement')->inputValue());
            $dragControl($canvas->locator('.siteNavigation [data-theme-trigger]'),'menu',-1);
            $canvas->locator('.siteNavigation > .siteSearch + [data-site-theme-switch]')->waitFor();
            $page->locator('#builderThemeShape')->selectOption('square');
            $canvas->locator('.siteNavigation > .siteSearch + [data-site-theme-switch][data-theme-shape=square]')->waitFor();
            $page->locator('#builderThemePlacement')->selectOption('topbar');
            $canvas->locator('.siteRibbonContent > [data-site-theme-switch]')->waitFor();
            $page->locator('#builderThemePlacement')->selectOption('menu');
            $page->locator('#builderThemeShape')->selectOption('circle');
            $page->locator('#builderThemeBorder')->uncheck();
            $switcher = $canvas->locator('header .siteNavigation > [data-theme-shape=circle][data-theme-borderless] [data-theme-trigger]');
            $switcher->waitFor();
            self::assertSame(['44px','44px','50%','0px'],$switcher->evaluate(<<<'JS'
                button => {
                    const style = getComputedStyle(button);
                    return [style.width,style.height,style.borderTopLeftRadius,style.borderTopWidth];
                }
                JS));
            $page->locator('#builderThemePlacement')->selectOption('below');
            $canvas->locator('main ~ [data-site-theme-switch]')->waitFor();
            $page->locator('#builderThemePlacement')->selectOption('header');

            $canvas->locator('.siteBrand strong')->click();
            $page->click('#builderBlockTab');
            $page->locator('#builderProperties [data-sticky-header]')->check();
            $canvas->locator('.siteStickyHeader > .siteHeader')->waitFor();

            $page->click('#builderNewPage');
            $page->click('#builderPageTemplates button[data-template="services"]');
            $page->locator('#builderPageForm button[type=submit]')->click();
            $page->click('#builderPublishTab');
            $page->locator('#builderLazyMedia')->uncheck();
            $page->locator('#builderSeoslug')->fill('design-services');
            $page->locator('#builderSeotitle')->fill('Design services for small teams');
            $page->locator('#builderSeodescription')->fill('A small studio for websites and product design.');
            $page->locator('#builderSeokeywords')->fill('studio, web design');
            $page->click('#builderPublishPanel summary:text-is("Site URL and sitemap")');
            $page->locator('#builderPublishbase')->fill('https://example.test/demo/');
            $page->locator('#builderPublishPanel summary:text-is("Integrations")')->press('Enter');
            $page->locator('#builderPublishga')->fill('G-TEST1234');
            $page->locator('#builderPublishpixel')->fill('123456789');
            $page->locator('#builderPublishwhatsapp')->fill('+1 202 555 0123');
            $page->locator('#builderPublishfacebook')->fill('https://www.facebook.com/example');
            $page->locator('#builderPublishchat')->fill('https://example.test/support/');
            $page->locator('#builderPublishPanel summary:text-is("Page insights")')->press('Enter');
            self::assertSame('https://example.test/demo/design-services.html?page-insights=1',
                $page->locator('#builderLiveInsights')->getAttribute('href'));
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');

            $zip = $this->exportSite($page);
            $home = $zip->getFromName('index.html');
            self::assertStringContainsString('Start here',$home);
            self::assertMatchesRegularExpression('~>See<span[^>]+data-icon-position="inside"[^>]*>.*?</span> the studio</a>~s',$home);
            self::assertStringContainsString('data-fm-icon="Sparkles"',$home);
            self::assertStringNotContainsString('data-edit-icon=',$home);
            self::assertStringContainsString('--menu-radius:20px;--menu-padding-inline:24px',$home);
            self::assertStringContainsString('--ribbon-radius:0px;--ribbon-gap:8px',$home);
            self::assertStringContainsString('--ribbon-link-border:0px',$home);
            self::assertStringContainsString('href="https://example.test/help">Order help</a>',$home);
            self::assertStringContainsString('data-theme-shape="circle" data-theme-borderless',$home);
            self::assertStringContainsString('margin-block-start:24px;margin-block-end:12px',$home);
            self::assertStringContainsString('--image-opacity:0.6',$home);
            self::assertStringContainsString('--image-padding:12px',$home);
            self::assertStringContainsString('--image-border-width:3px',$home);
            self::assertStringContainsString('data-image-parallax="40"',$home);
            $service = $zip->getFromName('design-services.html');
            $sitemap = $zip->getFromName('sitemap.xml');
            self::assertStringContainsString('<title>Design services for small teams</title>', $service);
            self::assertStringContainsString('name="description" content="A small studio for websites and product design."', $service);
            self::assertStringContainsString('rel="canonical" href="https://example.test/demo/design-services.html"', $service);
            self::assertStringContainsString('<loc>https://example.test/demo/design-services.html</loc>', $sitemap);
            self::assertStringContainsString('Sitemap: https://example.test/demo/sitemap.xml', $zip->getFromName('robots.txt'));
            self::assertStringContainsString('href="design-services.html"', $home);
            self::assertStringContainsString('href="https://wa.me/12025550123"', $home);
            self::assertStringContainsString('data-ga="G-TEST1234" data-pixel="123456789"', $home);
            $published = $this->home . '/published';
            mkdir($published);
            self::assertTrue($zip->extractTo($published));
            $zip->close();
            $this->root = $published;
            $host = $this->server();
            $live = $browser->newPage();
            $live->setViewportSize(420,900);
            $live->emulateMedia(['colorScheme'=>'dark']);
            $live->goto($host->url . 'index.html?page-insights=1');
            $live->locator('.siteInsights p:has-text("Navigation TTFB")')->waitFor();
            $live->locator('.siteInsights p:has-text("Cache TTL · No explicit TTL")')->waitFor();
            $live->locator('.siteInsights button:text-is("Close")')->click();
            self::assertSame(0,$live->locator('script[src*="googletagmanager"],script[src*="connect.facebook"]')->count());
            $live->evaluate(<<<'JS'
                () => {
                    window.requestedTags = [];
                    const append = document.head.append.bind(document.head);
                    document.head.append = node => {
                        if (node.tagName === 'SCRIPT') window.requestedTags.push(node.src);
                        else append(node);
                    };
                }
                JS);
            $live->locator('[data-allow-analytics]')->check();
            $live->locator('[data-save-consent]')->click();
            self::assertSame(['https://www.googletagmanager.com/gtag/js?id=G-TEST1234'],$live->evaluate('window.requestedTags'));
            self::assertSame('full',$live->locator('html')->getAttribute('data-site-width'));
            self::assertSame(420,$live->locator('main')->evaluate('main => main.clientWidth'));
            $live->evaluate('window.scrollTo(0, 0)');
            $live->locator('.siteRibbon a[href="tel:+12025550123"]')->waitFor();
            self::assertTrue($live->locator('.siteRibbon a[href="tel:+12025550123"]')->evaluate(<<<'JS'
                link => {
                    const style = getComputedStyle(link);
                    return style.textDecorationLine === 'none' && style.borderTopWidth === '0px'
                        && parseFloat(style.columnGap) > 0;
                }
                JS));
            self::assertSame('0px',$live->locator('.siteRibbonContent')->evaluate('node => getComputedStyle(node).borderRadius'));
            self::assertSame('0px',$live->locator('main')->evaluate('node => getComputedStyle(node).paddingTop'));
            self::assertSame('15px',$live->locator('html')->evaluate('node => getComputedStyle(node).fontSize'));
            self::assertSame('14px',$live->locator('.siteHeader')->evaluate('node => getComputedStyle(node).fontSize'));
            self::assertSame('12px',$live->locator('.siteRibbonContent')->evaluate('node => getComputedStyle(node).fontSize'));
            self::assertSame(['4px','8px'],$live->locator('.collection-pricingGrid')->evaluate(
                'node => [getComputedStyle(node).paddingTop,getComputedStyle(node).borderTopLeftRadius]'));
            self::assertTrue($live->locator('.siteRibbonContent')->evaluate(<<<'JS'
                node => {
                    const {width} = node.getBoundingClientRect();
                    const style = getComputedStyle(node);
                    return width === document.querySelector('main').clientWidth
                        && parseFloat(style.paddingInlineStart) >= 16 && parseFloat(style.paddingInlineEnd) >= 16;
                }
                JS));
            $live->locator('.siteRibbon a[href="https://example.test/help"]')->waitFor();
            $live->evaluate('window.scrollTo(0, document.querySelector(".siteStickyHeader").getBoundingClientRect().top + scrollY + 160)');
            $live->locator('.siteRibbon[data-collapsed]')->waitFor(['state'=>'attached']);
            $placementAfterScroll = $live->locator('.siteStickyHeader')->evaluate(<<<'JS'
                section => ({
                    scroll:scrollY, top:section.getBoundingClientRect().top,
                    position:getComputedStyle(section).position, mainHeight:section.parentElement.clientHeight,
                })
                JS);
            self::assertTrue($placementAfterScroll['scroll'] > 0 && abs($placementAfterScroll['top']) <= 1
                && $placementAfterScroll['position'] === 'sticky',json_encode($placementAfterScroll));
            $live->locator('.siteDropdown:not(.siteDropdownMega) > summary:has(.siteDropdownLabel:text-is("Explore"))')->waitFor(['state'=>'attached']);
            $live->locator('.siteDropdownMega > summary:has(.siteDropdownLabel:text-is("About"))')->waitFor(['state'=>'attached']);
            $live->evaluate('window.scrollTo(0, 0)');
            $live->locator('.siteRibbon:not([data-collapsed])')->waitFor();
            $theme = $live->locator('header [data-theme-trigger]');
            $theme->click();
            $options = $live->locator('.siteThemeChoices:popover-open');
            $options->waitFor();
            $placement = $options->evaluate(<<<'JS'
                panel => {
                    const {left,right,top,bottom,width} = panel.getBoundingClientRect();
                    const choice = panel.querySelector('[data-theme-choice=dark]');
                    const box = choice.getBoundingClientRect();
                    return {left,right,top,bottom,width,innerWidth,innerHeight,
                        hittable:choice.contains(document.elementFromPoint(box.left + box.width / 2,box.top + box.height / 2))};
                }
                JS);
            self::assertTrue($placement['width'] >= 155 && $placement['left'] >= 0 && $placement['right'] <= $placement['innerWidth']
                && $placement['top'] >= 0 && $placement['bottom'] <= $placement['innerHeight'] && $placement['hittable'],json_encode($placement));
            $live->locator('[data-theme-choice=light]')->click();
            self::assertSame('light',$live->locator('html')->getAttribute('data-site-theme'));
            $theme->click();
            $live->locator('[data-theme-choice=system]')->click();
            self::assertSame('system',$live->locator('html')->getAttribute('data-site-theme'));
            $live->setViewportSize(320,740);
            $theme->click();
            $options->waitFor();
            self::assertTrue($options->evaluate('panel => panel.getBoundingClientRect().right <= innerWidth'));
            $theme->press('Escape');
            $options->waitForHidden();
            self::assertSame('false',$theme->getAttribute('aria-expanded'));
            self::assertSame('eager',$live->locator('.builderImageBackground img')->first()->getAttribute('loading'));
            $menuToggle = $live->locator('button.siteMenuToggle');
            $navigation = $live->locator('.siteNavigation');
            self::assertFalse($navigation->isVisible());
            self::assertSame('false',$menuToggle->getAttribute('aria-expanded'));
            $menuToggle->click();
            self::assertSame('true',$menuToggle->getAttribute('aria-expanded'));
            self::assertTrue($navigation->evaluate(<<<'JS'
                nav => {
                    const menu = nav.previousElementSibling.getBoundingClientRect();
                    const link = nav.querySelector(':scope > a:not(.button)').getBoundingClientRect();
                    return getComputedStyle(nav).flexDirection === 'column' && nav.getBoundingClientRect().top >= menu.bottom
                        && link.height >= 44 && document.documentElement.scrollWidth <= innerWidth;
                }
                JS));
            $live->locator('[data-search-toggle]')->click();
            $search = $live->locator('.siteSearch input');
            $search->fill('Design services');
            $live->locator('.siteSearchResults a[href="design-services.html"]')->waitFor();
            $search->press('Escape');
            self::assertFalse($search->isVisible());
            self::assertTrue($navigation->isVisible());
            $live->locator('.siteDropdown summary:has(.siteDropdownLabel:text-is("Explore"))')->click();
            $menuLink = $live->locator('.siteDropdown a[href="design-services.html"]');
            self::assertTrue($menuLink->isVisible());
            self::assertSame('none',$menuLink->evaluate('link => getComputedStyle(link).textDecorationLine'));
            $live->locator('.siteDropdown summary:has(.siteDropdownLabel:text-is("Explore"))')->press('Escape');
            self::assertFalse($menuLink->isVisible());
            $menuToggle->press('Escape');
            self::assertFalse($navigation->isVisible());

            $live->setViewportSize(1100,900);
            $live->goto($host->url . 'index.html');
            $summary = $live->locator('.siteDropdown summary:has(.siteDropdownLabel:text-is("Explore"))');
            $summary->locator('[data-fm-icon="ArrowDown"]')->waitFor();
            self::assertSame('ArrowDown',$summary->evaluate('node => node.firstElementChild.querySelector("[data-fm-icon]").dataset.fmIcon'));
            self::assertSame('none',$summary->evaluate('node => getComputedStyle(node).listStyleType'));
            $summary->hover();
            $menuLink->waitFor();
            $menuLink->hover();
            self::assertTrue($menuLink->isVisible());
            $live->locator('.splitHero h1')->hover();
            $menuLink->waitForHidden();
            $summary->press('Enter');
            self::assertTrue($menuLink->isVisible());
            $summary->press('Escape');
            self::assertFalse($menuLink->isVisible());
            $page->click('#builderSource');
            $page->waitForSelector('#builderSourceEditor.ace_editor');
            $page->evaluate(<<<'JS'
                () => ace.edit('builderSourceEditor').setValue(
                    '<!doctype html><html><head><link rel="stylesheet" href="css/site.css"></head><body>'
                    + '<header>Utility header</header><main><section style="margin-block-start:24px">'
                    + '<header class="siteHeader"><button data-site-theme-switch hidden>Obsolete control</button>'
                    + '<nav><a href="mailto:hello@example.test">Contact</a></nav></header></section></main></body></html>', -1)
                JS);
            $canvas->locator('body > header:text-is("Utility header")')->waitFor();
            $canvas->locator('header.siteHeader [data-site-theme-switch]')->waitFor();
            self::assertSame(1,$canvas->locator('[data-site-theme-switch]')->count());
            self::assertSame(0,$canvas->locator('button:text-is("Obsolete control")')->count());
            self::assertSame('24px',$canvas->locator('main > section')->evaluate('node => getComputedStyle(node).marginBlockStart'));
            self::assertSame('mailto:hello@example.test',$canvas->locator('header.siteHeader nav a')->getAttribute('href'));
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testSectionVariantsAndStarterSites(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $category = $page->locator('#builderPresetCategory');
            foreach (['top','menu','hero','banner','content','media','catalog','product','pricing','reviews','cta','form','elements','footer'] as $option) {
                $category->selectOption($option);
                self::assertGreaterThanOrEqual(10,$page->locator('#builderPresets .builderComponentCard > button:first-child')->count(),$option);
            }
            self::assertSame(0,$page->locator('#builderPresets .builderCardLabel')->count());
            $category->selectOption('menu');
            $page->locator('#builderPresetSearch')->fill('mega menu with image');
            self::assertSame(1,$page->locator('#builderPresets .builderComponentCard > button:first-child')->count());
            $page->click('#builderPresets button[aria-label="Add mega menu with image"]');
            $canvas = $page->frameLocator('#builderPreview');
            $canvas->locator('.siteDropdownMega img')->waitFor(['state'=>'attached']);
            $page->locator('#builderPresetSearch')->fill('dark utility ribbon with click menu');
            $page->click('#builderPresets button[aria-label="Add dark utility ribbon with click menu"]');
            $canvas->locator('.ribbon-dark + header.menu-bold .siteDropdown:not(.dropdown-hover)')->waitFor();
            $page->getByRole('button',['name'=>'Use Atelier Studio sample logo'])->waitFor();
            $page->click('.builderSampleLogos button[aria-label="Use Orbit Mark sample logo"]');
            $page->getByLabel('Show logo without the brand text')->check();
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentDocument.querySelector(".ribbon-dark + header .siteBrand img")?.naturalWidth > 0');
            $page->locator('#builderPresetSearch')->fill('multi-level menu');
            $page->click('#builderPresets button[aria-label="Add multi-level menu"]');
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            $canvas->locator('.siteDropdownMega img')->waitFor(['state'=>'attached']);
            $zip = $this->exportSite($page);
            $home = $zip->getFromName('index.html');
            self::assertStringContainsString('siteDropdownMega',$home);
            self::assertStringContainsString('src="img/product-ceramic-desk-lamp.webp"',$home);
            self::assertStringContainsString('Featured product',$home);
            self::assertStringContainsString('src="img/site-logo-orbit-mark.webp"',$home);
            self::assertStringContainsString('class="siteBrandName">Beacon Support',$home);
            self::assertNotFalse($zip->getFromName('img/site-logo-orbit-mark.webp'));
            self::assertFalse($zip->getFromName('img/logo-beacon.webp'));
            $preview = $browser->newPage();
            $preview->setViewportSize(1350,800);
            $preview->setContent(str_replace(
                ['<link rel="stylesheet" href="css/site.css">','<script src="js/site.js" defer></script>','</body>'],
                ['<style>' . $zip->getFromName('css/site.css') . '</style>','','<script>' . $zip->getFromName('js/site.js') . '</script></body>'],
                $home,
            ));
            $preview->locator('.siteDropdownMega > summary')->hover();
            $preview->locator('.siteDropdownMega a:text-is("Featured product")')->waitFor();
            $preview->locator('.siteDropdownMega > summary')->press('Escape');
            $nested = $preview->locator('.siteDropdownNested')->first();
            $parent = $preview->locator('.siteDropdown:has(.siteDropdownNested) > summary');
            $parent->hover();
            $nested->locator(':scope > summary')->hover();
            $nested->locator('a:text-is("Featured product")')->hover();
            $nestedPlacement = $nested->evaluate(<<<'JS'
                menu => {
                    const box = menu.getBoundingClientRect();
                    const panel = menu.querySelector(':scope > div').getBoundingClientRect();
                    return {left:panel.left,right:box.right,top:panel.top,rowTop:box.top,flipped:menu.hasAttribute('data-align-end')};
                }
                JS);
            self::assertTrue($nestedPlacement['left'] >= $nestedPlacement['right'] - 1
                && abs($nestedPlacement['top'] - $nestedPlacement['rowTop']) < 2,json_encode($nestedPlacement));
            $nested->locator('a:text-is("Featured product")')->press('Escape');
            self::assertFalse($nested->locator('a:text-is("Featured product")')->isVisible());
            $preview->setViewportSize(390,844);
            $preview->locator('header:has(.siteDropdownNested) .siteMenuToggle')->click();
            $parent->click();
            $nested->locator(':scope > summary')->click();
            self::assertSame('static',$nested->locator(':scope > div')->evaluate('panel => getComputedStyle(panel).position'));
            $zip->close();

            $page->click('#builderNewProject');
            $page->locator('#builderProjectName')->fill('Sample store');
            $page->click('#builderStarterSites button[data-template="site-branding"]');
            $page->waitForFunction(<<<'JS'
                () => {
                    const frame = document.getElementById('builderProjectPreview');
                    const documentPreview = frame.contentDocument;
                    return documentPreview?.querySelector('.splitHero img')?.naturalWidth > 0
                        && documentPreview.documentElement.dataset.siteWidth === 'full';
                }
                JS);
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const frame = document.getElementById('builderProjectPreview');
                    const card = document.querySelector('#builderStarterSites button[data-template="site-branding"]');
                    const thumbnail = card.querySelector('.builderTemplateThumbnail');
                    return getComputedStyle(frame).borderWidth === '0px'
                        && Math.abs(frame.getBoundingClientRect().width - frame.parentElement.clientWidth) < 1
                        && Math.abs(thumbnail.getBoundingClientRect().width - card.clientWidth) < 1;
                }
                JS));
            $page->click('#builderStarterSites button[data-template="site-single"]');
            $page->locator('#builderProjectPages [aria-label="Include Home"]')->uncheck();
            self::assertTrue($page->locator('#builderProjectForm button[type=submit]')->isDisabled());
            $page->click('#builderStarterSites button[data-template="site-shop"]');
            $page->frameLocator('#builderProjectPreview')->locator('h1:text-is("Find your new favorites")')->waitFor();
            $page->click('#builderProjectPages button[aria-label="Preview Checkout"]');
            $page->frameLocator('#builderProjectPreview')->locator('form input[name=postal_code]')->waitFor();
            foreach (['Home','Cart','Account'] as $omitted) {
                $page->locator('#builderProjectPages [aria-label="Include ' . $omitted . '"]')->uncheck();
            }
            self::assertStringContainsString('Homepage: Product listing',$page->locator('#builderProjectPageCount')->textContent());
            $page->click('#builderProjectForm button[type=submit]');
            $page->waitForFunction("() => new URLSearchParams(location.search).get('page') === 'product-list'");
            $page->waitForSelector('#builder[aria-busy=false]');
            self::assertSame(6,$page->locator('#builderPages button[role=tab]')->count());
            $zip = $this->exportSite($page);
            foreach (['index','product-list','product','checkout','order-history','contact','privacy-policy'] as $file) {
                self::assertNotFalse($zip->getFromName($file . '.html'));
            }
            foreach (['home','cart','account'] as $file) {
                self::assertFalse($zip->getFromName($file . '.html'));
            }
            self::assertStringNotContainsString('href="cart.html"',$zip->getFromName('product.html'));
            self::assertStringContainsString('Shop all products',$zip->getFromName('index.html'));
            self::assertStringContainsString('name="postal_code"',$zip->getFromName('checkout.html'));
            $zip->close();

            $page->click('#builderNewPage');
            $page->locator('#builderIndustry')->selectOption('blog');
            $page->click('#builderPageTemplates button[data-template="blog-details-sidebar"]');
            $page->frameLocator('#builderPagePreview')->locator('aside h2:text-is("About the journal")')->waitFor();
            $page->click('#builderPageForm button[type=submit]');
            $canvas->locator('.sampleSidebarLayout aside')->waitFor();
            self::assertStringContainsString('About the journal',$canvas->locator('.sampleSidebarLayout aside')->textContent());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testDiscoveredMediaRefreshPreviewAndExport(): void
    {
        $app = $this->unpack();
        $program = hash_file('sha256', $app . 'index.php');
        $library = $this->home . '/state/library';
        mkdir("$library/Campaigns",0700,true);
        copy(self::PROJECT . '/public/images/logo.png', "$library/Campaigns/Winter & sky.png");
        mkdir($this->workspace . '/library');
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(6500);
            $page->goto($site->url . '?route=builder');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderImagesTab');
            $page->locator('#builderMediaSource')->selectOption('shared');
            $page->locator('#builderImageSearch')->fill('campaigns');
            $page->click('#builderImageGroups button[aria-label="Add winter & sky"]');
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentDocument.querySelector("img[alt=\"Winter & Sky\"]")?.naturalWidth > 0');
            $clip = self::PROJECT . '/library/builtin/Videos/studio-reel.webm';
            copy($clip, $this->workspace . '/library/new-clip.webm');
            copy(self::PROJECT . '/public/favicon-32x32.png', $this->workspace . '/library/unused.png');
            $page->locator('#builderImageSearch')->fill('');
            $page->locator('#builderMediaSource')->selectOption('project');
            $page->locator('#builderMediaType')->selectOption('video');
            self::assertSame(0, $page->locator('#builderImageGroups button')->count());
            $page->click('#builderMediaRefresh');
            $page->click('#builderImageGroups button[aria-label="Add new clip"]');
            $page->frameLocator('#builderPreview')->locator('video')->evaluate('video => { video.preload = "metadata"; video.load(); }');
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentDocument.querySelector("video")?.videoWidth > 0');
            // Add media directly to the running installation, both to an existing and a new category.
            $dir = $app . 'library/Summer trips/Mountains';
            mkdir($dir,0700,true);
            copy(self::PROJECT . '/public/favicon-32x32.png', "$dir/ridge.png");
            copy($clip, $app . 'library/Videos/lake-view.webm');
            $page->locator('#builderMediaSource')->selectOption('builtin');
            $page->locator('#builderMediaType')->selectOption('');
            $page->locator('#builderImageSearch')->fill('summer trips');
            self::assertSame(0, $page->locator('#builderImageGroups button')->count());
            $page->click('#builderMediaRefresh');
            $page->click('#builderImageGroups button[aria-label="Add ridge"]');
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentDocument.querySelector("img[alt=\"Ridge\"]")?.naturalWidth === 32');
            $page->locator('#builderImageSearch')->fill('lake view');
            $page->click('#builderImageGroups button[aria-label="Add lake view"]');
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentDocument.querySelectorAll("video").length === 2');
            self::assertSame($program,hash_file('sha256', $app . 'index.php'));
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:has-text("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            $zip = $this->exportSite($page);
            $html = $zip->getFromName('index.html');
            self::assertStringNotContainsString('builderMedia',$html);
            self::assertStringNotContainsString('Campaigns/',$html);
            self::assertStringNotContainsString('Summer trips', $html);
            self::assertSame(2,preg_match_all('~src="(img/media-[a-f0-9]{24}\.png)"~',$html,$images));
            self::assertSame(2,preg_match_all('~src="(video/media-[a-f0-9]{24}\.webm)"~',$html,$videos));
            self::assertSame(file_get_contents(self::PROJECT . '/public/images/logo.png'),$zip->getFromName($images[1][0]));
            self::assertSame(file_get_contents("$dir/ridge.png"),$zip->getFromName($images[1][1]));
            foreach ($videos[1] as $video) self::assertSame(file_get_contents($clip),$zip->getFromName($video));
            $exported = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (preg_match('~^(img|video)/media-~',$zip->getNameIndex($i))) $exported[] = $zip->getNameIndex($i);
            }
            self::assertEqualsCanonicalizing([...$images[1],...$videos[1]],$exported);
            $zip->close();
            $page->click('#builderImagesTab');
            foreach ([1440,820,390] as $width) {
                $page->setViewportSize($width,900);
                if ($width === 390) {
                    // Wait for the mobile breakpoint to close the sidebar before reopening it.
                    $page->waitForSelector('#toggleExplorer[aria-expanded=false]');
                    $page->click('#toggleExplorer');
                }
                $page->waitForSelector('#builderMediaRefresh:visible');
                self::assertTrue($page->evaluate('() => {
                    const panel = document.querySelector("#builderImages");
                    return panel.scrollWidth <= panel.clientWidth + 1 && document.documentElement.scrollWidth <= innerWidth + 1;
                }'),"Media controls at $width");
            }
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    public function testMediaLibraryAndProviderEmbedsExport(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderImagesTab');
            $page->click('#builderImageGroups button[aria-label="Add architecture"]');
            $page->click('#builderImageGroups button[aria-label="Add dark 3d glass"]');
            $page->click('#builderImageGroups button[aria-label="Add hero waves"]');
            $page->click('#builderPresetsTab');
            $add = function (string $name) use ($page): void {
                $page->locator('#builderPresetSearch')->fill($name);
                $page->click('#builderPresets button[aria-label="Add ' . $name . '"]');
            };
            $add('video card');
            $video = $page->frameLocator('#builderPreview')->locator('video[src$="studio-reel.webm"]');
            $video->evaluate('node => { node.preload = "metadata"; node.load(); }');
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentDocument.querySelector("video")?.videoWidth > 0');
            $add('youtube video');
            $page->getByLabel('Public media URL')->fill('https://youtu.be/aqz-KE-bpKQ');
            $add('instagram post or reel');
            $page->getByLabel('Public media URL')->fill('https://www.instagram.com/reel/ExampleABC/');
            $add('x post');
            $page->getByLabel('Public media URL')->fill('https://twitter.com/example/status/123456789');
            $mapUrl = 'https://www.openstreetmap.org/export/embed.html';
            $page->context()->route($mapUrl,fn($route) => $route->fulfill(['contentType'=>'text/html','body'=>'Test location']));
            $add('location map');
            $page->getByLabel('OpenStreetMap embed URL')->fill($mapUrl);
            $zip = $this->exportSite($page);
            $html = $zip->getFromName('index.html');
            self::assertStringContainsString('src="img/hero-banner-architecture.webp"',$html);
            self::assertStringContainsString('src="video/studio-reel.webm"',$html);
            self::assertStringContainsString('data-embed-frame="https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ"',$html);
            self::assertStringContainsString('data-embed-frame="https://www.instagram.com/reel/ExampleABC/embed/"',$html);
            self::assertStringContainsString('data-embed-frame="https://platform.twitter.com/embed/Tweet.html?dnt=true&amp;id=123456789"',$html);
            self::assertStringContainsString('data-map-src="' . $mapUrl . '"',$html);
            self::assertStringNotContainsString('<iframe',$html);
            self::assertNotFalse($zip->getFromName('img/hero-banner-architecture.webp'));
            self::assertStringContainsString('src="img/hero-banner-dark-3d-glass.webp"',$html);
            self::assertMatchesRegularExpression('/img\/responsive\/\d+-360\.webp 360w/',$html);
            self::assertMatchesRegularExpression('/img\/responsive\/\d+-720\.webp 720w/',$html);
            preg_match('/data-image-placeholder="(img\/responsive\/\d+-blur\.webp)"/',$html,$blur);
            self::assertStringStartsWith('RIFF',$zip->getFromName($blur[1]));
            self::assertMatchesRegularExpression('/src="img\/hero-banner-architecture\.webp"[^>]+loading="eager" fetchpriority="high"/',$html);
            self::assertMatchesRegularExpression('/src="img\/hero-banner-dark-3d-glass\.webp"[^>]+loading="lazy"/',$html);
            self::assertStringContainsString('src="img/animated-svg-hero-waves.svg"',$html);
            self::assertNotFalse($zip->getFromName('img/hero-banner-dark-3d-glass.webp'));
            self::assertStringContainsString('prefers-reduced-motion',$zip->getFromName('img/animated-svg-hero-waves.svg'));
            self::assertFalse($zip->getFromName('img/animated-svg-404-orbit.svg'));
            self::assertNotFalse($zip->getFromName('video/studio-reel.webm'));
            self::assertFalse($zip->getFromName('img/photo-profile-navy.webp'));
            self::assertTrue($zip->extractTo($this->root . '/responsive-site'));
            foreach ([1=>360,2=>720] as $density => $width) {
                $mobile = $browser->newContext(['deviceScaleFactor'=>$density,'viewport'=>['width'=>390,'height'=>844]]);
                $live = $mobile->newPage();
                $live->goto($site->url . 'responsive-site/index.html');
                $lead = $live->locator('img[fetchpriority=high]');
                self::assertMatchesRegularExpression('~/responsive/\d+-' . $width . '\.webp$~',
                    $lead->evaluate('image => image.currentSrc'));
                $mobile->close();
            }
            $present = $page->waitForPopup(fn() => $page->click('#builderPresent'));
            $present->route('https://www.youtube-nocookie.com/**',fn($route) => $route->fulfill(['contentType'=>'text/html','body'=>'Test player']));
            $present->getByRole('button',['name'=>'Play on YouTube'])->click();
            $present->frameLocator('iframe[src="https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ"]')->getByText('Test player')->waitFor();
            $present->waitForFunction('() => !document.querySelector(".embed-youtubeEmbed iframe").hasAttribute("data-media-pending")');
            $present->getByRole('link',['name'=>'Open map'])->scrollIntoViewIfNeeded();
            $present->frameLocator('iframe[title="Location map"]')->getByText('Test location')->waitFor();
            $present->waitForSelector('iframe[title="Location map"]:not([data-media-pending])');
            self::assertTrue($present->evaluate(<<<'JS'
                async runtime => {
                    const src = document.querySelector('img[src$="animated-svg-hero-waves.svg"]').src;
                    const fresh = new URL(src);
                    fresh.searchParams.set('skeleton', 'test');
                    const checked = [['load', fresh.href], ['error', src + '-missing']].map(([event,url]) => {
                        const image = document.createElement('img');
                        image.loading = 'eager';
                        image.src = url;
                        document.body.append(image);
                        return [image,event];
                    });
                    new Function(runtime)();
                    const transitions = await Promise.all(checked.map(([image,event]) => {
                        const pending = image.hasAttribute('data-media-pending') && getComputedStyle(image).backgroundImage.includes('gradient');
                        return new Promise(resolve => image.addEventListener(event, () => {
                            image.remove();
                            resolve(pending && !image.hasAttribute('data-media-pending'));
                        },{once:true}));
                    }));
                    return transitions.every(Boolean);
                }
                JS,$zip->getFromName('js/site.js')));
            $page->frameLocator('#builderPreview')->locator('.embed-xEmbed h2')->click();
            $page->getByLabel('Public media URL')->fill('https://twitter.com.example.test/example/status/123456789');
            $page->frameLocator('#builderPreview')->locator('.embed-xEmbed p:has-text("Paste a public X URL")')->waitFor();
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testBrandUploadAndSourceWorkspace(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->locator('#builderPresetSearch')->fill('site header');
            $page->click('#builderPresets [aria-label="Add site header"]');
            $canvas = $page->frameLocator('#builderPreview');
            $canvas->getByRole('button',['name'=>'Edit brand logo'])->click();
            $brand = $page->locator('[data-brand-settings][open]');
            self::assertTrue($brand->getByRole('button',['name'=>'Upload logo'])->isVisible());
            $brand->locator('input[type=file]')->setInputFiles(self::PROJECT . '/public/images/logo.png');
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentDocument.querySelector(".siteBrand img")?.naturalWidth > 0');
            $brand->getByLabel('Show logo without the brand text')->check();
            $brand->locator('label:has(span:text-is("Logo height (px)")) input')->fill('52');
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            $canvas->locator('.siteBrand img + .siteBrandName')->waitFor(['state'=>'attached']);
            self::assertSame('52px',$canvas->locator('.siteBrand img')->evaluate('node => getComputedStyle(node).maxHeight'));
            $zip = $this->exportSite($page);
            self::assertSame(1,preg_match('~src="(img/brand/logo-[a-f0-9]{16}\.png)"~',$zip->getFromName('index.html'),$matches));
            self::assertNotFalse($zip->getFromName($matches[1]));
            $page->click('#builderSource');
            $page->waitForSelector('#builderSourceEditor.ace_editor');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const [files,block,wrap] = ['builderProjectSource','builderBlockSource','builderSourceWrap']
                        .map(id => document.getElementById(id).getBoundingClientRect());
                    const filename = document.getElementById('builderSourceLabel').getBoundingClientRect();
                    const rootFile = document.querySelector('#builderProjectFiles [aria-label="home.html"] span').getBoundingClientRect();
                    const folder = document.querySelector('#builderProjectFiles summary span').getBoundingClientRect();
                    const nested = document.querySelector('#builderProjectFiles [aria-label="css/site.css"] span').getBoundingClientRect();
                    return files.top === block.top && block.top === wrap.top && block.left - files.right < 10
                        && filename.left >= wrap.right && filename.left - wrap.right < 10
                        && filename.top >= wrap.top && filename.bottom <= wrap.bottom
                        && wrap.left - block.right < 10 && Math.abs(rootFile.left - folder.left) < 1 && nested.left > folder.left;
                }
                JS));
            foreach (['builderSourceResize'=>'builderSourcePanel','builderFileResize'=>'builderProjectExplorer'] as $grip=>$pane) {
                $width = $page->locator('#' . $pane)->boundingBox()['width'];
                $page->locator('#' . $grip)->press('ArrowRight');
                self::assertGreaterThan($width,$page->locator('#' . $pane)->boundingBox()['width']);
            }
            $sourceWidth = $page->locator('#builderSourcePanel')->boundingBox()['width'];
            $divider = $page->locator('#builderSourceResize')->boundingBox();
            $pointer = $page->mouse();
            $x = $divider['x'] + 4;
            $y = $divider['y'] + 40;
            $pointer->move($x,$y);
            $pointer->down();
            $pointer->move($x + 45,$y);
            $pointer->up();
            self::assertGreaterThan($sourceWidth,$page->locator('#builderSourcePanel')->boundingBox()['width']);
            $page->locator('#builderFileSearch')->fill('brand/logo');
            self::assertSame(1,$page->locator('#builderProjectFiles button')->count());
            self::assertSame(2,$page->locator('#builderProjectFiles details[open]')->count());
            $page->locator('#builderProjectFiles button')->click();
            self::assertTrue($page->locator('#builderSourceImage')->isVisible());
            $page->locator('#builderFileSearch')->fill('site.js');
            $page->click('#builderProjectFiles [aria-label="js/site.js"]');
            $page->click('#builderSourceWrap');
            self::assertTrue($page->evaluate("ace.edit('builderSourceEditor').session.getUseWrapMode()"));
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testSharedSiteLayoutsAndPageOverrides(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->setDefaultTimeout(8000);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderNewPage');
            $page->click('#builderPageTemplates button[data-template="contact"]');
            $page->click('#builderPageForm button[type=submit]');
            $page->click('#builder-page-tab-home');
            $page->locator('#builderPresetSearch')->fill('dark utility ribbon with click menu');
            $page->click('#builderPresets [aria-label="Add dark utility ribbon with click menu"]');
            $page->click('#builderLayoutTab');
            $page->locator('#builderNewLayoutName')->fill('Studio layout');
            $page->click('#builderAddLayoutForm button[type=submit]');
            $canvas = $page->frameLocator('#builderPreview');
            $canvas->locator('[data-site-layout-region=header] .siteRibbon')->waitFor();
            $page->getByRole('button',['name'=>'Apply to standalone pages'])->click();
            $page->click('.decision:not([inert]) [aria-label="Apply layout"]');
            $page->click('#builder-page-tab-contact');
            $canvas->locator('[data-site-layout-region=header] .siteRibbon')->waitFor();
            self::assertSame(0,$canvas->locator('main .siteHeader')->count());
            $page->click('#builder-page-tab-home');
            $page->getByRole('button',['name'=>'Edit shared header'])->click();
            $page->locator('#builderLayoutModeTitle:text-is("Editing shared header")')->waitFor();
            $page->click('.builderSampleLogos [aria-label="Use Orbit Mark sample logo"]');
            $page->locator('#builderProperties [data-property=heading]')->fill('Studio Across Pages');
            $page->locator('#builderProperties label:has(span:text-is("Message")) input')->fill('Shared support hours');
            $page->locator('#builderProperties [data-property="menu-0"]')->fill('Start here');
            $page->locator('#builderProperties [data-sticky-header]')->check();
            $page->click('#builderDoneLayout');
            $sharedHeader = $canvas->locator('[data-site-layout-region=header]:has(> .siteStickyHeader)');
            $sharedHeader->waitFor();
            self::assertSame('sticky',$sharedHeader->evaluate('node => getComputedStyle(node).position'));
            $page->getByRole('button',['name'=>'Edit shared footer'])->click();
            $page->locator('#builderProperties [data-property=heading]')->fill('Studio shared footer');
            $page->locator('#builderProperties [data-property=phone]')->fill('+1 202 555 0146');
            $page->click('summary:text-is("Columns & back to top")');
            $page->getByLabel('Desktop columns')->selectOption('2');
            $page->getByLabel('Column 1 width')->selectOption('3');
            $page->getByLabel('Back to top button')->check();
            $page->click('summary:text-is("Social media icons")');
            $page->getByLabel('Instagram URL',['exact'=>true])->fill('https://www.instagram.com/studio/');
            $page->getByLabel('Facebook URL',['exact'=>true])->fill('javascript:alert(1)');
            $page->click('summary:text-is("Payment icons")');
            $page->getByRole('button',['name'=>'Visa','exact'=>true])->click();
            $page->click('summary:text-is("Newsletter signup")');
            $page->getByLabel('Signup placement')->selectOption('above');
            $page->getByLabel('Newsletter submission URL')->fill('https://example.com/subscribe');
            $page->getByLabel('Email field name')->fill('subscriber');
            $canvas->locator('.footerSignup input[name=subscriber]:disabled')->waitFor();
            $canvas->locator('.footerTop')->click();
            $page->waitForFunction('() => document.querySelector("#builderPreview").contentWindow.scrollY === 0');
            $page->locator('summary:text-is("Footer link groups")')->click();
            $page->getByRole('button',['name'=>'Add group','exact'=>true])->click();
            $page->getByLabel('Group heading')->last()->fill('Studio directory');
            $page->getByLabel('Link label',['exact'=>true])->last()->fill('Write to the studio');
            $page->getByLabel('Choose a site page')->last()->selectOption('contact.html');
            $footerLabel = $canvas->locator('.footerDirectory a[href="contact.html"] [data-field]')->last();
            $canvas->locator('.footerDirectory a[href="contact.html"] [data-field]:text-is("Write to the studio")')->waitFor();
            $footerLabel->dblclick();
            $footerLabel->fill('Contact our studio');
            $footerLabel->press('Enter');
            self::assertSame('Contact our studio',$page->getByLabel('Link label',['exact'=>true])->last()->inputValue());
            $page->click('#builderDoneLayout');
            $page->click('#builderNewPage');
            self::assertSame('studio-layout',$page->locator('#builderNewPageLayout')->inputValue());
            $page->click('#builderPageTemplates button[data-template="about"]');
            $page->click('#builderPageForm button[type=submit]');
            $canvas->locator('[data-site-layout-region=header] .siteBrand strong:text-is("Studio Across Pages")')->waitFor();
            self::assertSame(0,$canvas->locator('main .siteHeader, main footer')->count());
            self::assertSame(1,$canvas->locator('[data-site-layout-region=footer] footer')->count());
            $page->getByRole('button',['name'=>'Override header on this page'])->click();
            $page->locator('#builderProperties [data-property=heading]')->fill('About Studio Only');
            $page->click('#builderDoneLayout');
            $canvas->locator('[data-site-layout-region=header] .siteBrand strong:text-is("About Studio Only")')->waitFor();
            $homeId = '#builder-page-tab-home';
            $page->click($homeId);
            $canvas->locator('[data-site-layout-region=header] .siteBrand strong:text-is("Studio Across Pages")')->waitFor();
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            $zip = $this->exportSite($page);
            foreach (['index.html'=>'Studio Across Pages','about.html'=>'About Studio Only'] as $path=>$brand) {
                $html = $zip->getFromName($path);
                self::assertStringContainsString($brand,$html);
                self::assertSame(1,substr_count($html,'data-site-layout-region="header"'));
                self::assertStringContainsString('img/site-logo-orbit-mark.webp',$html);
                self::assertStringContainsString('ribbon-dark',$html);
                self::assertStringContainsString('siteStickyHeader',$html);
                self::assertStringContainsString('Shared support hours',$html);
                self::assertStringContainsString('Start here',$html);
                self::assertStringContainsString('Studio shared footer',$html);
                self::assertStringContainsString('Studio directory',$html);
                self::assertStringContainsString('Contact our studio',$html);
                self::assertStringContainsString('href="tel:+12025550146"',$html);
                self::assertStringContainsString('--footer-columns:minmax(0,3fr) minmax(0,1fr)',$html);
                self::assertStringContainsString('href="https://www.instagram.com/studio/"',$html);
                self::assertStringNotContainsString('javascript:alert(1)',$html);
                self::assertStringContainsString('data-brand-icon="Visa"',$html);
                self::assertStringContainsString('class="footerTop" href="#"',$html);
                self::assertStringContainsString('method="post" action="https://example.com/subscribe"',$html);
                self::assertStringContainsString('type="email" name="subscriber"',$html);
            }
            self::assertFalse($zip->locateName('forms.php'));
            $zip->close();
            $page->click('#builderLayoutTab');
            $page->getByRole('button',['name'=>'Edit shared footer'])->click();
            $page->click('summary:text-is("Newsletter signup")');
            $page->getByLabel('Send submissions to')->selectOption('php');
            $page->click('summary:text-is("Newsletter consent")');
            $page->getByLabel('Subscriber list reference')->fill('footer-list');
            $page->getByLabel('Consent wording')->fill('I accept the footer newsletter.');
            $page->click('summary:text-is("Form actions")');
            $addAction = $page->getByRole('button',['name'=>'Add action','exact'=>true]);
            $addAction->click();
            $page->getByLabel('Enable action')->check();
            $page->getByLabel('Owner email')->fill('shared@example.invalid');
            $page->getByLabel('Connection override')->fill('shared');
            $addAction->click();
            $page->locator('.builderDelivery ol li:last-child select')->first()->selectOption('tag');
            $page->getByLabel('Tag',['exact'=>true])->fill('footer');
            $page->getByLabel('Enable action')->last()->check();
            $page->locator('.builderDelivery button:text-is("Move up")')->last()->click();
            $addAction->click();
            $page->getByLabel('Owner email')->last()->fill('disabled@example.invalid');
            $page->click('#builderDoneLayout');
            $zip = $this->exportSite($page);
            self::assertNotFalse($zip->locateName('forms.php'));
            foreach (['index','about'] as $slug) {
                self::assertStringContainsString('I accept the footer newsletter.', $zip->getFromName($slug . '.html'));
                self::assertStringNotContainsString('data-fm-newsletter', $zip->getFromName($slug . '.html'));
                self::assertStringContainsString('action="forms.php?form=' . $slug . '-1"', $zip->getFromName($slug . '.html'));
            }
            $zip->close();
            $page->click('#builder-page-tab-about');
            $page->click('#builderLayoutTab');
            $page->getByRole('button',['name'=>'Override footer on this page'])->click();
            $page->click('summary:text-is("Newsletter signup")');
            $page->click('summary:text-is("Form actions")');
            $page->getByLabel('Owner email')->first()->fill('about@example.invalid');
            $page->getByLabel('Connection override')->first()->fill('about');
            $page->click('#builderDoneLayout');
            $zip = $this->exportSite($page);
            self::assertSame(1,preg_match("~json_decode\\(base64_decode\\('([A-Za-z0-9+/=]+)'~",$zip->getFromName('forms.php'),$schema));
            $forms = json_decode(base64_decode($schema[1],true),true,flags:JSON_THROW_ON_ERROR);
            foreach (['index'=>'shared','about'=>'about'] as $slug=>$target) {
                $actions = $forms[$slug . '-1']['actions'];
                self::assertSame(['tag','notify'],array_column($actions,'type'));
                self::assertSame($target . '@example.invalid',$actions[1]['to']);
                self::assertSame($target,$actions[1]['connection']);
                self::assertStringNotContainsString('@example.invalid',$zip->getFromName($slug . '.html'));
            }
            $zip->close();
            $page->click('#builderLayoutTab');
            $page->getByRole('button',['name'=>'Use shared footer'])->click();
            $page->click('.decision:not([inert]) [aria-label="Discard override"]');
            $page->getByRole('button',['name'=>'Use shared header'])->click();
            $page->click('.decision:not([inert]) [aria-label="Discard override"]');
            $canvas->locator('[data-site-layout-region=header] .siteBrand strong:text-is("Studio Across Pages")')->waitFor();
            $page->click('#builderSource');
            $page->waitForSelector('#builderSourceEditor.ace_editor');
            self::assertFalse($page->evaluate("ace.edit('builderSourceEditor').getValue().includes('Studio Across Pages')"));
            $page->evaluate(<<<'JS'
                () => ace.edit('builderSourceEditor').setValue(
                    '<!doctype html><html><head><title>Source content</title></head><body><main><h1>Code-authored content</h1></main></body></html>',-1)
                JS);
            $canvas->locator('main h1:text-is("Code-authored content")')->waitFor();
            self::assertStringContainsString('Studio Across Pages',$canvas->locator('[data-site-layout-region=header]')->textContent());
            $zip = $this->exportSite($page);
            $about = $zip->getFromName('about.html');
            self::assertSame(1,substr_count($about,'data-site-layout-region="header"'));
            self::assertStringContainsString('Code-authored content',$about);
            self::assertStringContainsString('Studio Across Pages',$about);
            $zip->close();

            $editFile = function (string $path) use ($page): string {
                $page->locator('#builderFileSearch')->fill($path);
                $page->locator('#builderProjectFiles button[data-path="' . $path . '"]')->click();
                return $page->evaluate("ace.edit('builderSourceEditor').getValue()");
            };
            $replaceSource = function (string $from,string $to) use ($page): void {
                $page->evaluate(<<<'JS'
                    ([from,to]) => {
                        const editor = ace.edit('builderSourceEditor');
                        editor.setValue(editor.getValue().replaceAll(from,to),-1);
                    }
                    JS,[$from,$to]);
            };
            $restoreHtml = function () use ($page): void {
                $page->click('#builderSourceReset[aria-label="Restore generated HTML"]');
                $page->click('.decision:not([inert]) [aria-label="Restore generated HTML"]');
            };
            $headerPath = 'layouts/studio-layout/header.html';
            $navPath = 'layouts/studio-layout/header/navigation.html';
            $ribbonPath = 'layouts/studio-layout/header/top-bar.html';
            $footerPath = 'layouts/studio-layout/footer.html';
            self::assertStringContainsString('Studio Across Pages',$editFile($headerPath));
            self::assertStringContainsString('Studio shared footer',$editFile($footerPath));
            $replaceSource('Studio shared footer','Footer partial edit');
            $canvas->locator('[data-site-layout-region=footer] strong:text-is("Footer partial edit")')->waitFor();
            $restoreHtml();
            $canvas->locator('[data-site-layout-region=footer] strong:text-is("Studio shared footer")')->waitFor();

            self::assertStringNotContainsString('Shared support hours',$editFile($navPath));
            $replaceSource('Start here','Shared navigation edit');
            $canvas->locator('.siteNavigation a:text-is("Shared navigation edit")')->waitFor(['state'=>'attached']);
            self::assertStringNotContainsString('Shared navigation edit',$editFile($ribbonPath));
            $replaceSource('Shared support hours','Shared ribbon edit');
            $canvas->locator('.siteRibbon span:text-is("Shared ribbon edit")')->waitFor();
            $editFile($headerPath);
            $replaceSource('Shared navigation edit','Full header edit');
            $canvas->locator('.siteNavigation a:text-is("Full header edit")')->waitFor(['state'=>'attached']);
            $restoreHtml();
            $canvas->locator('.siteNavigation a:text-is("Shared navigation edit")')->waitFor(['state'=>'attached']);

            $page->click('#builderLayoutTab');
            $page->getByRole('button',['name'=>'Override header on this page'])->click();
            $page->click('#builderProjectSource');
            self::assertStringContainsString('Shared navigation edit',$editFile('overrides/about/header/navigation.html'));
            $replaceSource('Shared navigation edit','About navigation edit');
            $canvas->locator('.siteNavigation a:text-is("About navigation edit")')->waitFor(['state'=>'attached']);
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:text-is("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            $canvas->locator('.siteNavigation a:text-is("About navigation edit")')->waitFor(['state'=>'attached']);
            $zip = $this->exportSite($page);
            $about = $zip->getFromName('about.html');
            $home = $zip->getFromName('index.html');
            self::assertStringContainsString('About navigation edit',$about);
            self::assertStringContainsString('Code-authored content',$about);
            self::assertStringContainsString('Shared ribbon edit',$about);
            self::assertStringContainsString('Shared ribbon edit',$home);
            self::assertStringContainsString('Shared navigation edit',$home);
            self::assertStringNotContainsString('About navigation edit',$home);
            self::assertFalse($zip->getFromName($headerPath));
            self::assertFalse($zip->getFromName($footerPath));
            $zip->close();
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testStarterDesignAndComponentPreview(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->setDefaultTimeout(8000);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderNewProject');
            $starter = $page->frameLocator('#builderProjectPreview');
            foreach (['services','shop','blog','portfolio','bookstore','branding','single'] as $type) {
                $page->click("#builderStarterSites [data-template=site-$type]");
                foreach (['Desktop','Mobile'] as $device) {
                    $page->click("#builderStarter$device");
                    $starter->locator('main h1')->first()->waitFor();
                    self::assertTrue($starter->locator('html')->evaluate(
                        'root => root.scrollWidth <= root.clientWidth + 1'
                    ), "$type overflows the $device preview");
                }
            }
            $page->click('#builderStarterSites [data-template=site-portfolio]');
            $page->click('#builderStarterDesktop');
            foreach (['classic','editorial','midnight','garden','studio','coast','clay','graphite'] as $theme) {
                $page->locator('#builderStarterTheme')->selectOption($theme);
                $starter->locator('main .collection-portfolioGrid .mediaItem')->first()->waitFor();
                self::assertSame(3,$starter->locator('main .collection-portfolioGrid .mediaItem')->count());
            }
            self::assertTrue($starter->locator('.collection-portfolioGrid')->evaluate(<<<'JS'
                async grid => {
                    const images = [...grid.querySelectorAll('img')];
                    await Promise.all(images.map(img => img.decode()));
                    const cards = [...grid.querySelectorAll('.mediaItem')];
                    return images.length === 3 && images.every(img => img.naturalWidth > 0)
                        && cards.every(card => card.offsetTop === cards[0].offsetTop);
                }
                JS));
            $starter->locator('a[href="project-details.html#coast"]')->click();
            $starter->locator('h1:text-is("Building an identity for Northline")')->waitFor();
            $starter->locator('#coast')->waitFor();
            $page->click('#builderStarterSites [data-template=site-services]');
            self::assertSame('coast',$page->locator('#builderStarterTheme')->inputValue());
            $page->locator('#builderProjectName')->fill('Harbor Studio');
            $page->locator('#builderStarterTheme')->selectOption('clay');
            $page->locator('#builderStarterWidth')->selectOption('contained');
            $starter = $page->frameLocator('#builderProjectPreview');
            $starter->locator('html[data-site-width=contained] .siteBrand strong:text-is("Harbor Studio")')->waitFor();
            $starter->locator('h1:text-is("A clearer website for your business")')->waitFor();
            self::assertSame('rgb(253, 247, 241)',$starter->locator('body')->evaluate('node => getComputedStyle(node).backgroundColor'));
            $page->click('#builderStarterMobile');
            self::assertSame(390,$page->locator('#builderProjectPreview')->boundingBox()['width']);
            $starter->locator('.siteMenuToggle')->waitFor();
            $page->click('#builderProjectForm button[type=submit]');
            $page->waitForFunction("() => /site=[a-f0-9]{32}/.test(location.search)");
            $page->waitForSelector('#builder[aria-busy=false]');
            $canvas = $page->frameLocator('#builderPreview');
            $canvas->locator('html[data-site-width=contained] .siteBrand strong:text-is("Harbor Studio")')->waitFor();
            $canvas->locator('.siteBrand img[src$="brand-logo-isometric-cube.webp"]')->waitFor();
            self::assertSame('rgb(253, 247, 241)',$canvas->locator('body')->evaluate('node => getComputedStyle(node).backgroundColor'));
            $page->locator('#builderPresetSearch')->fill('Dropdown navigation');
            $page->getByRole('button',['name'=>'Preview Dropdown navigation'])->click();
            $page->frameLocator('#builderComponentPreview')->locator('.siteBrand img[src$="site-logo-geometric-mark.webp"]')->waitFor();
            $page->locator('#builderComponentPreviewPanel')->getByRole('button',['name'=>'Close preview'])->click();
            $page->locator('#builderPresetSearch')->fill('Project milestones');
            $milestones = $canvas->locator('h2 [data-field=heading]:text-is("From brief to launch")');
            self::assertSame(0,$milestones->count());
            $page->click('#builderPresets [aria-label="Preview Project milestones"]');
            $page->frameLocator('#builderComponentPreview')->locator('h3:text-is("Design and review")')->waitFor();
            self::assertSame(0,$milestones->count());
            $page->click('#builderInsertPreviewedComponent');
            $milestones->waitFor();
            $zip = $this->exportSite($page);
            self::assertStringContainsString('From brief to launch',$zip->getFromName('index.html'));
            self::assertStringContainsString('name="email"',$zip->getFromName('contact.html'));
            self::assertStringContainsString('--heading-family:Georgia',$zip->getFromName('css/site.css'));
            $zip->close();
            $canvas->locator('footer a[href="contact.html"]')->click();
            $page->waitForFunction('() => new URLSearchParams(location.search).get("page") === "contact"');
            $canvas->locator('h1 [data-field=heading]:text-is("Contact the studio")')->waitFor();
            $canvas->locator('footer a[href="index.html"]')->click();
            $canvas->locator('h1 [data-field=heading]:text-is("A clearer website for your business")')->waitFor();
            $canvas->locator('main')->evaluate(<<<'JS'
                main => {
                    const missing = document.createElement('a');
                    missing.href = 'missing-page.html';
                    main.append(missing);
                    missing.click();
                }
                JS);
            $canvas->locator('[role=status]:text-is("This link has no destination in the draft.")')->waitFor();
            $present = $page->waitForPopup(fn() => $page->click('#builderPresent'));
            $present->locator('main a[href="services.html"]')->first()->click();
            $present->locator('h1:text-is("Design and support")')->waitFor();
            $present->locator('footer a[href="contact.html"]')->click();
            $present->locator('h1:text-is("Contact the studio")')->waitFor();
            $present->locator('footer a[href="index.html"]')->click();
            $present->locator('h1:text-is("A clearer website for your business")')->waitFor();
            $page->locator('#builderPresetSearch')->fill('Visitor questions');
            $page->click('#builderPresets [aria-label="Add visitor questions"]');
            $page->getByLabel('Expand the first answer on load')->check();
            $canvas->locator('.collection-accordion details[open]')->waitFor();
            $entries = $page->locator('.builderMediaSettings details[open]');
            $entries->locator('button:text-is("Duplicate")')->click();
            $entries->locator('[data-property="media-1-heading"]')->fill('Do I need a ticket?');
            $entries->locator('button:text-is("Move up")')->click();
            $canvas->locator('.guideEntry:first-child summary:has-text("Do I need a ticket?")')->waitFor();
            $page->locator('#builderPresetSearch')->fill('Studio project timeline');
            $page->click('#builderPresets [aria-label="Add studio project timeline"]');
            $page->getByLabel('Timeline markers')->selectOption('dot');
            $canvas->locator('.collection-timeline[data-marker=dot]')->waitFor();
            $zip = $this->exportSite($page);
            self::assertMatchesRegularExpression('~<details class="guideEntry" open(?:="")?><summary>Do I need a ticket\?</summary>~',
                $zip->getFromName('index.html'));
            self::assertStringContainsString('data-marker="dot"', $zip->getFromName('index.html'));
            $zip->close();
            $page->click('#builderNewPage');
            foreach (['404-minimal','404-editorial','404-field-guide'] as $variant) {
                $page->click("#builderPageTemplates [data-template='$variant']");
                $page->frameLocator('#builderPagePreview')->locator('.errorRecovery h1')->waitFor();
            }
            $page->click('#builderPageForm button[type=submit]');
            $canvas->locator('.errorRecovery img')->waitFor();
            $zip = $this->exportSite($page);
            $errorPage = $zip->getFromName('404.html');
            self::assertStringContainsString('Off the marked trail', $errorPage);
            self::assertStringContainsString('<base href="/">', $errorPage);
            self::assertStringContainsString('href="index.html"', $errorPage);
            self::assertStringContainsString('noindex,follow', $errorPage);
            $zip->close();
            $browser->close();
        } finally { $driver->close(); }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function testNamedBuilderProjectCanBeDeletedFromThePicker(bool $clean): void
    {
        $app = $this->unpack();
        $site = $clean ? $this->server(['FM_TEST_ROOT'=>$app], router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php')) : $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            self::assertFalse($page->locator('#builderDeleteProject')->isVisible());
            $page->click('#builderNewProject');
            $page->locator('#builderProjectName')->fill('Draft to delete');
            $page->click('#builderProjectForm button[type=submit]');
            $page->waitForFunction($clean ? '() => location.pathname.includes("/sites/")' : '() => new URLSearchParams(location.search).has("site")');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderDeleteProject');
            $page->click('.decision:not([inert]) button[aria-label="Cancel"]');
            self::assertMatchesRegularExpression($clean ? '~/builder/account/sites/[a-f0-9]{32}/pages/home$~' : '~[?&]site=[a-f0-9]{32}~', $page->url());
            $url = $page->url();
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            self::assertSame($url, $page->url());
            $page->click('#builderDeleteProject');
            $page->click('.decision:not([inert]) button[aria-label="Delete project"]');
            $page->waitForFunction($clean ? '() => !location.pathname.includes("/sites/")' : '() => !new URLSearchParams(location.search).has("site")');
            $page->waitForSelector('#builder[aria-busy=false]');
            self::assertSame(0,$page->locator('#builderProjectPicker option:text-is("Draft to delete")')->count());
            self::assertFalse($page->locator('#builderDeleteProject')->isVisible());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testManageBuilderProjectsWithoutOpeningThem(): void
    {
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(8000);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderNewProject');
            $page->locator('#builderProjectName')->fill('Studio');
            $page->click('#builderProjectForm button[type=submit]');
            $page->waitForFunction('() => new URLSearchParams(location.search).has("site")');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->locator('#builderProjectPicker')->selectOption('');
            $page->waitForFunction('() => !new URLSearchParams(location.search).has("site")');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderManageProjects');
            $page->click('#builderManagedProjects [aria-label="Rename Studio"]');
            $page->locator('#builderManagedProjects input')->fill('Harbor');
            $page->click('#builderManagedProjects [aria-label="Save project name"]');
            $page->click('#builderManagedProjects [aria-label="Duplicate Harbor"]');
            $page->click('#builderManagedProjects [aria-label="Delete Harbor copy"]');
            $page->click('.decision:not([inert]) [aria-label="Delete project"]');
            $page->waitForSelector('#builderManagedProjectStatus:text-is("Deleted Harbor copy.")');
            self::assertStringNotContainsString('site=', $page->url());
            self::assertSame(0,$page->locator('#builderManagedProjects [aria-label="Delete Harbor copy"]')->count());
            self::assertSame(1,$page->locator('#builderProjectPicker option:text-is("Harbor")')->count());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testPhpFormsCanBeDesignedDeployedAndManaged(): void
    {
        $this->unpack('app');
        $site = $this->server(['FM_ROOT'=>$this->root], prefix:'app/');
        $guest = new Tests\Client(substr($site->url, 0, -4));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=builder&scope=account');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderPresets button[aria-label="Add contact form"]');
            $page->getByLabel('Send submissions to')->selectOption('php');
            $page->getByLabel('Success message')->fill('Thanks for writing!');
            $page->setDefaultTimeout(6000);
            $page->locator('[data-field-type=checkbox]')->dragTo($page->locator('#builderProperties details[open] summary'));
            $page->locator('#builderProperties details[open] label:has(span:text-is("Label")) input')->fill('Call me');
            $page->locator('[data-field-type=tel]')->click();
            $field = $page->locator('#builderProperties details[open]');
            $field->locator('label:has(span:text-is("Minimum length")) input')->fill('6');
            $field->locator('label:has(span:text-is("Required")) input')->check();
            $field->locator('[data-rule] select')->selectOption(['label'=>'Call me = yes']);
            $page->click('#builderPresets button[aria-label="Add newsletter signup"]');
            $page->getByLabel('Send submissions to')->selectOption('php');
            $page->click('#builderSave');
            $page->waitForSelector('#builderStatus:has-text("Draft saved privately")');
            $page->reload();
            $page->waitForSelector('#builder[aria-busy=false]');
            $zip = $this->exportSite($page);
            self::assertNotFalse($zip->locateName('forms.php'));
            $receiver = $zip->getFromName('forms.php');
            self::assertStringNotContainsString('__FORM_SCHEMA__',$receiver);
            self::assertStringNotContainsString('autoload.php',$receiver);
            self::assertStringNotContainsString('class TemplateStore',$receiver);
            self::assertStringContainsString('class ProviderEvents',$receiver);
            self::assertSame(file_get_contents(self::PROJECT . '/vendor/php/phpmailer/phpmailer/LICENSE'),
                $zip->getFromName('PHPMailer-LICENSE.txt'));
            self::assertTrue($zip->extractTo($this->root . '/published'));
            $zip->close();

            $live = $browser->newPage();
            $live->goto($guest->url . 'published/index.html');
            $form = $live->locator('form[data-fm-inbox=form]');
            $action = 'published/' . $form->getAttribute('action');
            $guest->request($action,status:405);
            $post = ['name'=>'Alex','email'=>'a@example.org','message'=>'<b>Test</b>','_fm_check'=>''];
            $guest->request($action,['email'=>'invalid'] + $post,422);
            $guest->request($action,['checkbox'=>'yes','tel'=>'123'] + $post,422);
            $guest->request($action,['checkbox'=>'yes'] + $post,422);
            $guest->request($action,['checkbox'=>'no'] + $post,422);
            $guest->request($action,['_fm_check'=>'spam'] + $post,400);
            self::assertFalse($form->locator('input[type=tel]')->isVisible());
            $form->locator('input[type=checkbox]')->check();
            $form->locator('input[type=tel]')->fill('123456');
            foreach (['name','email','message'] as $name) $form->locator('[name=' . $name . ']')->fill($post[$name]);
            $form->locator('button[type=submit]')->click();
            $form->locator('[role=status]:text-is("Thanks for writing!")')->waitFor();
            $signup = $live->locator('form[data-fm-inbox=newsletter]');
            $signup->locator('input[type=email]')->fill('subscriber@example.org');
            $signup->locator('button[type=submit]')->click();
            $signup->locator('[role=status]:has-text("received")')->waitFor();
            $database = $this->home . '/.filemagician-forms-' . hash('sha256', realpath($this->root . '/published')) . '/mail.sqlite';
            self::assertFileExists($database);
            self::assertSame([], glob($this->home . '/.filemagician-forms-*/*.json'));
            $db = new PDO('sqlite:' . $database);
            self::assertSame(2, $db->query('SELECT count(*) FROM entries')->fetchColumn());
            self::assertSame([],glob($this->root . '/published/*.json'));
            $site->request('?route=formInbox&folder=published',status:302);
            $site->login($this->password);
            $site->request('?route=formInbox&folder=../',status:400);
            $csv = json_decode($site->request('?route=formInbox&folder=published&list=signups'), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame(['subscriber@example.org'],$csv['emails']);
            $site->csrf = '';
            $site->request('?route=formInbox&folder=published',['action'=>'delete'],403);
            $page->click('#builderInbox');
            $page->locator('#inboxFolder')->fill('published');
            $page->click('#builderFormInbox button[type=submit]');
            $page->waitForSelector('#inboxStatus:has-text("2 submissions")');
            $page->evaluate(<<<'JS'
                () => {
                    const create = URL.createObjectURL.bind(URL);
                    URL.createObjectURL = blob => {
                        if (blob.type.startsWith('text/csv')) blob.text().then(text => window.signups = text);
                        return create(blob);
                    };
                }
                JS);
            $page->click('#inboxSignups');
            $page->waitForFunction('() => !!window.signups');
            self::assertSame("Email\r\n\"subscriber@example.org\"\r\n",$page->evaluate('window.signups'));
            $entry = $page->locator('#inboxEntries details:has-text("123456")');
            $entry->locator('summary')->click();
            self::assertSame(0,$entry->locator('dd b')->count());
            self::assertStringContainsString('<b>Test</b>',$entry->textContent());
            $entry->getByText('Mark read')->click();
            $entry->locator('button:text-is("Mark unread")')->waitFor(['state'=>'attached']);
            $page->locator('#inboxFilter')->selectOption('unread');
            $page->waitForSelector('#inboxStatus:has-text("1 submission")');
            $page->click('#inboxEntries summary');
            $page->waitForSelector('#inboxEntries dd:text-is("subscriber@example.org")');
            $page->click('#inboxEntries button.danger');
            $page->click('.decision:not([inert]) [aria-label="Delete submission"]');
            $page->waitForSelector('#inboxStatus:has-text("No unread")');
            self::assertSame(1, $db->query('SELECT count(*) FROM entries')->fetchColumn());
            $guest->request($action,['tel'=>'hidden'] + $post);
            $viewer = $this->server(['FM_PROJECTS'=>json_encode([
                'Published'=>['root'=>$this->root . '/published','mode'=>'readonly'],
            ], JSON_THROW_ON_ERROR)], prefix:'app/');
            $viewer->signIn($this->password);
            $view = $viewer->request('?route=builder&project=published');
            preg_match('/name="csrf-token" content="([a-f0-9]+)"/',$view,$token);
            $viewer->csrf = $token[1];
            $url = '?route=formInbox&project=published';
            $inbox = json_decode($viewer->request($url),true,flags:JSON_THROW_ON_ERROR);
            self::assertFalse($inbox['writable']);
            self::assertSame(2,$inbox['total']);
            self::assertStringNotContainsString('hidden',json_encode($inbox));
            $viewer->request($url,['action'=>'delete','id'=>$inbox['items'][0]['id']],403);
            for ($i = 0; $i < 5; ++$i) $guest->request($action,$post);
            $guest->request($action,$post,429);
            self::assertSame(7, $db->query('SELECT count(*) FROM entries')->fetchColumn());

            $mail = '?route=formInbox&view=mail&folder=published';
            $history = json_decode($site->request($mail), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame('local', $history['environment']);
            self::assertCount(8, $history['jobs']);
            self::assertSame(['captured'], array_values(array_unique(array_column($history['jobs'], 'state'))));
            preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $site->request('?route=mail&folder=published'), $token);
            $site->csrf = $token[1];
            $site->request($mail, ['action'=>'saveConnection','reference'=>'preview','name'=>'Preview','mode'=>'capture',
                'from'=>'preview@example.org','interval'=>'10']);
            $history = json_decode($site->request($mail, ['action'=>'test','reference'=>'preview','to'=>'check@example.org',
                'simulation'=>'temporary','subject'=>'Retry check','text'=>'Keep the submission.']), true, flags:JSON_THROW_ON_ERROR);
            $job = array_values(array_filter($history['jobs'], static fn($item) => $item['subject'] === 'Retry check'))[0];
            self::assertSame('retry', $job['state']);
            $site->request($mail, ['action'=>'retry','id'=>$job['id']]);
            $site->request($mail, ['action'=>'process']);
            $captured = json_decode($site->request($mail . '&message=' . $job['id']), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame('captured', $captured['message']['state']);
            $site->request($mail, ['action'=>'saveDefaults','execution'=>'cron']);
            $scheduled = json_decode($site->request($mail, ['action'=>'test','reference'=>'preview','to'=>'check@example.org',
                'simulation'=>'temporary','subject'=>'Scheduled capture','text'=>'The CLI can retry this.']), true, flags:JSON_THROW_ON_ERROR);
            $scheduledJob = array_values(array_filter($scheduled['jobs'], static fn($item) => $item['subject'] === 'Scheduled capture'))[0];
            $site->request($mail, ['action'=>'retry','id'=>$scheduledJob['id']]);
            $cron = proc_open([PHP_BINARY, $this->root . '/published/forms.php', 'cron', $this->root],
                [0=>['file','/dev/null','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes);
            self::assertIsResource($cron);
            fclose($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($cron), $errors);
            $scheduled = json_decode($site->request($mail . '&message=' . $scheduledJob['id']), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame('captured', $scheduled['message']['state']);
            $site->request($mail,['action'=>'saveDefaults','execution'=>'worker']);
            $batch = json_decode($site->request($mail,['action'=>'test','reference'=>'preview','to'=>'check@example.org',
                'simulation'=>'temporary','subject'=>'Worker capture','text'=>'Worker retry.']),true,flags:JSON_THROW_ON_ERROR);
            $retry = array_values(array_filter($batch['jobs'],static fn($job) => $job['subject'] === 'Worker capture'))[0];
            $site->request($mail,['action'=>'retry','id'=>$retry['id']]);
            $worker = proc_open([PHP_BINARY,$this->root . '/published/forms.php','worker',$this->root],
                [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file',$this->home . '/worker.log','w']],$pipes);
            self::assertIsResource($worker);
            try {
                $deadline = microtime(true) + 5;
                do {
                    usleep(50000);
                    $batch = json_decode($site->request($mail),true,flags:JSON_THROW_ON_ERROR);
                    $state = array_column($batch['jobs'],'state','id')[$retry['id']];
                } while ($state !== 'captured' && microtime(true) < $deadline);
                self::assertSame('captured',$state,file_get_contents($this->home . '/worker.log'));
                self::assertSame('worker',$batch['lastRun']['method']);
            } finally {
                proc_terminate($worker);
                proc_close($worker);
            }
            $site->request($mail,['action'=>'saveDefaults','execution'=>'cron']);
            file_put_contents($this->root . '/published/reset.html','<h1>Reset test password</h1>');
            $reset = $guest->url . 'published/reset.html?token=local-check';
            $site->request($mail, ['action'=>'test','reference'=>'preview','to'=>'check@example.org','subject'=>'Preview check',
                'text'=>'Local preview ' . $reset, 'html'=>'<p>Open the <a href="http://localhost/check">test link</a></p><img src="https://example.org/blocked.png">',
                'attachmentName'=>'sample.txt','attachmentBytes'=>base64_encode('Attachment body')]);
            $site->request('?route=formInbox&folder=published', ['action'=>'enableSqlite'],400);
            $backup = $site->request('?route=formInbox&folder=published&list=backup');
            self::assertStringStartsWith("filemagician-form-inbox/1\n", $backup);
            self::assertStringNotContainsString('Retry check', $backup);
            $viewer->request('?route=formInbox&view=mail&project=published', ['action'=>'process'],403);

            $restoreFile = $this->home . '/inbox.ndjson';
            file_put_contents($restoreFile, $backup);
            mkdir($this->root . '/restored');
            copy($this->root . '/published/forms.php', $this->root . '/restored/forms.php');
            $page->locator('#inboxFolder')->fill('restored');
            self::assertSame('all', $page->locator('#inboxFilter')->inputValue());
            $page->click('#builderFormInbox button[type=submit]');
            $page->waitForSelector('#inboxStatus:has-text("No submissions yet")');
            self::assertSame(0, $page->locator('#inboxEnableSqlite')->count());
            $page->waitForSelector('#inboxBackend:has-text("SQLite storage")');
            $page->locator('#inboxRestore')->setInputFiles($restoreFile);
            $page->waitForSelector('#inboxStatus:has-text("Restored 7 submissions")');
            $page->locator('#inboxRestore')->setInputFiles($restoreFile);
            $page->waitForSelector('#inboxStatus:has-text("Kept 7 matching entries")');
            $restored = json_decode($site->request('?route=formInbox&folder=restored'), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame(7, $restored['total']);
            self::assertSame(1, count(array_filter($restored['items'], static fn($item) => $item['read'])));
            $guest->request('restored/' . $form->getAttribute('action'), $post);
            $received = json_decode($site->request('?route=formInbox&folder=restored'), true, flags:JSON_THROW_ON_ERROR);
            self::assertSame('sqlite', $received['storage']);
            self::assertSame(8, $received['total']);

            $page->goto($site->url . '?route=mail&view=catcher&folder=published');
            $page->waitForSelector('#mailMode:has-text("Capture environment")');
            $page->getByRole('button',['name'=>'Retry check · check@example.org'])->click();
            $page->waitForSelector('#mailPreviewText:has-text("Keep the submission.")');
            $page->getByRole('button',['name'=>'Preview check · check@example.org'])->click();
            $page->waitForSelector('#mailChecks a[href="http://localhost/check"]');
            $resetLink = $page->locator('#mailChecks a[href*="reset.html"]')->getAttribute('href');
            self::assertSame($reset,$resetLink);
            $live->goto($resetLink);
            $live->waitForSelector('h1:text-is("Reset test password")');
            $page->waitForSelector('#mailChecks button:has-text("sample.txt")');
            self::assertStringNotContainsString('blocked.png', $page->locator('#mailPreviewHtml')->getAttribute('srcdoc'));
            $page->getByRole('button',['name'=>'Mobile HTML'])->click();
            self::assertNotNull($page->locator('#mailPreviewHtml')->getAttribute('data-mobile'));
            $page->getByRole('button',['name'=>'Raw MIME'])->click();
            $page->waitForSelector('#mailPreviewText:has-text("sample.txt")');
            foreach ([390, 768, 1440] as $width) {
                $page->setViewportSize($width,900);
                $layout = $page->evaluate('() => ({content:document.querySelector(".mailWorkspace").scrollWidth, viewport:innerWidth})');
                self::assertLessThanOrEqual($layout['viewport'], $layout['content'], 'Mail workspace at ' . $width . ' px');
            }
        } finally {
            $driver->close();
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['chromium'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['firefox'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['webkit'])]
    public function testEmailTemplateHistoryAndEditorLinks(string $engine): void
    {
        $app = $this->unpack();
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_FORM_ROOT'=>$this->workspace],
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:8000, env:$this->browserEnvironment($engine)));
        try {
            $page = $driver->$engine()->launch()->newPage();
            $page->setViewportSize(1440,900);
            $library = $site->url . 'mail/templates';
            $page->goto($library . '?template=starter-form-notification&panel=settings');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#emailSettings:visible');
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            self::assertSame($library,$page->url());
            $page->click('#mailForward');
            $page->waitForSelector('#emailSettings:visible');
            $page->click('#emailSaveDraft');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailVersion:visible');
            self::assertMatchesRegularExpression('~/mail/templates/edit/[a-f0-9]{32}\?panel=settings$~',$page->url());
            $editor = explode('?', $page->url())[0];
            $page->click('#emailHtml');
            $page->waitForSelector('#emailSource .ace_content');
            $page->evaluate('() => { const e = ace.edit("emailSource"); e.setValue(e.getValue().replace("New submission","Changed heading"),-1); }');
            $page->click('#emailPreviewKind [value=mobile]');
            $page->click('#emailSaveDraft');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailVersion:has-text("Version 2")');
            $link = $page->url();
            self::assertSame($editor . '?mode=source&preview=mobile',$link);
            $page->reload();
            $page->waitForSelector('#emailSource .ace_content:visible');
            $page->waitForSelector('#emailPreviewFrame[data-mobile]:visible');
            $live = $page->frameLocator('#emailPreviewFrame');
            $live->locator('h1:has-text("Changed heading")')->waitFor();
            self::assertSame($link,$page->url());
            $page->locator('#emailName')->fill('My draft');
            $page->click('#emailVersion');
            self::assertSame(2,$page->locator('#emailHistory time[datetime]')->count());
            self::assertMatchesRegularExpression('/Version 2 .*\d{2}:\d{2}/',$page->locator('#emailHistory button')->first()->textContent());
            $page->keyboard()->press('ArrowDown');
            $page->keyboard()->press('Enter');
            $past = $page->frameLocator('#emailVersionPreview iframe');
            $past->locator('h1:has-text("New submission")')->waitFor();
            self::assertSame('',$page->locator('#emailVersionPreview iframe')->getAttribute('sandbox'));
            self::assertStringContainsString('unsaved edits',$page->locator('#emailRestoreHint')->textContent());
            $page->keyboard()->press('Escape');
            $page->waitForSelector('#emailVersionPreview',['state'=>'hidden']);
            self::assertSame('My draft',$page->locator('#emailName')->inputValue());
            self::assertStringContainsString('Changed heading',$page->evaluate('ace.edit("emailSource").getValue()'));
            foreach ([320,768,1440] as $width) {
                $page->setViewportSize($width,850);
                $page->click('#emailVersion');
                $page->waitForSelector('#emailHistory:visible');
                self::assertTrue($page->evaluate('() => { const el = document.querySelector("#emailHistory"); const r = el.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && el.scrollWidth <= el.clientWidth; }'));
                $page->click('#emailHistory button:has-text("Version 1")');
                $past->locator('h1:has-text("New submission")')->waitFor();
                self::assertTrue($page->evaluate('() => { const el = document.querySelector("#emailVersionPreview"); return el.scrollWidth <= el.clientWidth && el.offsetWidth <= innerWidth; }'));
                if ($width !== 1440) $page->click('#emailVersionPreview header button');
            }
            $page->click('#emailRestoreVersion');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailVersion:has-text("Version 3")');
            $live->locator('h1:has-text("New submission")')->waitFor();
            self::assertTrue($page->locator('#emailDesign')->isEnabled());
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            self::assertSame($library,$page->url());
            $page->click('#mailForward');
            $page->waitForSelector('#emailVersion:has-text("Version 3")');
            $page->click('#emailVersion');
            self::assertSame(3,$page->locator('#emailHistory button')->count());
            $page->goto($library . '?template=' . basename($editor));
            $page->waitForSelector('#emailVersion:has-text("Version 3")');
            self::assertSame($editor,$page->url());
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            self::assertSame($library,$page->url());
            $page->goto($library . '?template=' . str_repeat('0',32));
            $page->waitForSelector('#emailDesignerStatus:has-text("no longer exists")');
            self::assertSame($library,$page->url());
            self::assertSame([],$page->pageErrors());
        } finally {
            $driver->close();
        }
    }

    public function testRichEmailDesignAndHtmlEditing(): void
    {
        $this->unpack('app');
        $site = $this->server(['FM_ROOT'=>$this->root], prefix:'app/');
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:8000));
        try {
            $page = $driver->chromium()->launch()->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=mail&view=templates');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->locator('#emailGallery button')->nth(1)->click();
            $preview = $page->frameLocator('#emailPreviewFrame');
            $preview->locator('h1:has-text("Thanks for reaching out")')->waitFor();
            $page->click('[aria-controls=emailSettings]');
            $page->click('#emailEditRich');
            $canvas = $page->frameLocator('#emailCanvas');
            $canvas->locator('section:first-child [data-field=text]')->click();
            $page->locator('#emailFormat select')->selectOption('text');
            $field = $canvas->locator('section:first-child p [data-field=text]');
            $field->click();
            $page->keyboard()->press('ControlOrMeta+a');
            $page->click('#emailFormat [aria-label=Italic]');
            $page->waitForSelector('#emailBlocks li:first-child [contenteditable] i');
            $field->click();
            $page->keyboard()->press('ControlOrMeta+a');
            $page->click('#emailFormat [aria-label="Insert link"]');
            $page->click('#emailLinkPanel button[type=reset]');
            $page->waitForSelector('#emailLinkPanel[hidden]', ['state'=>'attached']);
            $page->click('#emailFormat [aria-label="Insert link"]');
            $page->locator('#emailLinkPanel input')->fill('javascript:invalid');
            $page->click('#emailLinkPanel button[type=submit]');
            self::assertTrue($page->locator('#emailLinkError')->isVisible());
            $page->locator('#emailLinkPanel input')->fill('https://example.org/info');
            $page->locator('#emailLinkPanel input')->press('Enter');
            $canvas->locator('section:first-child a[href="https://example.org/info"]:has-text("Thanks for reaching out")')->waitFor();
            $paragraph = $page->locator('#emailBlocks li:nth-child(2) [contenteditable]');
            $paragraph->click();
            $page->keyboard()->press('ControlOrMeta+a');
            $page->click('#emailBlocks li:nth-child(2) [aria-label=Bold]');
            $canvas->locator('section:nth-child(2) b')->first()->waitFor();
            $canvas->locator('section:first-child [aria-label="Move block down"]')->click();
            $canvas->locator('section:nth-child(2) i')->waitFor();
            self::assertStringContainsString('Thanks for reaching out',$page->locator('#emailBlocks li:nth-child(2) [contenteditable]')->textContent());
            $page->click('#emailSaveDraft');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailDesignState:text-is("Saved · Version 1")');
            self::assertMatchesRegularExpression('/[?]route=mail&view=templates&template=[a-f0-9]{32}&mode=design$/',$page->url());
            $page->reload();
            $canvas->locator('section:nth-child(2) i:has-text("Thanks for reaching out")')->waitFor();
            $page->click('#emailPreviewKind [value=desktop]');
            $preview->locator('p i:has-text("Thanks for reaching out")')->waitFor();
            $preview->locator('p b:has-text("Alex Morgan")')->first()->waitFor();
            self::assertSame(0,$preview->locator('h1')->count());
            $page->click('#emailHtml');
            $page->waitForSelector('#emailSource .ace_content');
            self::assertTrue($page->locator('#emailEnvelope')->isHidden());
            self::assertTrue($page->locator('#emailPreviewFrame')->isVisible());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const bar = document.querySelector('#emailToolbar');
                    return bar.clientHeight <= 32 && bar.contains(document.querySelector('#emailPreviewKind'))
                        && bar.contains(document.querySelector('#emailTools'))
                        && [...document.querySelectorAll('#emailInspector, #emailPreview')].every(pane => getComputedStyle(pane).borderWidth === '0px');
                }
                JS));
            foreach ([1440, 768, 390, 320, 1440] as $width) {
                $page->setViewportSize($width,900);
                // Wait for the split's ResizeObserver to apply the default half-width or half-height.
                $page->waitForFunction(<<<'JS'
                    () => {
                        const layout = document.querySelector('#emailDesignerLayout');
                        const axis = innerWidth < 620 ? 'height' : 'width';
                        const size = document.querySelector('#emailInspector').getBoundingClientRect()[axis];
                        return Math.abs(size - layout.getBoundingClientRect()[axis] / 2) <= 1;
                    }
                    JS);
                self::assertSame($width < 620 ? 'horizontal' : 'vertical', $page->locator('#emailSourceResize')->getAttribute('aria-orientation'));
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const layout = document.querySelector('#emailDesignerLayout');
                        const a = document.querySelector('#emailSource').getBoundingClientRect();
                        const b = document.querySelector('#emailPreviewFrame').getBoundingClientRect();
                        const bar = document.querySelector('#emailToolbar');
                        return bar.scrollWidth <= bar.clientWidth && bar.clientHeight <= (innerWidth < 650 ? 66 : 32)
                            && layout.scrollWidth <= layout.clientWidth && layout.scrollHeight <= layout.clientHeight + 1
                            && a.height > 150 && b.height > 150 && Math.min(a.width,b.width) > 210
                            && (innerWidth < 620 ? a.bottom < b.top : a.right < b.left);
                    }
                    JS), "Source and live preview at $width px");
            }
            $divider = $page->locator('#emailSourceResize');
            $before = $page->locator('#emailSource')->boundingBox()['width'];
            $divider->press('ArrowRight');
            self::assertEqualsWithDelta($before + 20,$page->locator('#emailSource')->boundingBox()['width'],1);
            $handle = $divider->boundingBox();
            $page->mouse()->move($handle['x'] + 4,$handle['y'] + 80);
            $page->mouse()->down();
            $page->mouse()->move($handle['x'] - 36,$handle['y'] + 80);
            $page->mouse()->up();
            self::assertEqualsWithDelta($before - 20,$page->locator('#emailSource')->boundingBox()['width'],1);
            $source = $page->evaluate('ace.edit("emailSource").getValue()');
            self::assertStringContainsString('<!doctype html>', $source);
            self::assertStringContainsString('<head>', $source);
            self::assertStringContainsString('</body></html>', $source);
            self::assertStringContainsString('{{name | there}}',$source);
            self::assertStringNotContainsString('Alex Morgan',$source);
            $page->evaluate('() => { const e = ace.edit("emailSource"); e.setValue(e.getValue().replace("</head>","<style>p{color:#125688}</style></head>"),-1); }');
            self::assertTrue($page->locator('#emailDesign')->isEnabled());
            $page->waitForFunction('() => document.querySelector("#emailPreviewFrame").srcdoc.includes("p{color:#125688}")');
            $page->click('#emailPreviewKind [value=mobile]');
            $page->waitForSelector('#emailPreviewFrame[data-mobile]:visible');
            self::assertTrue($page->locator('#emailSource')->isVisible());
            self::assertFalse($page->evaluate('ace.edit("emailSource").getReadOnly()'));
            $page->evaluate('() => { const e = ace.edit("emailSource"); e.focus(); e.find("Thanks for reaching out"); }');
            $page->keyboard()->insertText('Hello {{name}}');
            $caret = $page->evaluate('ace.edit("emailSource").getCursorPosition()');
            self::assertTrue($page->locator('#emailDesign')->isDisabled());
            $preview->locator('p i:has-text("Hello Alex Morgan")')->waitFor();
            $page->click('#emailPreviewKind [value=text]');
            $page->waitForSelector('#emailPreviewCode:has-text("Hello Alex Morgan")');
            self::assertTrue($page->locator('#emailSource')->isVisible());
            $page->click('#emailPreviewKind [value=desktop]');
            $page->waitForSelector('#emailPreviewFrame:visible');
            $page->click('#emailSaveDraft');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailDesignState:text-is("Saved · Version 2")');
            self::assertSame($caret,$page->evaluate('ace.edit("emailSource").getCursorPosition()'));
            $page->click('#mailBack');
            $page->click('#emailGallery [data-kind=custom] button:has-text("Contact acknowledgement")');
            $page->waitForSelector('#emailSource .ace_content:visible');
            $preview->locator('p i:has-text("Hello Alex Morgan")')->waitFor();
            $page->click('#emailResetSource');
            $page->click('.decision [aria-label="Restore blocks"]');
            $canvas->locator('section:nth-child(2) i:has-text("Thanks for reaching out")')->waitFor();
            self::assertTrue($page->locator('#emailDesign')->isEnabled());
            $page->waitForSelector('#emailCanvas:not([inert])');
            $canvas->locator('section:nth-child(2) i')->click();
            $grip = $canvas->locator('section:nth-child(2) [data-block-grip]')->boundingBox();
            $target = $canvas->locator('section:first-child')->boundingBox();
            $page->mouse()->move($grip['x'] + 12, $grip['y'] + 12);
            $page->mouse()->down();
            $page->mouse()->move($grip['x'] + 12, $target['y'] + 4);
            $page->mouse()->up();
            $canvas->locator('section:first-child i:has-text("Thanks for reaching out")')->waitFor();
            foreach ([320,390,768,1440] as $width) {
                $page->setViewportSize($width,900);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const frame = document.querySelector('#emailCanvas').contentDocument.documentElement;
                        return frame.scrollWidth <= frame.clientWidth && [...document.querySelectorAll('#emailInspector,#emailFormat,#emailModes')]
                            .every(el => el.scrollWidth <= el.clientWidth);
                    }
                    JS), "Rich editing at $width px");
            }
            self::assertSame([], $page->pageErrors());
        } finally {
            $driver->close();
        }
    }

    public function testEmailTemplateActionsAndNewsletterConsentInAnExportedSite(): void
    {
        $this->unpack('app');
        $site = $this->server(['FM_ROOT'=>$this->root], prefix:'app/');
        $guest = new Tests\Client(substr($site->url, 0, -4));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $page = $driver->chromium()->launch()->newPage();
            $page->setViewportSize(1440,900);
            $page->goto($site->url . '?route=mail&view=templates');
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#mailBody:visible');
            $designer = $page->locator('#emailDesigner');
            $designer->waitFor();
            self::assertSame($site->url . '?route=mail&view=templates', $page->url());
            $page->waitForSelector('#emailGallery button');
            $starters = $page->evaluate('() => [...document.querySelectorAll("#emailGallery button")].map(item => item.lastChild.textContent)');
            self::assertSame(['Form notification','Contact acknowledgement','Subscription verification','Welcome','Newsletter',
                'Quotation','Invoice','Password reset','Order confirmation','Shipping update','Appointment reminder',
                'Event invitation','Support ticket','Team invitation','Service maintenance','Product launch','Feedback request','Course digest'],$starters);
            $page->locator('#emailCategory')->selectOption('Orders');
            self::assertSame(2,$page->locator('#emailGallery button:visible')->count());
            $page->locator('#emailCategory')->selectOption('');
            $page->locator('#emailSearch')->fill('invoice');
            self::assertSame(1,$page->locator('#emailGallery button:visible')->count());
            $page->locator('#emailSearch')->fill('');
            foreach ($starters as $index=>$name) {
                $page->locator('#emailGallery button')->nth($index)->click();
                $page->click('[aria-controls=emailSettings]');
                self::assertSame($name,$designer->getByLabel('Template name')->inputValue());
                self::assertSame($page->locator('#emailAccent')->inputValue(), $page->locator('#emailHex')->inputValue());
                self::assertGreaterThanOrEqual(3,$designer->locator('#emailBlocks fieldset')->count());
                $page->click('#mailBack');
                $page->waitForSelector('#emailLibrary:visible');
            }
            $page->locator('#emailGallery button')->nth(2)->click();
            $page->waitForSelector('#emailEditBar:visible');
            self::assertSame(0,$page->locator('.topbar [form=emailTemplateModel], .topbar [data-mail-actions=templates]')->count());
            self::assertSame(1,$page->locator('button[aria-label="Save template"]')->count());
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const bar = document.querySelector('#emailEditBar');
                    return !bar.querySelector('svg.lucide-arrow-left') && !document.querySelector('#emailLibraryBack')
                        && !document.querySelector('#mailBack').disabled
                        && document.querySelector('#emailVersion').hidden
                        && [...bar.querySelectorAll('button[type=submit]')].every(b => b.title === b.getAttribute('aria-label')
                            && b.querySelector('svg') && !b.textContent.trim());
                }
                JS));
            $page->waitForSelector('#emailPreviewFrame:visible');
            self::assertTrue($page->evaluate('document.querySelector("#emailInspector").getBoundingClientRect().right < document.querySelector("#emailPreviewFrame").getBoundingClientRect().left'));
            self::assertTrue($page->evaluate('Array.from(document.querySelectorAll("#emailTools button, #emailPreviewKind button, #emailBlocks button")).every(b => b.title && b.title === b.getAttribute("aria-label") && b.querySelector("svg") && !b.textContent.trim())'));
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const rows = Array.from(document.querySelectorAll('#emailBlocks li'), el => el.getBoundingClientRect());
                    return rows.length >= 3 && rows.every((row, i) => row.height && (!i || row.top >= rows[i-1].bottom));
                }
                JS));
            $preview = $page->frameLocator('#emailPreviewFrame');
            $preview->locator('h1:has-text("Confirm your email")')->waitFor();
            $page->evaluate('window.previewLoads = 0; document.querySelector("#emailPreviewFrame").addEventListener("load", () => window.previewLoads++)');
            $page->click('#emailPreviewKind [value=mobile]');
            $page->waitForSelector('#emailPreviewFrame[data-mobile]');
            $page->click('#emailPreviewKind [value=source]');
            $page->waitForSelector('#emailSource .ace_content');
            self::assertTrue($page->locator('#emailEnvelope')->isHidden());
            self::assertTrue($page->locator('#emailInboxBadge')->isHidden());
            $page->click('#emailRendered');
            self::assertTrue($page->locator('#emailEnvelope')->isHidden());
            $page->waitForSelector('#emailPreviewCode:visible');
            self::assertTrue($page->locator('#emailPreviewFrame')->isHidden());
            self::assertStringContainsString('<h1', $page->locator('#emailPreviewCode')->textContent());
            $page->click('#emailPreviewKind [value=desktop]');
            $page->waitForSelector('#emailPreviewFrame:not([data-mobile])');
            self::assertTrue($page->locator('#emailSource')->isVisible());
            $page->click('#emailHtml');
            self::assertTrue($page->locator('#emailSource')->isHidden());
            $preview->locator('h1:has-text("Confirm your email")')->waitFor();
            self::assertSame(0, $page->evaluate('window.previewLoads'));
            self::assertSame('Confirm your subscription',$page->locator('#emailPreviewSubject')->textContent());
            self::assertSame('fileMagician',$page->locator('#emailFromName')->textContent());
            self::assertSame('<hello@fileMagician.com>',$page->locator('#emailFromAddress')->textContent());
            self::assertSame('F',$page->locator('#emailAvatar')->textContent());
            self::assertNotEmpty($page->locator('#emailEnvelope time')->textContent());
            self::assertSame(0,$page->locator('#emailEnvelope details, #emailEnvelope summary')->count());
            self::assertTrue($page->locator('#emailTo')->isVisible());
            self::assertSame('To alex@example.invalid',$page->locator('#emailTo')->textContent());
            $page->click('[aria-controls=emailTesting]');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const rects = [...document.querySelectorAll('#emailTemplateTest button')].map(b => b.getBoundingClientRect());
                    return rects.length === 3 && rects.every(rect => rect.top === rects[0].top && rect.height === rects[0].height);
                }
                JS));
            $page->locator('#emailTemplateTest [name=to]')->fill('reader@example.invalid');
            self::assertSame('To reader@example.invalid',$page->locator('#emailTo')->textContent());
            $page->click('[aria-controls=emailContent]');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const cards = [...document.querySelectorAll('#emailBlocks li')];
                    return !document.querySelector('#emailPosition, #emailOutline') && cards.length >= 3
                        && cards.every(card => getComputedStyle(card).borderTopStyle === 'solid'
                            && card.querySelector('legend > button[aria-controls=emailBlockMoves]')
                            && card.querySelector('input[type=checkbox]').parentElement.textContent === 'Rules');
                }
                JS));
            $first = '#emailBlocks li:first-child';
            $last = '#emailBlocks li:last-child';
            self::assertTrue($page->locator($first . ' [aria-label="Move to top"]')->isDisabled());
            self::assertTrue($page->locator($last . ' [aria-label="Move to bottom"]')->isDisabled());
            $page->click($first . ' [aria-label="Move to bottom"]');
            self::assertSame('Heading',$page->locator($last . '[data-selected] legend')->textContent());
            $page->click($last . ' [aria-label="Move to top"]');
            self::assertSame('Heading',$page->locator($first . '[data-selected] legend')->textContent());
            self::assertTrue($page->locator($first . ' [aria-label="Move up"]')->isDisabled());
            self::assertTrue($page->locator($last . ' [aria-label="Move down"]')->isDisabled());
            $page->click($first . ' input[type=checkbox]');
            $page->waitForSelector($first . ' input[maxlength="80"]:focus');
            $page->click($first . ' [aria-label="Move down"]');
            self::assertSame('Heading',$page->locator('#emailBlocks li:nth-child(2)[data-selected] legend')->textContent());
            self::assertTrue($page->locator('#emailBlocks li:nth-child(2) input[maxlength="80"]')->isVisible());
            $page->click('#emailBlocks li:nth-child(2) [aria-label="Move up"]');
            self::assertSame('Heading',$page->locator($first . '[data-selected] legend')->textContent());
            $page->click($first . ' input[type=checkbox]');
            self::assertTrue($page->locator($first . ' input[maxlength="80"]')->isHidden());

            $page->evaluate('document.querySelector("#emailInspector").scrollTop = 0');
            $grip = $page->locator($first . ' legend > button')->boundingBox();
            $target = $page->locator('#emailBlocks li:nth-child(2)')->boundingBox();
            $dragHeading = static function () use ($page,$grip,$target) {
                $page->mouse()->move($grip['x'] + 10, $grip['y'] + 10);
                $page->mouse()->down();
                $page->mouse()->move($grip['x'] + 10, $grip['y'] + 10 + $target['height'] * .75);
                $page->waitForFunction(<<<'JS'
                    () => {
                        const [dragged, next] = document.querySelectorAll('#emailBlocks li');
                        return dragged.style.boxShadow && dragged.getBoundingClientRect().top > next.getBoundingClientRect().top
                            && next.style.translate && dragged.parentElement.style.background;
                    }
                    JS);
            };
            $dragHeading();
            $page->keyboard()->press('Escape');
            $page->mouse()->up();
            $page->waitForFunction('() => !document.querySelector("#emailBlocks").getAnimations({subtree:true}).length');
            self::assertTrue($page->evaluate('() => [...document.querySelectorAll("#emailBlocks li")].every(item => !item.style.translate && !item.style.boxShadow)'));
            self::assertSame('Heading',$page->locator($first . ' legend')->textContent());
            self::assertFalse($page->evaluate('document.querySelector("#emailBlockMoves").matches(":popover-open")'));
            $dragHeading();
            $page->mouse()->up();
            self::assertSame('Heading',$page->locator('#emailBlocks li:nth-child(2)[data-selected] legend')->textContent());
            $page->click('#emailBlocks li:nth-child(2) legend > button');
            $page->click('#emailBlockMoves [aria-label="Move up"]');
            self::assertSame('Heading',$page->locator($first . ' legend')->textContent());
            $page->click('#emailBlocks li:nth-child(3) [data-key=text]');
            $page->waitForSelector('#emailBlocks li:nth-child(3) [data-key=text]:focus');
            $page->click('#emailBlocks li:nth-child(2) [contenteditable]');
            $page->waitForSelector('#emailBlocks li:nth-child(2)[data-selected]');
            $page->locator('#emailPlaceholder')->fill('name');
            $page->click('#emailInsertField');
            self::assertStringContainsString('{{name}}', $page->locator('#emailBlocks li:nth-child(2) [contenteditable]')->textContent());
            $checkLink = $designer->locator('#emailBlocks li:nth-child(3) button[aria-label="Check URL"]');
            self::assertTrue($checkLink->isDisabled());
            $designer->getByLabel('URL or dynamic field')->first()->fill('https://example.invalid/test');
            self::assertTrue($checkLink->isEnabled());
            $designer->getByLabel('URL or dynamic field')->first()->fill('https://example.invalid/reset?secret=test');
            self::assertTrue($checkLink->isDisabled());
            $page->locator('#emailBlocks li:first-child label select')->selectOption('tiles');
            $preview->locator('table[aria-hidden=true] td')->first()->waitFor();
            $page->click('#emailAddBlock');
            $page->click('#emailBlockPicker [aria-label="Add Highlight"]');
            $page->locator('#emailBlocks li:last-child input:not([type=checkbox])')->first()->fill('Balance');
            $page->locator('#emailBlocks li:last-child textarea')->fill('Paid in full');
            $preview->getByText('Paid in full')->waitFor();
            $page->click('#emailAddBlock');
            $page->waitForSelector('#emailBlockPicker:visible');
            self::assertTrue($page->locator('#emailBlockPicker:popover-open [aria-label="Add Heading"]:focus')->isVisible());
            $page->locator('#emailBlockPicker button:focus')->press('End');
            self::assertTrue($page->locator('#emailBlockPicker [aria-label="Add HTML"]:focus')->isVisible());
            $page->locator('#emailBlockPicker [aria-label="Add Two columns"]')->press('Escape');
            self::assertTrue($page->locator('#emailAddBlock:focus')->isVisible());
            $page->click('#emailAddBlock');
            $page->click('#emailBlockPicker [aria-label="Add Two columns"]');
            $page->waitForSelector('#emailBlocks li:last-child[data-selected] textarea:focus');
            self::assertSame('Two columns', $page->locator('#emailBlocks li[data-selected] legend')->textContent());
            $page->waitForSelector('#emailBlockPicker',['state'=>'hidden']);
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            $page->click('#mailForward');
            $page->waitForSelector('#emailStudio:visible');
            self::assertSame('Two columns', $page->locator('#emailBlocks li[data-selected] legend')->textContent());
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            $page->locator('#emailGallery button')->first()->click();
            $page->waitForSelector('.decision:has-text("Discard unsaved edits to this email template?")');
            $page->click('.decision [aria-label="Discard edits"]');
            $page->click('[aria-controls=emailSettings]');
            $page->locator('#emailHex')->fill('#3870aa');
            self::assertSame('#3870aa',$page->locator('#emailAccent')->inputValue());
            $page->click('#emailGenerateText');
            $page->waitForFunction('() => document.querySelector("#emailTemplateModel textarea[name=text]").value.includes("{{submission.answers}}")');
            $designer->getByLabel('Template name')->fill('Browser sample');
            $page->click('#refreshHandler');
            $page->click('[data-mail-view=settings]');
            self::assertTrue($page->locator('#emailSaveDraft')->isHidden());
            $page->click('[data-mail-view=templates]');
            self::assertSame('Browser sample', $designer->getByLabel('Template name')->inputValue());
            $designer->getByLabel('Subject', ['exact'=>true])->fill('Browser receipt {{submission.id}}');
            $page->locator('#emailEditBar')->getByRole('button',['name'=>'Save template'])->click();
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailDesignState:text-is("Saved · Version 1")');
            self::assertTrue($page->locator('#emailDesignerStatus')->isHidden());
            $preview->locator('h1:has-text("New submission")')->waitFor();
            self::assertSame('Reference SAMPLE-001', $page->locator('#emailSettings #emailSnippet')->textContent());
            self::assertStringNotContainsString('SAMPLE-001', $page->locator('#emailEnvelope')->textContent());
            self::assertTrue($page->locator('#emailTo')->isVisible());
            self::assertStringStartsWith('To ', $page->locator('#emailTo')->textContent());
            self::assertTrue($page->evaluate('() => document.querySelector("#emailPreviewFrame").getBoundingClientRect().top - document.querySelector("#emailDesignerLayout").getBoundingClientRect().top < 120'));
            $page->click('[aria-controls=emailContent]');
            foreach ([390,768,1440] as $width) {
                $page->setViewportSize($width,900);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const bar = document.querySelector('#emailEditBar');
                        return bar.scrollWidth <= bar.clientWidth && bar.offsetHeight <= 32
                            && bar.querySelector('#emailVersion').offsetHeight >= 24
                            && [...bar.querySelectorAll('button[type=submit]')].every(b => b.offsetWidth === b.offsetHeight && b.offsetWidth >= 24);
                    }
                    JS), "Template header at $width px");
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const main = document.querySelector('.mailWorkspace');
                        const panes = [...document.querySelectorAll('#emailDesignerLayout > :not([hidden])')];
                        return panes.length === 2 && panes.every(p => p.clientHeight >= main.clientHeight - 90
                            && p.scrollWidth <= p.clientWidth);
                    }
                    JS), "Full-height template panes at $width px");
                self::assertSame(3, $page->locator('#emailBlocks li:visible')->count());
                $page->click('#emailAddBlock');
                self::assertTrue($page->evaluate(<<<'JS'
                    () => {
                        const menu = document.querySelector('#emailBlockPicker:popover-open');
                        const rect = menu.getBoundingClientRect();
                        return rect.left >= 0 && rect.right <= innerWidth && rect.top >= 0 && rect.bottom <= innerHeight
                            && menu.scrollWidth <= menu.clientWidth && menu.querySelectorAll('button svg').length === 11;
                    }
                    JS), "Block dropdown at $width px");
                $page->keyboard()->press('Escape');
                if ($width === 390) {
                    $page->click('#emailBlocks li:nth-child(3) [data-key=text]');
                    $page->waitForSelector('#emailBlocks li:nth-child(3) [data-key=text]:focus');
                    $page->click('#emailBlocks summary:text-is("Footer link")');
                    $page->waitForSelector('#emailBlocks details[open] [aria-label="Check URL"]');
                }
                self::assertTrue($page->evaluate('document.querySelector(".topbar h1").scrollWidth <= document.querySelector(".topbar h1").clientWidth'), "Mail heading at $width px");
                if ($width >= 768) self::assertTrue($page->evaluate('document.querySelector("#emailInspector").getBoundingClientRect().right < document.querySelector("#emailPreviewFrame").getBoundingClientRect().left'));
                self::assertTrue($page->evaluate('() => document.querySelector("#emailDesignerLayout").scrollWidth <= document.querySelector("#emailDesignerLayout").clientWidth'), "Template designer at $width px");
            }
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            self::assertTrue($page->locator('#emailLibraryBar #emailCategory')->isVisible());
            self::assertSame(0,$page->locator('#emailLibrary table, #emailSavedList')->count());
            self::assertSame(19,$page->locator('#emailGallery article:visible')->count());
            self::assertSame(0,$page->locator('#emailGallery [data-kind=builtin] .iconButton')->count());
            foreach ([320,390,768,1440] as $width) {
                $page->setViewportSize($width,900);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => ['emailLibraryBar','emailGallery'].every(id => {
                        const el = document.getElementById(id);
                        return el.scrollWidth <= el.clientWidth && (id !== 'emailLibraryBar' || el.clientHeight <= 32);
                    })
                    JS), "Compact template library at $width px");
            }
            $page->locator('#emailCategory')->selectOption('custom');
            self::assertSame(1,$page->locator('#emailGallery article:visible')->count());
            $page->frameLocator('#emailGallery [data-kind=custom] iframe')->locator('h1:has-text("New submission")')->waitFor();
            $page->locator('#emailSearch')->fill('missing design');
            self::assertTrue($page->locator('#emailGalleryHint')->isVisible());
            $page->locator('#emailSearch')->fill('Browser');
            self::assertSame(1,$page->locator('#emailGallery article:visible')->count());
            $page->locator('#emailSearch')->fill('');
            $page->locator('#emailCategory')->selectOption('builtin');
            self::assertSame(18,$page->locator('#emailGallery article:visible')->count());
            $page->locator('#emailCategory')->selectOption('');
            $page->click('#emailGallery [aria-label="Edit Browser sample"]');
            $page->click('[aria-controls=emailSettings]');
            self::assertSame('Browser sample',$designer->getByLabel('Template name')->inputValue());
            $page->click('#emailVersion');
            self::assertTrue($page->locator('#emailHistory:has-text("Version history")')->isVisible());
            $page->click('#emailHistory button[aria-current=true]');
            $page->waitForSelector('#emailVersionPreview iframe:visible');
            self::assertTrue($page->locator('#emailRestoreVersion')->isDisabled());
            $page->click('#emailVersionPreview header button');
            $templates = $page->evaluate("async () => (await fetch('?route=formInbox&view=templates')).json()");
            self::assertSame('Browser sample',$templates['templates'][0]['name'] ?? json_encode($templates));
            self::assertTrue($designer->locator('h3:text-is("Reuse a saved design")')->isVisible());
            $page->locator('#emailReuseTemplate')->selectOption(['label'=>'Browser sample']);
            $page->waitForSelector('#emailCopyBrand:enabled');
            $accent = $designer->locator('[name=accent]');
            $original = $accent->inputValue();
            $accent->fill('#123456');
            $page->click('#emailCopyBrand');
            self::assertSame($original,$accent->inputValue());
            $blocks = $page->locator('#emailBlocks li');
            $count = $blocks->count();
            $header = $page->locator('#emailBlocks li:first-child legend')->textContent();
            $page->locator('#emailReuseSection')->selectOption('0');
            $page->click('#emailCopySection');
            self::assertSame($count + 1,$blocks->count());
            self::assertSame($header . ' 1',$page->locator('#emailBlocks li:first-child legend')->textContent());
            self::assertSame($header . ' 2',$page->locator('#emailBlocks li:last-child legend')->textContent());
            self::assertSame($header . ' 2',$page->locator('#emailBlocks li[data-selected] legend')->textContent());
            self::assertSame($page->locator('#emailBlocks li:first-child [contenteditable]')->textContent(),$page->locator('#emailBlocks li:last-child [contenteditable]')->textContent());
            $page->click('#emailBlocks li:last-child legend > button');
            $page->click('#emailBlockMoves [aria-label="Move up"]');
            self::assertSame($header . ' 2',$page->locator('#emailBlocks li:nth-last-child(2) legend')->textContent());
            $page->click('#emailSaveAs');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailDesignState:text-is("Saved · Version 1")');
            self::assertSame('Copy of Browser sample',$designer->getByLabel('Template name')->inputValue());
            $page->click('#emailSaveAs');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailDesignState:text-is("Saved · Version 1")');
            self::assertSame('Copy 2 of Browser sample',$designer->getByLabel('Template name')->inputValue());
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            $page->click('#emailNew');
            $page->waitForSelector('#emailPreviewEmpty:visible');
            $designer->getByLabel('Template name')->fill('Custom reminder');
            $designer->getByLabel('Subject', ['exact'=>true])->fill('Check your calendar');
            $page->click('[aria-controls=emailContent]');
            $page->locator('#emailBlocks [contenteditable]')->fill('See you tomorrow');
            $page->click('#emailSaveDraft');
            $page->waitForSelector('#emailStudio:not([aria-busy]) #emailDesignState:text-is("Saved · Version 1")');
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            $page->click('#emailGallery [data-kind=custom] button:has-text("Custom reminder")');
            $preview->locator('p:has-text("See you tomorrow")')->waitFor();
            $page->click('#mailBack');
            $page->waitForSelector('#emailLibrary:visible');
            $page->click('#emailGallery [aria-label="Delete Custom reminder"]');
            $page->click('.decision [aria-label="Cancel"]');
            $page->waitForSelector('.decision',['state'=>'detached']);
            self::assertTrue($page->locator('#emailGallery [aria-label="Edit Custom reminder"]')->isVisible());
            $page->click('#emailGallery [aria-label="Delete Custom reminder"]');
            $page->click('.decision [aria-label="Delete template"]');
            $page->waitForSelector('#emailDesignerStatus:text-is("Template deleted.")');
            self::assertSame(0,$page->locator('#emailGallery [aria-label="Edit Custom reminder"]')->count());
            $page->click('#refreshHandler');
            $page->waitForFunction('() => !document.querySelector("#emailLibrary").inert');
            self::assertSame(3,$page->locator('#emailGallery [data-kind=custom]')->count());
            $page->click('#emailGallery [data-kind=custom] button:text-is("Browser sample")');
            $page->waitForSelector('#emailBlocks li');
            self::assertSame($count,$blocks->count());

            $page->goto($site->url . '?route=builder&scope=account');
            $page->waitForSelector('#builder[aria-busy=false]');
            $page->click('#builderPresets button[aria-label="Add contact form"]');
            $page->getByLabel('Send submissions to')->selectOption('php');
            $page->click('button:text-is("Load mail connections")');
            $page->waitForSelector('.builderDelivery p:has-text("No saved connections")');
            $page->getByLabel('Thank-you page (optional)')->fill('index.html');
            $page->locator('summary:text-is("Form actions")')->click();
            $page->getByRole('button',['name'=>'Add action','exact'=>true])->click();
            $page->getByLabel('Enable action')->check();
            $page->getByLabel('Owner email')->fill('owner@example.invalid');
            $picker = $page->locator('.builderDelivery select[aria-label="Email template"]');
            $page->getByRole('button',['name'=>'Load saved templates','exact'=>true])->click();
            $page->waitForFunction('() => [...document.querySelectorAll(".builderDelivery [role=status]")].some(node => node.textContent !== "")', options:["timeout"=>5000]);
            $feedback = $page->locator('.builderDelivery [role=status]')->first()->textContent();
            self::assertSame('Choose a saved email template.',$feedback);
            $page->waitForFunction('() => [...document.querySelectorAll("select option")].some(option => option.textContent === "Browser sample")');
            $picker->selectOption(['label'=>'Browser sample']);
            $page->waitForSelector('[role=status]:has-text("Template copied into this action")');
            $page->getByLabel('Visitor email field for Reply-To (optional)')->fill('email');
            $page->getByLabel('Condition field (optional)')->fill('name');
            $page->getByLabel('Field equals')->fill('Alex');
            $page->click('summary:text-is("Test rules with sample answers")');
            $sample = $page->getByLabel('Sample answers as JSON');
            $sample->fill('{"name":"Other"}');
            $page->click('button:text-is("Check rules")');
            self::assertSame('No enabled actions match.',$page->locator('.builderDelivery output')->textContent());
            $sample->fill('{"name":"Alex"}');
            $page->click('button:text-is("Check rules")');
            self::assertSame('Notify owner',$page->locator('.builderDelivery output')->textContent());
            $page->click('#builderPresets button[aria-label="Add newsletter signup"]');
            $page->getByLabel('Send submissions to')->selectOption('php');
            $page->locator('summary:text-is("Newsletter consent")')->click();
            $page->getByLabel('Subscriber list reference')->fill('studio');
            $newsletter = $page->locator('details:has(> summary:text-is("Newsletter consent"))');
            $newsletter->getByRole('button',['name'=>'Load saved templates'])->first()->click();
            $newsletter->locator('[role=status]:has-text("Choose a saved email template")')->waitFor();
            $newsletter->locator('select[aria-label="Verification template"]')->selectOption(['label'=>'Browser sample']);
            $newsletter->locator('[role=status]:has-text("Template copied into this action")')->waitFor();
            $zip = $this->exportSite($page);
            self::assertTrue($zip->extractTo($this->root . '/followup'));
            self::assertStringNotContainsString('owner@example.invalid',$zip->getFromName('index.html'));
            $zip->close();

            $site->login($this->password);
            $mail = '?route=formInbox&view=mail&folder=followup';
            $site->request($mail,['action'=>'saveDefaults','publicUrl'=>$guest->url . 'followup','execution'=>'cron','formActions'=>'capture']);
            $live = $page->context()->newPage();
            $live->goto($guest->url . 'followup/index.html');
            $contact = 'followup/' . $live->locator('form[data-fm-inbox=form]')->getAttribute('action');
            $signup = 'followup/' . $live->locator('form[data-fm-inbox=newsletter]')->getAttribute('action');
            $guest->request('followup/forms.php?postmark=1',['event'=>'Unauthenticated'],403);
            $guest->request('followup/forms.php?brevo=1',['event'=>'Unauthenticated'],403);
            $outcome = $live->evaluate(<<<'JS'
                async () => {
                    const form = document.querySelector('form[data-fm-inbox=form]');
                    const data = new URLSearchParams({name:'Alex',email:'alex@example.invalid',message:'Hello',_fm_check:''});
                    const response = await fetch(form.action,{method:'POST',headers:{Accept:'application/json'},body:data});
                    return response.json();
                }
                JS);
            self::assertSame('index.html',$outcome['thanks']);
            $guest->request($signup,['email'=>'alex@example.invalid','_fm_check'=>''],422);
            $guest->request($signup,['email'=>'alex@example.invalid','_fm_check'=>'','_fm_consent'=>'1']);

            $audience = '?route=formInbox&view=audience&folder=followup';
            $pending = json_decode($site->request($audience),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame('pending',$pending['records'][0]['status']);
            $jobs = json_decode($site->request($mail),true,flags:JSON_THROW_ON_ERROR)['jobs'];
            $notice = array_values(array_filter($jobs,static fn($item) => $item['to'] === 'owner@example.invalid' && str_starts_with($item['subject'],'Browser receipt ')));
            self::assertSame('captured',$notice[0]['state']);
            self::assertSame('owner@example.invalid',$notice[0]['to']);
            self::assertSame('alex@example.invalid',$notice[0]['replyTo']);
            $verification = array_values(array_filter($jobs,static fn($item) => str_contains($item['action'],'newsletter-verify')));
            $message = json_decode($site->request($mail . '&message=' . $verification[0]['id']),true,flags:JSON_THROW_ON_ERROR)['message'];
            self::assertStringStartsWith('Browser receipt ',$message['subject']);
            self::assertStringContainsString('border-top:5px solid #3870aa', $message['html']);
            self::assertStringContainsString('@media only screen and (max-width:520px)', $message['html']);
            preg_match('/subscription=([a-f0-9]{64})/',$message['text'],$link);
            $confirm = 'followup/forms.php?subscription=' . $link[1];
            $guest->request($confirm);
            $pending = json_decode($site->request($audience),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame('pending',$pending['records'][0]['status']);
            $guest->request($confirm,['confirm_subscription'=>'1']);
            $guest->request($confirm,['confirm_subscription'=>'1'],410);
            $active = json_decode($site->request($audience),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame('active',$active['records'][0]['status']);

            $threads = '?route=formInbox&view=threads&folder=followup';
            $id = $notice[0]['submission'];
            $site->request($threads,['id'=>$id,'action'=>'save','notes'=>'Keep this private','draft'=>'A draft reply']);
            $site->request($threads,['id'=>$id,'action'=>'send','to'=>'alex@example.invalid',
                'subject'=>'Missing scheduler','text'=>'Not queued','scheduled'=>gmdate('Y-m-d\TH:i:s.000\Z',time()+3600)],409);
            $cron = proc_open([PHP_BINARY,$this->root . '/followup/forms.php','cron',$this->root],
                [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['pipe','w']],$pipes);
            self::assertIsResource($cron);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            self::assertSame(0,proc_close($cron),$errors);
            $result = json_decode($site->request($threads,['id'=>$id,'action'=>'send','to'=>'alex@example.invalid',
                'subject'=>'Scheduled reply','text'=>'I will reply tomorrow.','scheduled'=>gmdate('Y-m-d\TH:i:s.000\Z',time()+3600)]),true,flags:JSON_THROW_ON_ERROR);
            self::assertStringContainsString('Scheduled for',$result['notice']);
            $thread = json_decode($site->request($threads . '&id=' . $id),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame('Keep this private',$thread['metadata']['notes']);
            self::assertContains('queued',array_column($thread['jobs'],'state'));
            $site->request($threads,['action'=>'move','ids'=>$id,'destination'=>'archive']);
            $archive = json_decode($site->request($threads . '&mailFolder=archive'),true,flags:JSON_THROW_ON_ERROR);
            self::assertSame($id,$archive['items'][0]['id']);
            $sent = json_decode($site->request($threads,['id'=>$id,'action'=>'send','to'=>'alex@example.invalid',
                'subject'=>'Test HTML','format'=>'html','text'=>'<b>Hello</b><script>bad()</script>',
                'attachmentName'=>'receipt.txt','attachmentBytes'=>base64_encode('Receipt')]),true,flags:JSON_THROW_ON_ERROR);
            $captured = json_decode($site->request($mail . '&message=' . $sent['job']),true,flags:JSON_THROW_ON_ERROR)['message'];
            self::assertStringContainsString('<b>Hello</b>',$captured['html']);
            self::assertStringNotContainsString('bad()',$captured['html']);
            self::assertSame('receipt.txt',$captured['attachment']['name']);

            $site->request($mail,['action'=>'saveConnection','mode'=>'capture','reference'=>'news',
                'from'=>'sender@example.invalid','name'=>'Newsletter capture']);
            $site->request('?route=formInbox&view=templates&folder=followup',['action'=>'save','version'=>'0',
                'template'=>json_encode(['name'=>'News','subject'=>'Weekly update','blocks'=>[['type'=>'text','text'=>'Welcome.']]],JSON_THROW_ON_ERROR)]);
            $page->goto($site->url . '?route=mail&folder=followup');
            $page->click('[data-mail-view=campaigns]');
            $page->waitForSelector('#campaignRows .listEmpty:visible');
            self::assertTrue($page->locator('#campaignForm')->isHidden());
            $page->click('#campaignNew');
            $campaign = $page->locator('#campaignForm');
            $campaign->locator('[name=list]')->fill('studio');
            $campaign->locator('[name=template]')->selectOption(['label'=>'News']);
            $campaign->locator('[name=reference]')->selectOption('news');
            $page->click('#campaignPreview');
            $page->waitForSelector('#campaignSummary:has-text("Capture")');
            self::assertSame('alex@example.invalid',$page->locator('#campaignRecipients')->textContent());
            self::assertFalse($campaign->locator('[name=confirm]')->isChecked());
            $campaign->locator('[name=tag]')->fill('missing');
            self::assertTrue($page->locator('#campaignReview')->isHidden());
            $site->request($mail,['action'=>'replay','id'=>$verification[0]['id'],'confirmLive'=>'1','to'=>'other@example.invalid'],409);
            $page->click('[data-mail-view=conversations]');
            $page->click('#mailCompose');
            $reply = $page->locator('#mailThreadReply');
            $reply->locator('#mailSavedReply')->selectOption(['label'=>'News']);
            $page->click('#mailInsertReply');
            $page->waitForFunction('() => document.querySelector("#mailThreadReply textarea[name=text]").value === "Welcome."');
            $reply->locator('[name=to]')->fill('standalone@example.invalid');
            $page->click('#mailSaveThreadDraft');
            $page->waitForSelector('#mailThreadStatus:has-text("Conversation saved.")');
            $page->click('#mailBack');
            $page->click('#mailCompose');
            $page->waitForSelector('#mailToRow button[value="standalone@example.invalid"]');
            $reply->locator('button.primary')->click();
            $page->waitForSelector('#mailThreadHistory:has-text("standalone@example.invalid")');
            $page->click('#mailBack');
            $page->click('#mailFolders button[value=archive]');
            $page->locator('#mailThreadSearch [name=q]')->fill('unmatched-query');
            $page->click('#mailThreadSearch [aria-label=Search]');
            $page->waitForSelector('#mailEmpty:has-text("No matches")');
            $page->click('#mailResetSearch');
            $page->waitForSelector('#mailThreadList tr:has-text("Hello")');
            foreach ([320,390,768,1440] as $width) {
                $page->setViewportSize($width,900);
                self::assertTrue($page->evaluate('() => document.querySelector("main").scrollWidth <= document.querySelector("main").clientWidth'),"Inbox at $width px");
            }
            $page->click('#mailSelectPage');
            $page->click('#mailMoveThreads button[value=read]');
            $page->waitForSelector('#mailThreadList button[aria-label="Mark as unread"]');
            $page->click('#mailThreadList button[aria-label="Mark as unread"]');
            $page->waitForSelector('#mailThreadList tr[data-unread]');
            $page->click('#mailThreadList button[aria-label=Delete]');
            $page->waitForSelector('#mailEmpty:has-text("Archive is empty")');
            $page->click('#mailFolders button[value=trash]');
            $page->click('#mailThreadList button[aria-label="Restore to inbox"]');
            $page->waitForSelector('#mailEmpty:has-text("Trash is empty")');
            $page->click('#mailFolders button[value=inbox]');
            $page->click('#mailThreadList tr:has-text("Hello") td:nth-child(3) button');
            $page->waitForSelector('#mailThreadSource:has-text("' . $id . '")');
            $export = $page->evaluate(<<<'JS'
                async () => {
                    const original = URL.createObjectURL;
                    try {
                        const download = new Promise(resolve => {
                            URL.createObjectURL = blob => {
                                resolve(blob.text());
                                return original.call(URL, blob);
                            };
                        });
                        document.querySelector('#mailThreadExport').click();
                        return JSON.parse(await download);
                    } finally { URL.createObjectURL = original; }
                }
                JS);
            self::assertSame($id,$export['id']);
            self::assertSame('Keep this private',$export['metadata']['notes']);
            self::assertContains('Hello',array_column($export['record']['answers'],'value'));
            self::assertContains('queued',array_column($export['jobs'],'state'));
            self::assertArrayNotHasKey('settings',$export);
            $page->click('#mailReply');
            self::assertSame('alex@example.invalid',$reply->locator('#mailToRow button[value]')->textContent());
            self::assertSame('text',$reply->locator('[name=format]')->inputValue());
            $reply->locator('[name=text]')->fill('');
            $page->click('#mailThreadForward');
            self::assertSame('',$reply->locator('[name=to]')->inputValue());
            self::assertSame(0,$reply->locator('.mailChips button')->count());
            self::assertStringContainsString('Hello',$reply->locator('[name=text]')->inputValue());
            self::assertStringNotContainsString('Keep this private',$reply->locator('[name=text]')->inputValue());
            $page->click('[data-mail-view=mailboxes]');
            $page->waitForSelector('#mailboxList .listEmpty:visible');
            self::assertTrue($page->locator('#mailboxConnection')->isHidden());
            $page->click('#mailboxNew');
            $box = $page->locator('#mailboxConnection');
            $page->waitForSelector('#mailboxesPanel:not([aria-busy]) #mailboxConnection:not([inert])');
            foreach (['reference'=>'support','name'=>'Support','host'=>'mail.example.invalid','username'=>'fixture',
                'password'=>'private-fixture','keyword'=>'Help','label'=>'Support'] as $field=>$value) {
                $box->locator('[name=' . $field . ']')->fill($value);
            }
            self::assertFalse($box->locator('[name=scheduled]')->isChecked());
            $box->locator('[name=scheduled]')->check();
            self::assertSame('support',$box->locator('[name=reference]')->inputValue());
            $page->click('.topbar #mailboxSave');
            $page->waitForSelector('#mailboxesPanel:not([aria-busy]) #mailboxConnection:not([inert])');
            self::assertSame('Mailbox saved.',$page->locator('#mailboxStatus')->textContent());
            self::assertSame('',$box->locator('[name=password]')->inputValue());
            self::assertSame('support',$page->locator('#mailboxRefresh [name=mailbox]')->inputValue());
            self::assertTrue($box->locator('[name=scheduled]')->isChecked());
            self::assertTrue($page->locator('#mailboxFolders')->isVisible());
            $page->click('#mailboxListBack');
            $page->click('#mailboxNew');
            self::assertSame('', $box->locator('[name=reference]')->inputValue());
            $page->click('#mailboxListBack');
            $page->click('#mailboxList td button:text-is("Support")');
            self::assertSame('support', $box->locator('[name=reference]')->inputValue());
            self::assertTrue($box->locator('[name=scheduled]')->isChecked());
            $mailboxes = '?route=formInbox&view=mailboxes&folder=followup';
            self::assertStringNotContainsString('private-fixture',$site->request($mailboxes));
            $site->request($mailboxes,['action'=>'rename','mailbox'=>'support','mailFolder'=>'INBOX','newFolder'=>'Other'],400);
            $site->request($mailboxes,['action'=>'read','mailbox'=>'support','uid'=>'42','validity'=>'1','revision'=>'stale'],409);

            foreach ([390,768,1440] as $width) {
                $page->setViewportSize($width,900);
                self::assertTrue($page->evaluate('() => document.querySelector(".mailWorkspace").scrollWidth <= document.querySelector(".mailWorkspace").clientWidth'),"Conversations at $width px");
            }
            $site->csrf = '';
            $site->request($threads,['action'=>'move','ids'=>$id,'destination'=>'trash'],403);
            $site->request($threads,['action'=>'read','ids'=>$id],403);
            $site->request($mailboxes,['action'=>'trash','mailbox'=>'support','uid'=>'42','confirm'=>'1'],403);
            $site->request($mailboxes,['action'=>'create','mailbox'=>'support','newFolder'=>'Test'],403);
            $site->request('?route=formInbox&view=campaigns&folder=followup',['action'=>'schedule'],403);
            $page->click('[data-mail-view=settings]');
            $page->locator('#mailSite [name=folder]')->fill('');
            $page->click('#mailSite button');
            $page->waitForFunction('() => !location.search.includes("followup") && document.querySelector("#mailBody:not([hidden])") !== null');
            self::assertSame('',$page->locator('#mailThreadReply [name=text]')->inputValue());
            self::assertSame(0,$page->locator('#mailThreadAnswers dd')->count());
        } finally {
            $driver->close();
        }
    }

    private function exportSite(object $page): ZipArchive
    {
        $page->evaluate(<<<'JS'
            () => {
                const create = URL.createObjectURL.bind(URL);
                window.siteArchive = null;
                URL.createObjectURL = blob => {
                    if (blob.type === 'application/zip') {
                        blob.arrayBuffer().then(buffer => {
                            const bytes = new Uint8Array(buffer);
                            window.siteArchive = btoa(Array.from(bytes, byte => String.fromCharCode(byte)).join(''));
                        });
                    }
                    return create(blob);
                };
            }
            JS);
        $page->click('#builderHtml');
        $page->waitForSelector('#builderHtml:enabled');
        $page->waitForFunction("() => window.siteArchive !== null || !/^(Building site ZIP|Draft saved privately|Unsaved draft)/.test(document.querySelector('#builderStatus').textContent)");
        self::assertNotNull($page->evaluate('window.siteArchive'), $page->locator('#builderStatus')->textContent());
        $path = tempnam($this->home, 'site-zip');
        file_put_contents($path, base64_decode($page->evaluate('window.siteArchive'), true));
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        return $zip;
    }

}
