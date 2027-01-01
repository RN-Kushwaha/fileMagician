<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class DatabaseRecoveryUiTest extends SiteTest
{
    public function testReviewedRestoreIntoSeparateSQLiteFile(): void
    {
        if (!in_array('sqlite',PDO::getAvailableDrivers(),true)) self::markTestSkipped('Requires SQLite.');
        $source = new PDO('sqlite:'.$this->workspace.'/original.db');
        $source->exec("CREATE TABLE notes(id INTEGER PRIMARY KEY, body TEXT);
            INSERT INTO notes VALUES(7,'keep this value')");
        $this->unpack();
        $site = $this->server(['FM_DATABASES'=>json_encode([['name'=>'Original','driver'=>'sqlite','path'=>'original.db']])]);
        $site->login($this->password);
        $post = fn($operation,$args)=>$site->request('?route=databaseApi',compact('operation')+['connection'=>'env-0']+$args);
        $backup = json_decode($post('exportData',['format'=>'fmbackup','tables'=>'["notes"]']),true);
        $file = $this->home.'/restore.fmbackup';
        file_put_contents($file,$post('downloadData',['transfer'=>$backup['transfer']]));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(5000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url.'?route=database');
            $page->waitForSelector('#dbTableList a[title=notes]');
            if (class_exists(SQLite3::class)) {
                $snapshot = json_decode($post('exportData',['format'=>'native']),true);
                $sqlite = $this->home.'/snapshot.sqlite';
                file_put_contents($sqlite,$post('downloadData',['transfer'=>$snapshot['transfer']]));
                $page->click('#dbAdmin');
                $page->click('#dbWorkNav [data-view=recovery]');
                $page->click('#dbWorkPanel button:text-is("Restore to new file")');
                self::assertSame('snapshot',$page->locator('#dbTransferMode')->inputValue());
                $page->waitForSelector('#dbToolsSource:has-text("Original")');
                $page->locator('#dbSnapshotPath')->fill('separate.sqlite');
                $page->locator('#dbTransferFile')->setInputFiles($sqlite);
                $page->click('#dbToolReviewButton');
                $page->waitForSelector('#dbToolSummary:has-text("Integrity and references verified")');
                $page->click('#dbToolApply');
                $page->waitForSelector('body:not(:has(#dbTools[open]))');
                self::assertSame($snapshot['sha256'],hash_file('sha256',$this->workspace.'/separate.sqlite'));
            }
            $page->click('#dbAddConnection');
            $page->locator('#dbDriver')->selectOption('sqlite');
            $page->locator('#dbConnectionForm [name=name]')->fill('Recovery');
            $page->locator('#dbConnectionForm [name=path]')->fill('recovered.db');
            $page->click('#dbNewSqlite summary');
            $page->click('#dbInitializeSqlite');
            $page->waitForSelector('#dbConnectionStatus:has-text("Empty database created")');
            $page->click('#dbConnectionForm [value=save]');
            $page->click('#dbTransfer');
            $page->waitForSelector('#dbToolsSource:has-text("Recovery")');
            self::assertSame('fresh',$page->locator('#dbTransferMode')->inputValue());
            self::assertStringContainsString('rows and column collations',$page->locator('#dbTransferHelp')->textContent());
            $page->locator('#dbTransferFile')->setInputFiles($file);
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolApply:text-is("Create and verify")');
            $copy = new PDO('sqlite:'.$this->workspace.'/recovered.db');
            self::assertSame(0,(int)$copy->query("SELECT count(*) FROM sqlite_schema")->fetchColumn());
            self::assertStringContainsString('CREATE TABLE',$page->locator('#dbToolPreview')->textContent());
            foreach ([320,768,1280] as $width) {
                $page->setViewportSize($width,780);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => [...document.querySelectorAll('#dbTools, #dbTools .databaseDrawerBody, #dbTools footer')].every(node =>
                        node.scrollWidth <= node.clientWidth && node.getBoundingClientRect().right <= innerWidth)
                    JS));
            }
            $page->click('#dbToolApply');
            $page->waitForSelector('#dbTableList a[title=notes]');
            $page->click('#dbTableList a[title=notes]');
            $page->click('#dbInsertRow');
            $page->locator('#dbRowDialog textarea')->last()->fill('{"type":"Point","coordinates":[-73,45]}');
            $page->click('#dbRowDialog button:text-is("Preview GeoJSON")');
            $page->waitForSelector('#dbRowDialog canvas[role=img]');
            $page->click('#dbCancelRow');
            foreach ([$source,$copy] as $db) self::assertSame('keep this value',$db->query('SELECT body FROM notes WHERE id=7')->fetchColumn());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
