<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class DatabaseBackupSettingsTest extends SiteTest
{
    public function testSettingsScheduleAndSavedRestore(): void
    {
        if (!class_exists(SQLite3::class) || !in_array('sqlite',PDO::getAvailableDrivers(),true)) self::markTestSkipped('Requires SQLite.');
        $this->unpack();
        $db = new PDO('sqlite:'.$this->workspace.'/source.sqlite');
        $db->exec('CREATE TABLE notes(id INTEGER PRIMARY KEY); INSERT INTO notes VALUES(7)');
        $profile = ['name'=>'Source','driver'=>'sqlite','path'=>'source.sqlite','backupRoot'=>$this->workspace];
        $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]')->click('#settingsHandler')->click('[data-settings=backups]');
            $page->locator('#databaseBackups form select')->selectOption('1440');
            $page->click('#databaseBackups input[type=checkbox]');
            $page->click('#databaseBackups button:text-is("Save backup settings")');
            $page->waitForSelector('#databaseBackups [role=status]:has-text("settings saved")');
            $page->waitForSelector('#databaseBackups p:has-text("Restore test overdue")');
            $page->waitForSelector('#databaseBackups p:has-text("one extra tested copy")');
            $page->click('#databaseBackups button:text-is("Back up now")');
            $page->click('#databaseBackups details summary');
            $page->locator('#databaseBackups [aria-label="New SQLite file"]')->fill('recovered.sqlite');
            $page->click('#databaseBackups button:text-is("Review restore")');
            $button = $page->locator('#databaseBackups button:text-is("Restore and verify")');
            $page->waitForSelector('#databaseBackups button:text-is("Restore and verify")');
            self::assertTrue($button->isDisabled());
            foreach ([390,768,1280] as $width) {
                $page->setViewportSize($width,840);
                self::assertTrue($page->evaluate('() => { const el=document.querySelector("#databaseBackups"); return el.scrollWidth <= el.clientWidth+1; }'),"Overflow at $width");
            }
            $page->locator('#databaseBackups [aria-label="Type the new destination to confirm"]')->fill('recovered.sqlite');
            $button->click();
            $page->waitForSelector('#databaseBackups [role=status]:has-text("verified")');
            self::assertSame(7,(new PDO('sqlite:'.$this->workspace.'/recovered.sqlite'))->query('SELECT id FROM notes')->fetchColumn());
            $page->goto($site->url.'?route=database');
            $page->waitForSelector('#dbTableList a[title=notes]');
            $page->click('#dbAdmin');
            $page->click('#dbWorkNav [data-view=recovery]');
            $page->click('#dbWorkPanel summary:has-text("Manual")');
            $page->locator('#dbWorkPanel [aria-label="New SQLite file"]')->fill('cancelled.sqlite');
            $page->click('#dbWorkPanel button:text-is("Review restore")');
            $page->click('#dbWorkPanel button:text-is("Cancel")');
            $page->waitForSelector('#dbWorkStatus:has-text("Review cancelled")');
            self::assertFileDoesNotExist($this->workspace.'/cancelled.sqlite');
            self::assertSame([],$page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
