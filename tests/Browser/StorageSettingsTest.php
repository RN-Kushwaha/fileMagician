<?php
declare(strict_types=1);

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class StorageSettingsTest extends SiteTest
{
    public function testInspectAndMaintainPrivateDatabases(): void
    {
        $this->unpack();
        $site = $this->server(['FM_FORM_ROOT'=>$this->workspace]);
        $directory = FormStorage::directory(realpath($this->workspace . '/scratch'),realpath($this->workspace));
        SiteDatabase::open($directory);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#explorer:visible');
            $page->click('#settingsHandler');
            $page->click('#settingsDrawer [data-settings=storage]');
            $page->waitForSelector('#databaseName:text-is("system.sqlite")');
            $page->locator('#storageTimezone input')->fill('Europe/Paris');
            $page->click('#storageTimezone button');
            $page->waitForSelector('#timezoneMessage:has-text("Time zone saved")');
            $page->locator('#databaseStorage [name=loginDays]')->fill('60');
            $page->click('#storageRetention button');
            $page->waitForSelector('#storageMessage:has-text("Retention saved")');
            $database = $page->locator('#storageSource select');
            $database->selectOption('users');
            $page->waitForSelector('#databaseName:text-is("users.sqlite")');
            $page->click('[data-operation=check]');
            $page->waitForSelector('#storageMessage:has-text("checks passed")');
            $page->click('[data-operation=backup]');
            $page->waitForSelector('#storageMessage:has-text("backup-users-")');
            self::assertCount(1,glob($this->home.'/state/backup-users-*.sqlite'));
            $page->click('[data-operation=cleanup]');
            $page->click('.decision:not([inert]) [aria-label="Clean up"]');
            $page->waitForSelector('#storageMessage:has-text("Cleanup complete")');
            $database->selectOption('mail');
            $page->waitForSelector('#storageMessage:has-text("No mail database")');
            $page->locator('#storageSource input')->fill('scratch');
            $page->click('#storageSource button');
            $page->waitForSelector('#databaseName:text-is("mail.sqlite")');
            self::assertSame('0',$page->locator('[name=submissionDays]')->inputValue());
            foreach ([320,390,768,1440] as $width) {
                $page->setViewportSize($width,840);
                self::assertTrue($page->evaluate('() => ["#settings","#databaseStorage","#storageReport"].every(selector => {
                    const el = document.querySelector(selector);
                    return el.scrollWidth <= el.clientWidth + 1;
                })'),"Storage fits at $width px");
            }
            $database->selectOption('system');
            $page->waitForSelector('#databaseName:text-is("system.sqlite")');
            self::assertSame('60',$page->locator('[name=loginDays]')->inputValue());
            $browser->close();
        } finally {
            $driver->close();
        }
    }

    public function testPrivateFileSettingsWorkWithoutManagerDatabases(): void
    {
        $this->unpack();
        $state = $this->home . '/state';
        mkdir($state,0700);
        file_put_contents($state . '/account.json', json_encode([
            'email'=>self::EMAIL, 'hash'=>$this->env['FM_PASSWORD_HASH'],
        ], JSON_THROW_ON_ERROR));
        chmod($state . '/account.json',0600);
        $site = $this->server(['FM_ROOT'=>$this->workspace,'FM_STATE'=>$state,'FM_SQLITE'=>'0'],hosting:true);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->waitForSelector('#explorer:visible');
            $page->click('#settingsHandler');
            $page->click('#settingsDrawer [data-settings=storage]');
            $page->waitForSelector('#databaseStorage:has-text("Sign-in · Private files")');
            $page->waitForSelector('#databaseStorage:has-text("Application settings · Private files")');
            $page->setViewportSize(320,840);
            self::assertTrue($page->evaluate('() => {
                const panel = document.querySelector("#databaseStorage");
                return panel.scrollWidth <= panel.clientWidth + 1;
            }'));
            $page->locator('#storageTimezone input')->fill('UTC');
            $page->click('#storageTimezone button');
            $page->waitForSelector('#timezoneMessage:has-text("Time zone saved")');
            self::assertSame(['timezone'=>'UTC'],json_decode(file_get_contents($state . '/settings.json'),true));
            self::assertSame([],glob($state . '/*.sqlite'));
            $browser->close();
        } finally {
            $driver->close();
        }
    }
}
