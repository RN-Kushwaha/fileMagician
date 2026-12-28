<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Assertions\Expect;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class DateTimeTest extends SiteTest
{
    public static function modes(): iterable { yield 'file-only' => [false]; yield 'sqlite' => [true]; }

    #[DataProvider('modes')]
    public function testSettingsApplyAcrossViewsAndPreserveChronologicalSorting(bool $indexed): void
    {
        if ($indexed && !extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite extension absent.');
        $this->unpack();
        file_put_contents($this->workspace . '/older.txt', 'old');
        file_put_contents($this->workspace . '/newer.txt', 'new');
        touch($this->workspace . '/older.txt', strtotime('2023-12-31 18:00:00 UTC'));
        touch($this->workspace . '/newer.txt', strtotime('2024-01-02 01:00:00 UTC'));
        $site = $this->server(['FM_SQLITE'=>$indexed ? '1' : '0', 'FM_TIMEZONE'=>'Asia/Kolkata']);
        $site->login($this->password);
        $id = 'scratch/history.txt';
        $site->files('save_content', ['newfile'=>1, 'content'=>base64_encode('before'), 'id'=>$id]);
        $file = $site->files('get_content', ['id'=>$id]);
        $site->files('save_content', ['revision'=>$file['info']['revision'], 'content'=>base64_encode('after'), 'id'=>$id]);
        $status = json_decode($site->request('?route=source'), true, flags:JSON_THROW_ON_ERROR);
        $site->request('?route=source', ['head'=>$status['head'], 'message'=>'Date test', 'files'=>json_encode($status['changes'])]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:15000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newContext(['timezoneId'=>'America/New_York'])->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#fileTree');
            self::assertSame([], $page->pageErrors());
            $older = $page->locator('#fileLists .folderItem[data-id="older.txt"]');
            $older->waitFor();
            self::assertSame('2023-12-31 13:00:00', $older->locator('.itemDetail-modified')->textContent());
            $older->locator('.itemName')->click();
            Expect::locator($page->locator('#details'))->toContainText('Modified 2023-12-31 13:00:00');
            $page->click('#settingsHandler');
            $tools = $page->locator('#settingsDrawer');
            $tools->locator('[data-settings=datetime]')->click();
            $tools->locator('#settings[data-ready=true]')->waitFor();
            self::assertSame(12, $tools->locator('#dateFormat option')->count());
            self::assertStringContainsString('2024-11-22 16:07:08', $tools->locator('#dateFormat option[value=ymd]')->textContent());
            foreach ([
                'ymd'=>'2023-12-31 13:00:00', 'ymd-slash'=>'2023/12/31 13:00:00',
                'dmy'=>'31/12/2023 13:00:00', 'dmy-dash'=>'31-12-2023 13:00:00', 'dmy-dot'=>'31.12.2023 13:00:00',
                'mdy'=>'12/31/2023 13:00:00', 'mdy-dash'=>'12-31-2023 13:00:00',
                'dmy-short'=>'31 Dec 2023 13:00:00', 'mdy-short'=>'Dec 31, 2023 13:00:00',
                'dmy-long'=>'31 December 2023 13:00:00', 'mdy-long'=>'December 31, 2023 13:00:00',
            ] as $preset => $expected) {
                $tools->locator('#dateFormat')->selectOption($preset);
                Expect::locator($older->locator('.itemDetail-modified'))->toHaveText($expected);
            }
            $tools->locator('#dateFormat')->selectOption('dmy');
            $tools->locator('#timeFormat')->selectOption('12');
            self::assertStringContainsString('22/11/2024 04:07:08 pm', $tools->locator('#dateFormat option[value=dmy]')->textContent());
            self::assertStringContainsString('04:07:08 pm', $tools->locator('#timeFormat option[value="12"]')->textContent());
            self::assertMatchesRegularExpression('~^\\d{2}/\\d{2}/\\d{4} \\d{2}:\\d{2}:\\d{2} [ap]m$~i', $tools->locator('#dateTimeExample')->textContent());
            $page->click('#sidebarExplorer');
            Expect::locator($older->locator('.itemDetail-modified'))->toHaveText('31/12/2023 01:00:00 pm');
            Expect::locator($page->locator('#details'))->toContainText('Modified 31/12/2023 01:00:00 pm');
            $page->click('#sortFilterButton');
            $page->locator('#folderSortKey')->selectOption('modified');
            $page->locator('#folderSortOrder')->selectOption('asc');
            $page->keyboard()->press('Escape');
            $order = $page->evaluate('() => [...document.querySelectorAll("#fileLists .folderItem[data-id]")].map(row => row.dataset.id)');
            self::assertLessThan(array_search('newer.txt', $order, true), array_search('older.txt', $order, true));
            $page->locator('#fileTree [data-path="older.txt"]')->click();
            $page->waitForSelector('.editor:visible');
            $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).setValue("unsaved draft")');
            $page->waitForSelector('.tab.unsaved');
            $settings = $page->context()->newPage();
            $settings->goto($site->url . '?settings=datetime');
            $settings->waitForSelector('#settings[data-ready=true]');
            $settings->locator('#timeFormat')->selectOption('24');
            Expect::locator($page->locator('#details'))->toContainText('Modified 31/12/2023 13:00:00');
            self::assertSame('unsaved draft', $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            $settings->locator('#timeFormat')->selectOption('12');
            Expect::locator($page->locator('#details'))->toContainText('Modified 31/12/2023 01:00:00 pm');
            $settings->close();
            $page->click('#sidebarSource')->click('#sourceHistory');
            $page->waitForSelector('#sourceRecords .checkpointRow small');
            self::assertMatchesRegularExpression('~\\d{2}/\\d{2}/\\d{4} \\d{2}:\\d{2}:\\d{2} [ap]m~i', $page->locator('#sourceRecords .checkpointRow small')->first()->textContent());
            $server = $page->waitForPopup(fn() => $page->click('#sidebarServer'));
            // The server renders a fallback timestamp before the saved preferences are applied.
            $server->locator('#serverTime[data-date-time]')->waitFor();
            self::assertMatchesRegularExpression('~^\\d{2}/\\d{2}/\\d{4} \\d{2}:\\d{2}:\\d{2} [ap]m Asia/Kolkata$~i', $server->locator('#serverTime')->textContent());
            $server->locator('[data-system-view=history]')->click();
            $server->locator('#activityResults .activityRecord .activityTimestamp small')->first()->waitFor();
            self::assertMatchesRegularExpression('~\\d{2}/\\d{2}/\\d{4} \\d{2}:\\d{2}:\\d{2} [ap]m~i', $server->locator('#activityResults .activityRecord .activityTimestamp small')->first()->textContent());
            self::assertSame('dmy', $page->evaluate('localStorage.getItem("fileMagician.datetime.dateFormat")'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
