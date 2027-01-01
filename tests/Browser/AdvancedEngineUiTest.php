<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;

require_once __DIR__.'/../Support/DatabaseFixture.php';

final class AdvancedEngineUiTest extends SiteTest
{
    use Tests\DatabaseFixture;

    #[TestWith(['sqlite'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    #[TestWith(['pgsql'])]
    public function testEnginePlans(string $engine): void
    {
        if ($engine!=='sqlite' && !getenv('FM_TEST_P2')) self::markTestSkipped('Requires disposable server fixtures.');
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $table = 'events_'.$suffix;
        try {
            $db->exec("CREATE TABLE $table(id INT PRIMARY KEY, amount INT)");
            $db->exec("INSERT INTO $table VALUES (1,42)");
            if ($engine==='mariadb') $db->exec("ALTER TABLE $table ADD SYSTEM VERSIONING");
            $profile['replicationStatus'] = true;
            $this->unpack();
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(5000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url.'?route=database');
            // Versioned tables are intentionally available through Health, outside the editable list.
            if ($engine!=='mariadb') $page->click("#dbTableList a[title=$table]");
            $page->click('#dbAdmin');
            $input = fn($label)=>$page->locator('#dbWorkPanel [aria-label="'.$label.'"]');
            if ($engine==='pgsql') {
                $page->click('#dbWorkNav [data-view=health]');
                $page->click('#dbWorkPanel summary:text-is("Plan a subscription")');
                foreach (['Subscription','Publication','Server-side libpq service','Existing slot'] as $name) $input($name)->fill('example');
                $page->click('#dbWorkPanel button:text-is("Review SQL")');
                $page->waitForSelector('#dbWorkPanel pre:has-text("enabled=false")');
            } elseif ($engine==='mariadb') {
                $page->click('#dbWorkNav [data-view=health]');
                $input('System-versioned table')->selectOption(['label'=>$table]);
                $input('History by')->selectOption('all');
                $page->click('#dbWorkPanel button:text-is("Read snapshot")');
                $page->waitForSelector('#dbWorkPanel p:has-text("Timestamp period")');
            } else {
                $page->click('#dbWorkNav [data-view=plans]');
                $input('Source table')->selectOption($table);
                $input('Operation')->selectOption($engine==='sqlite'?'constraint':'partition');
                if ($engine==='sqlite') {
                    $input('Constraint name')->fill('pair_unique');
                    $input('New SQLite copy path')->fill('checked.sqlite');
                    $input('I verified a recovery copy')->check();
                } else {
                    $input('Partition operation')->selectOption('range');
                    $input('Upper bounds · comma-separated')->fill('5,20');
                }
                $page->click('#dbWorkPanel button:text-is("Review plan")');
                $page->waitForSelector('#dbWorkPanel pre:has-text("'.($engine==='sqlite'?'UNIQUE':'MAXVALUE').'")');
            }
            foreach ([360,768,1280] as $width) {
                $page->setViewportSize($width,780);
                self::assertTrue($page->evaluate('() => [...document.querySelectorAll("#dbWorkbench, #dbWorkbench .databaseDrawerBody")].every(n=>n.scrollWidth<=n.clientWidth+1)'),"Overflow at $width");
            }
            self::assertSame([],$page->pageErrors());
            self::assertSame(42,(int)$db->query("SELECT amount FROM $table")->fetchColumn());
            $browser->close();
        } finally {
            if (isset($driver)) $driver->close();
            $cleanup($table,'unused_'.$suffix);
        }
    }
}
