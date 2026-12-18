<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class ReviewUrlTest extends SiteTest
{
    public static function modes(): array {
        return [[false, false, false, 'manager', 'manager'], [true, false, false, 'manager', 'manager'],
            [true, true, false, 'manager', 'manager'], [true, false, true, 'manager', 'manager'],
            [true, false, false, 'mé', 'm%c3%a9']];
    }

    #[DataProvider('modes')]
    public function testReviewUrlRestoresPositionAndNavigation(bool $clean, bool $rejectEncoded, bool $fakeEncoded, string $folder, string $prefix): void
    {
        $app = $this->unpack($folder . '/');
        $content = implode("\n", array_map(fn($i) => 'line ' . $i, range(1,2500))) . "\n";
        file_put_contents($this->workspace . '/scratch/review #.txt', $content);
        $site = $clean ? $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/' . $prefix, 'PATH'=>'/nonexistent',
            'FM_TEST_REJECT_ENCODED_SLASH'=>$rejectEncoded ? '1' : '', 'FM_TEST_FAKE_ENCODED_SLASH'=>$fakeEncoded ? '1' : ''],
            prefix:$prefix . '/', router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php')) :
            $this->server(['PATH'=>'/nonexistent'], prefix:$prefix . '/');
        $site->login($this->password);
        $status = json_decode($site->request('?route=source'), true);
        $checkpoint = json_decode($site->request('?route=source', ['head'=>$status['head'], 'message'=>'Baseline',
            'files'=>json_encode($status['changes'])]), true)['id'];
        file_put_contents($this->workspace . '/scratch/review #.txt', str_replace('line 1000', 'changed line 1000', $content));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setViewportSize(1200,800)->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]')->click('#sidebarSource');
            $page->click('#sourceChanges button[title="scratch/review #.txt"]');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .comparisonLines');
            $page->waitForFunction('() => location.href.includes("review%20%23.txt")');
            $page->locator('.sourceDiffView:not([hidden]) .comparisonLines')->first()->evaluate('node => { node.scrollTop = 16000; }');
            $page->waitForFunction('() => Number(new URL(location.href).searchParams.get("line")) >= 790');
            $url = $page->evaluate('location.href');
            self::assertStringContainsString('/' . rawurlencode($folder) . '/', $url);
            $expected = !$clean ? 'review=scratch%2Freview%20%23.txt' :
                ($rejectEncoded || $fakeEncoded ? '/review/scratch/review%20%23.txt' : '/review/scratch%2Freview%20%23.txt');
            self::assertStringContainsString($expected, $url);
            if ($folder === 'mé') $page->goto(str_replace('/m%C3%A9/', '/m%c3%a9/', $url));
            else $page->reload();
            $page->waitForSelector('.sourceDiffView:not([hidden]) .comparisonLines');
            $page->waitForFunction('() => document.querySelector(".sourceDiffView:not([hidden]) .comparisonLines")?.scrollTop >= 15800');
            self::assertSame('true', $page->locator('#sourceChanges button[title="scratch/review #.txt"]')->getAttribute('aria-current'));
            $page->locator('#sourceChanges button[title="scratch/review #.txt"]')->dblclick();
            $page->waitForSelector('.tab.active:not(.diffTab)');
            $page->goBack();
            $page->waitForSelector('.diffTab.active');
            $page->waitForFunction('() => document.querySelector(".sourceDiffView:not([hidden]) .comparisonLines")?.scrollTop >= 15800');
            $historicalPath = $clean ? 'review/scratch/review%20%23.txt?checkpoint=' : '?review=scratch%2Freview%20%23.txt&checkpoint=';
            $page->goto($site->url . $historicalPath . $checkpoint . '&line=800');
            $page->waitForSelector('.sourceDiffView:not([hidden]) .comparisonLines');
            $page->waitForFunction('() => document.querySelector(".sourceDiffView:not([hidden]) .comparisonLines")?.scrollTop >= 15800');
            self::assertSame('true', $page->locator('#sourceHistory')->getAttribute('aria-pressed'));
            self::assertStringContainsString('checkpoint=' . $checkpoint, $page->evaluate('location.href'));
            $page->reload();
            $page->waitForSelector('.sourceDiffView:not([hidden]) .comparisonLines');
            $page->waitForFunction('() => document.querySelector(".sourceDiffView:not([hidden]) .comparisonLines")?.scrollTop >= 15800');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
