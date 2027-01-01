<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;
use Tests\DatabaseFixture;

require_once __DIR__ . '/../Support/DatabaseFixture.php';

final class DatabaseToolsUiTest extends SiteTest
{
    use DatabaseFixture;

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testEditorDesignerAndReviewedTransfers(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $parent = "teams_$suffix";
        $child = "invoices_$suffix";
        $quote = in_array($engine,['sqlite','pgsql'],true) ? '"' : '`';
        try {
            $db->exec("CREATE TABLE $parent(id INT PRIMARY KEY, name VARCHAR(120))");
            $db->exec("INSERT INTO $parent VALUES(1,'Engineering')");
            $this->unpack();
            $site = $this->server(['FM_DATABASES'=>json_encode([$profile])]);
            $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
            $downloads = $this->home . '/downloads';
            mkdir($downloads,0700);
            $browser = $driver->chromium()->withDownloadsPath($downloads)->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(6000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=database');
            $fits = function () use ($page) {
                foreach ([320,768,1280] as $width) {
                    $page->setViewportSize($width,780);
                    self::assertTrue($page->evaluate(<<<'JS'
                        () => [...document.querySelectorAll('#dbTools, #dbTools .databaseDrawerBody, #dbTools footer')].every(node =>
                            node.scrollWidth <= node.clientWidth && node.getBoundingClientRect().right <= innerWidth)
                        JS), "Tools fit at $width px");
                }
            };
            $page->click("#dbTableList a[title=$parent]");
            $page->waitForSelector('#dbSqlEditor .ace_keyword');
            $page->evaluate(<<<JS
                () => {
                    const editor = ace.edit('dbSqlEditor');
                    editor.setValue("select name from $parent where name = 'from   here';", -1);
                }
                JS);
            $page->click('#dbFormat');
            self::assertSame("SELECT name\nFROM $parent\nWHERE name = 'from   here';",$page->locator('#dbSql')->inputValue());
            $page->evaluate(<<<JS
                () => {
                    const editor = ace.edit('dbSqlEditor');
                    editor.setValue('SELECT $parent.na FROM $parent', -1);
                    editor.moveCursorTo(0,'SELECT $parent.na'.length);
                }
                JS);
            $page->click('#dbSuggest');
            $page->waitForSelector('.ace_autocomplete:has-text("name")');
            $page->keyboard()->press('Enter');
            self::assertSame("SELECT $parent.{$quote}name{$quote} FROM $parent",$page->locator('#dbSql')->inputValue());
            $page->keyboard()->press('Control+Enter');
            $page->waitForSelector('#dbQueryGrid .databaseCellValue:text-is("Engineering")');
            $page->click('#dbCreate');
            $page->locator('#dbDefinitionName')->fill('orders');
            $page->click('#dbAddColumn');
            $page->locator('#dbDefinitionColumns fieldset')->last()->locator('input')->first()->fill('team');
            $page->locator('#dbDefinitionColumns fieldset')->last()->locator('select')->first()->selectOption('INT');
            $page->click('#dbAddForeign');
            $page->locator('#dbConstraints input')->first()->fill("fk_$suffix");
            $page->locator('#dbConstraints select')->first()->selectOption($parent);
            $page->locator('#dbConstraints [data-local]')->selectOption('team');
            $page->waitForSelector('#dbConstraints [data-remote] option[value=id]', ['state'=>'attached']);
            $fits();
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolPreview:has-text("FOREIGN KEY")');
            $page->locator('#dbDefinitionName')->fill($child);
            self::assertFalse($page->locator('#dbToolApply')->isVisible());
            $page->click('#dbToolReviewButton');
            $page->click('#dbToolApply');
            $page->waitForSelector("#dbTableList a[title=$child]");
            $page->click('#dbTransfer');
            $page->locator('#dbTransferMode')->selectOption('import');
            $page->locator('#dbTransferTable')->selectOption($child);
            $page->evaluate(<<<'JS'
                () => {
                    const input = document.querySelector('#dbTransferFile');
                    const transfer = new DataTransfer();
                    transfer.items.add(new File(['team\n1\n1\n'],'teams.csv',{type:'text/csv'}));
                    input.files = transfer.files;
                    input.dispatchEvent(new Event('input',{bubbles:true}));
                }
                JS);
            // Pause after a successful chunk, before review. A different file of equal length must fail verification.
            $page->evaluate(<<<'JS'
                () => {
                    const original = window.fetch;
                    window.fetch = async (...args)=>{
                        const result = await original(...args);
                        if (args[1]?.body?.get?.('operation')==='uploadChunk') {
                            window.fetch = original;
                            document.querySelector('#dbStopUpload').click();
                        }
                        return result;
                    };
                }
                JS);
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolReviewButton:text-is("Resume upload")');
            $fits();
            $original = $this->home.'/original.csv';
            $different = $this->home.'/other.csv';
            file_put_contents($original,"team\n1\n1\n");
            file_put_contents($different,"team\n2\n2\n");
            $page->locator('#dbTransferFile')->setInputFiles($different);
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolsStatus:has-text("File contents differ")');
            $page->locator('#dbTransferFile')->setInputFiles($original);
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolApply:text-is("Append rows")');
            self::assertSame(0,$db->query("SELECT count(*) FROM $child")->fetchColumn());
            $fits();
            $page->click('#dbToolApply');
            $page->waitForSelector('#dbGrid tbody tr:nth-child(2)');
            self::assertSame(2,$db->query("SELECT count(*) FROM $child")->fetchColumn());
            $page->click('#dbTransfer');
            $page->locator('#dbTransferMode')->selectOption('backup');
            $page->locator('#dbBackupFilter')->fill($suffix);
            $page->click('#dbBackupAll');
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolApply:text-is("Download")');
            self::assertStringContainsString('3 rows',$page->locator('#dbToolsStatus')->textContent());
            $fits();
            $page->click('#dbToolApply');
            $until = microtime(true)+5;
            do {
                usleep(50000);
                $files = glob($downloads . '/*');
            } while ((!$files || !str_contains(file_get_contents($files[0]),'"sha256"')) && microtime(true)<$until);
            self::assertCount(1,$files);
            self::assertStringContainsString('"sha256"',file_get_contents($files[0]));
            $page->locator('#dbTransferMode')->selectOption('restore');
            $page->locator('#dbTransferFile')->setInputFiles($files[0]);
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolsStatus:has-text("empty destination")');
            self::assertFalse($page->locator('#dbToolApply')->isVisible());
            $db->exec("DELETE FROM $child");
            $db->exec("DELETE FROM $parent");
            $page->click('#dbToolReviewButton');
            $page->waitForSelector('#dbToolApply:text-is("Restore rows")');
            $page->click('#dbToolApply');
            $page->waitForSelector('#dbTools',['state'=>'hidden']);
            self::assertSame(2,$db->query("SELECT count(*) FROM $child")->fetchColumn());
            self::assertSame('Engineering',$db->query("SELECT name FROM $parent")->fetchColumn());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            if (isset($driver)) $driver->close();
            $cleanup($child,$parent);
        }
    }
}
