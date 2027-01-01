<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;
use Tests\DatabaseFixture;

require_once __DIR__ . '/../Support/DatabaseFixture.php';

final class DatabaseWorkbenchUiTest extends SiteTest
{
    use DatabaseFixture;

    public function testBatchedSchemaRequestBudget(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Requires SQLite.');
        $this->unpack();
        $profiles = [];
        foreach (['one','two'] as $name) {
            $profiles[] = ['name'=>$name,'driver'=>'sqlite','path'=>$name.'.sqlite'];
            $pdo = new PDO('sqlite:'.$this->workspace.'/'.$name.'.sqlite');
            $pdo->beginTransaction();
            for ($i=0; $i<100; ++$i) {
                $pdo->exec("CREATE TABLE sample_$i(id INTEGER PRIMARY KEY, grp INTEGER, title TEXT)");
            }
            $pdo->commit();
            unset($pdo);
        }
        $site = $this->server(['FM_DATABASES'=>json_encode($profiles)]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:20000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url.'?route=database');
            $page->locator('#dbConnectionPicker')->selectOption('env-0');
            $page->click('#dbAdmin');
            $page->click('#dbWorkNav [data-view=compare]');
            $page->locator('#dbWorkPanel [aria-label="Source connection"]')->selectOption('env-1');
            $page->waitForSelector('#dbWorkPanel button:text-is("Compare schemas"):enabled');
            $page->evaluate(<<<'JS'
                () => {
                    const original = window.fetch;
                    window.fetch = (url,options) => {
                        const op = options?.body?.get?.('operation');
                        if (op) window.calls[op] = (window.calls[op] || 0) + 1;
                        return original(url,options);
                    };
                    window.calls = {};
                }
                JS);
            for ($i=0; $i<(getenv('FM_BENCHMARK') ? 3 : 1); ++$i) {
                [$time,$calls] = $page->evaluate(<<<'JS'
                    async () => {
                        window.calls = {};
                        const start = performance.now();
                        const status = document.querySelector('#dbWorkStatus');
                        [...document.querySelectorAll('#dbWorkPanel button')].find(b=>b.textContent==='Compare schemas').click();
                        while (status.textContent.trim() !== '0 changed or missing tables · 0 SQL plans · Nothing applied') {
                            if (performance.now()-start>15000) throw Error(status.textContent);
                            await new Promise(requestAnimationFrame);
                        }
                        return [Math.round(performance.now()-start), window.calls];
                    }
                    JS);
                self::assertSame(10,$calls['compareMetadata']);
                self::assertSame(13,array_sum($calls));
                if (getenv('FM_BENCHMARK')) printf("Compare 100 tables, 13 requests in %d ms\n",$time);
            }
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    #[TestWith(['sqlite'])]
    #[TestWith(['pgsql'])]
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function testMonitoringMigrationAndDashboard(string $engine): void
    {
        [$db,$profile,$suffix,$cleanup] = $this->databaseFixture($engine);
        $source = "payments_$suffix";
        $target = "archive_$suffix";
        try {
            $db->exec("CREATE TABLE $source(id INT PRIMARY KEY, region VARCHAR(255), amount INT)");
            $db->exec("CREATE TABLE $target(id INT PRIMARY KEY, region VARCHAR(255))");
            $db->exec("INSERT INTO $source VALUES(1,'East',240),(2,'West',120),(3,'East',50),(4,'North',-40)");
            $view = "regions_$suffix";
            $db->exec("CREATE VIEW $view AS SELECT region FROM $source");
            $this->unpack();
            $profile['historyDays'] = 7;
            $profile['reportsRoot'] = $this->workspace;
            if ($engine==='pgsql' && getenv('FM_TEST_RECOVERY')) {
                $profile['dumpPath'] = getenv('FM_TEST_DUMP_PGSQL');
                $profile['recovery'] = ['user'=>'restore_user','password'=>'fixture-pass','port'=>(int)$profile['port']+10,
                    'trustedSource'=>true,'restorePath'=>dirname($profile['dumpPath']).'/pg_restore'];
            }
            $profile['allowAnalyze'] = true;
            $profile['manageAccess'] = getenv('FM_TEST_DATABASE_ADMIN')==='1';
            $profiles = [$profile];
            if ($engine==='sqlite') {
                $other = new PDO('sqlite:' . $this->workspace . '/source.db');
                $other->exec('CREATE TABLE invoices (id INT PRIMARY KEY, title TEXT)');
                $profiles[] = ['name'=>'Source','driver'=>'sqlite','path'=>'source.db'];
            }
            $site = $this->server(['FM_DATABASES'=>json_encode($profiles)]);
            $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(5000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=database');
            $fits = function () use ($page) {
                foreach ([320,768,1280] as $width) {
                    $page->setViewportSize($width,780);
                    self::assertTrue($page->evaluate(<<<'JS'
                        () => [...document.querySelectorAll('#dbWorkPanel svg')].every(node =>
                            node.clientWidth >= 240 && node.clientHeight >= 75)
                        JS), "Chart is readable at $width px");
                    self::assertTrue($page->evaluate(<<<'JS'
                        () => [...document.querySelectorAll('#dbWorkbench, #dbWorkbench .databaseDrawerBody, #dbWorkbench footer')].every(node =>
                            node.scrollWidth <= node.clientWidth && node.getBoundingClientRect().right <= innerWidth)
                        JS), "Workbench fits at $width px");
                }
            };
            if ($engine==='sqlite') $page->locator('#dbConnectionPicker')->selectOption('env-0');
            $page->click("#dbTableList a[title=$source]");
            $page->waitForSelector('#dbSqlEditor .ace_keyword');
            $page->click('#dbAdmin');
            $page->waitForSelector('#dbWorkStatus:has-text("Sampled")');
            $page->click('#dbWorkPanel button:text-is("Refresh now")');
            $page->waitForSelector('#dbWorkStatus:has-text("2 samples")');
            $fits();
            $page->click('#dbWorkPanel summary:has-text("Server history")');
            $page->waitForSelector('#dbWorkPanel td:text-is("activity")');
            $page->locator('#dbWorkPanel [aria-label="Failure count"]')->fill('2');
            $page->click('#dbWorkPanel button:text-is("Save alerts")');
            $page->waitForSelector('#dbWorkPanel :text-is("No active query alerts.")');
            $fits();
            $page->click('#dbWorkNav [data-view=recovery]');
            $page->waitForSelector('#dbWorkPanel summary:has-text("Backup coverage")');
            $fits();
            if (isset($profile['recovery'])) {
                $page->click('#dbWorkPanel button:text-is("Prepare new backup")');
                $page->waitForSelector('#dbWorkPanel pre:has-text("fmrecover")');
                $destination = $page->locator('#dbWorkPanel pre:has-text("fmrecover")')->textContent();
                $restore = $page->locator('#dbWorkPanel button:text-is("Restore and verify")');
                self::assertTrue($restore->isDisabled());
                $page->locator('#dbWorkPanel [aria-label="Type the new database name"]')->fill($destination);
                $fits();
                $restore->click();
                $page->waitForSelector('#dbWorkStatus:has-text("Verified on the isolated server")');
                self::assertSame(4,(int)$db->query("SELECT COUNT(*) FROM $source")->fetchColumn());
            }
            $page->click('#dbWorkNav [data-view=catalog]');
            $page->locator('#dbWorkPanel [aria-label="View"]')->selectOption($view);
            $page->click('#dbWorkPanel button:text-is("Browse view")');
            $page->waitForSelector('#dbWorkPanel td:text-is("North")');
            $page->locator('#dbWorkPanel [aria-label="Table or column"]')->fill($source.'.region');
            $page->click('#dbWorkPanel label:has-text("'.$source.'.region") input');
            $page->locator('#dbWorkPanel [aria-label="Value contains"]')->fill('East');
            $page->click('#dbWorkPanel button:text-is("Search selected")');
            $page->waitForSelector('#dbWorkPanel summary:has-text("2 matches")');
            $fits();
            $page->click('#dbWorkNav [data-view=health]');
            $page->waitForSelector('#dbWorkPanel td');
            $fits();
            $page->click('#dbWorkNav [data-view=plans]');
            $page->click('#dbWorkPanel button:text-is("Review plan")');
            $page->waitForSelector('#dbWorkPanel pre:has-text("VIEW")');
            $fits();
            $page->click('#dbWorkNav [data-view=access]');
            $page->waitForSelector('#dbWorkStatus:has-text("Connected as")');
            if ($engine==='sqlite') {
                self::assertStringContainsString('file permissions',$page->locator('#dbWorkPanel')->textContent());
            } elseif ($profile['manageAccess']) {
                $page->locator('#dbWorkPanel [aria-label="Action"]')->selectOption('createRole');
                $page->locator('#dbWorkPanel [aria-label="New account name"]')->fill("draft_$suffix");
                $page->click('#dbWorkPanel button:text-is("Review SQL")');
                $page->waitForSelector('#dbWorkPanel pre:has-text("CREATE ROLE")');
                $page->locator('#dbWorkPanel [aria-label="New account name"]')->fill('changed');
                self::assertFalse($page->locator('#dbWorkPanel button:text-is("Apply access change")')->isVisible());
            }
            $fits();
            $page->click('#dbWorkNav [data-view=compare]');
            $page->locator('#dbWorkPanel [aria-label="Source table"]')->selectOption($source);
            $page->locator('#dbWorkPanel [aria-label="Target table"]')->selectOption($target);
            $page->click('#dbWorkPanel button:text-is("Compare tables")');
            $page->click('#dbWorkPanel button:text-is("Generate migration")');
            $page->waitForSelector('#dbWorkPanel pre:has-text("ADD COLUMN")');
            self::assertStringContainsString($target,$page->locator('#dbWorkPanel pre:visible')->textContent());
            self::assertSame(2,$db->query("SELECT * FROM $target")->columnCount());
            $fits();
            if ($engine==='sqlite') {
                $page->locator('#dbWorkPanel [aria-label="Source connection"]')->selectOption('env-1');
                $page->click('#dbWorkPanel button:text-is("Inspect missing table")');
                $page->waitForSelector('#dbWorkStatus:has-text("Generated CREATE TABLE")');
                self::assertStringContainsString('CREATE TABLE "main"."invoices"',$page->locator('#dbWorkPanel > div > pre')->textContent());
                self::assertSame(0,$db->query("SELECT count(*) FROM sqlite_schema WHERE name='invoices'")->fetchColumn());
                $page->click('#dbWorkPanel button:text-is("Compare schemas")');
                $page->waitForSelector('#dbWorkStatus:has-text("Nothing applied")');
                $page->waitForSelector('#dbWorkPanel pre:has-text("CREATE TABLE")');
            }
            $page->keyboard()->press('Escape');
            $page->click('#dbRunQuery');
            $page->click('#dbChart');
            $page->locator('#dbWorkPanel [aria-label="Group by"]')->selectOption('region');
            $page->locator('#dbWorkPanel [aria-label="Calculation"]')->selectOption('sum');
            $page->locator('#dbWorkPanel [aria-label="Measure"]')->selectOption('amount');
            $page->click('#dbWorkPanel button:text-is("East · 290")');
            self::assertSame(2,$page->locator('#dbWorkPanel tbody tr')->count());
            $page->locator('#dbWorkPanel [aria-label="Chart"]')->selectOption('line');
            self::assertSame(3,$page->locator('#dbWorkPanel svg circle')->count());
            $fits();
            $page->locator('#dbWorkPanel [aria-label="Calculate over"]')->selectOption('all');
            $page->waitForSelector('#dbWorkPanel summary:has-text("Exact database values")');
            $page->click('#dbWorkPanel summary:has-text("Export all query pages")');
            $page->click('#dbWorkPanel button:text-is("Prepare file")');
            $page->waitForSelector('#dbWorkPanel button:text-is("Download CSV")');
            $fits();
            $page->click('#dbWorkPanel button:text-is("Save to dashboard")');
            $page->locator('#dbWorkPanel [aria-label="Query name"]')->fill('Regional revenue');
            $page->locator('#dbWorkPanel [aria-label="Background schedule"]')->selectOption('60');
            $page->click('#dbWorkPanel button:text-is("Save query")');
            $page->click('#dbWorkPanel button:text-is("View dashboard")');
            $page->waitForSelector('#dbWorkPanel button:text-is("East · 290")');
            $db->exec("UPDATE $source SET amount=60 WHERE id=3");
            $page->click('#dbWorkPanel button:text-is("Refresh cards")');
            $page->waitForSelector('#dbWorkPanel button:text-is("East · 300")');
            $page->click('#dbWorkPanel button:text-is("Edit chart & query")');
            $page->locator('#dbWorkPanel [aria-label="Background schedule"]')->selectOption('0');
            $page->locator('#dbWorkPanel [aria-label="SQL"]')->fill("SELECT region, amount FROM $source WHERE id>=:minimum LIMIT 1");
            $page->locator('#dbWorkPanel [aria-label="Background schedule"]')->selectOption('60');
            $page->locator('#dbWorkPanel [aria-label="Schedule :minimum"]')->fill('1');
            $fits();
            $page->click('#dbWorkPanel button:text-is("Update query")');
            $page->click('#dbWorkPanel button:text-is("View dashboard")');
            $page->locator('#dbWorkPanel [aria-label=":minimum"]')->fill('2');
            $page->click('#dbWorkPanel button:text-is("Refresh cards")');
            $page->waitForSelector('#dbWorkPanel button:text-is("East · 60")');
            $page->locator('#dbWorkPanel [aria-label="Auto refresh"]')->selectOption('60');
            $fits();
            $page->click('#dbWorkNav [data-view=library]');
            $page->click('#dbWorkPanel button:text-is("Open in editor")');
            self::assertStringContainsString($source,$page->locator('#dbSql')->inputValue());
            $page->evaluate("() => ace.edit('dbSqlEditor').setValue('SELECT id FROM $source WHERE id >= :min ORDER BY id LIMIT 2',-1)");
            $page->click('#dbRunQuery');
            $page->locator('#dbBindings input')->fill('1');
            $page->click('#dbSubmitParameters');
            $page->click('#dbPageNext');
            $page->waitForSelector('#dbQueryGrid .databaseCellValue:text-is("4")');
            $page->click('#dbPageBack');
            $page->waitForSelector('#dbQueryGrid .databaseCellValue:text-is("1")');
            $page->click('#dbDesign');
            $page->locator('#dbFrom')->selectOption($source);
            $page->click('#dbReport summary');
            $page->locator('#dbMetric')->selectOption('SUM');
            $page->locator('#dbMeasure')->selectOption($page->evaluate("() => Array.from(document.querySelector('#dbMeasure').options).find(o=>o.text==='amount').value"));
            $page->click('#dbGrandTotal');
            $page->waitForSelector('#dbDesignSql:has-text("SUM(")');
            $page->click('#dbRunDesign');
            $page->waitForSelector('#dbQueryGrid .databaseCellValue:text-is("380")');
            $page->click('#dbExplain');
            $page->click('#dbPlan button:text-is("Set baseline")');
            $page->click('#dbPlan button:text-is("Execute SELECT and measure")');
            $page->waitForSelector('#dbPlan button:text-is("Show estimate")');
            self::assertGreaterThanOrEqual(4,$page->locator('#dbPlanComparison meter')->count());
            $page->click('#dbPlan footer [data-dismiss]');
            $page->click('#dbSchemaToggle');
            $page->waitForSelector('#dbDiagramCanvas .databaseDiagramEntityTitle');
            $page->click('#dbModelEdit');
            $page->locator('#dbModel [aria-label="Draft table"]')->fill('draft_child');
            $page->click('#dbModel button:text-is("Add field")');
            $page->locator('#dbModel [aria-label="Column name"]')->fill('payment_id');
            $page->locator('#dbModel [aria-label="References"]')->last()->selectOption($source);
            $page->click('#dbModel button:text-is("Show in diagram")');
            $page->click('#dbDiagramCanvas [aria-label="Edit draft draft_child"]');
            self::assertStringContainsString('FOREIGN KEY',$page->locator('#dbModel pre')->textContent());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally {
            if (isset($driver)) $driver->close();
            if (isset($view)) $db->exec("DROP VIEW IF EXISTS $view");
            $cleanup($target,$source);
        }
    }
}
