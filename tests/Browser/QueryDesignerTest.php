<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class QueryDesignerTest extends SiteTest
{
    public function testJoinPlannerResultExportAndHistory(): void
    {
        $db = new PDO('sqlite:' . $this->workspace . '/catalog.db');
        $db->exec("CREATE TABLE teams(id INTEGER PRIMARY KEY, name TEXT);
            CREATE TABLE people(id INTEGER PRIMARY KEY, name TEXT, team INTEGER REFERENCES teams(id), avatar BLOB);
            INSERT INTO teams VALUES(1,'Engineering');
            INSERT INTO people VALUES(1,'=SUM(1,2)',1,x'FF'),(2,'O''Brien',NULL,NULL)");
        $this->unpack();
        $site = $this->server(['FM_DATABASES'=>json_encode([['driver'=>'sqlite','name'=>'Catalog','path'=>'catalog.db']])]);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(6000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=database');
            $page->click('#dbTableList a[title=people]');
            $page->waitForSelector('#dbGrid .databaseCellValue:text-is("O\'Brien")');
            $page->click('#dbDesign');
            $page->locator('#dbJoin')->selectOption('teams');
            $page->waitForSelector('#dbDesignStatus:has-text("Matched by foreign key")');
            self::assertSame('team',$page->locator('#dbPairs select')->first()->inputValue());
            $page->click('#dbChooseNone');
            self::assertTrue($page->locator('#dbRunDesign')->isDisabled());
            $page->locator('#dbFindColumn')->fill('name');
            self::assertSame(2,$page->locator('#dbProjection label:visible')->count());
            $page->click('#dbProjection label:text-is("people.name")');
            $page->click('#dbProjection label:text-is("teams.name")');
            $page->click('#dbAddCondition');
            $page->locator('#dbPredicates select')->first()->selectOption('"people"."name"');
            $page->locator('#dbPredicates input')->fill("O'Brien");
            self::assertStringContainsString("'O''Brien'",$page->locator('#dbDesignSql')->textContent());
            $page->locator('#dbPredicates select')->last()->selectOption('IS NOT NULL');
            self::assertFalse($page->locator('#dbPredicates input')->isVisible());
            $page->click('#dbAddSort');
            $page->locator('#dbSorts select')->last()->selectOption('DESC');
            foreach ([320,768,1280] as $width) {
                $page->setViewportSize($width,780);
                self::assertTrue($page->evaluate(<<<'JS'
                    () => [...document.querySelectorAll('#dbDesigner, #dbDesigner .databaseDrawerBody')].every(node =>
                        node.scrollWidth <= node.clientWidth && node.getBoundingClientRect().right <= innerWidth)
                    JS), "Query builder fits at $width px");
            }
            $page->click('#dbExplainDesign');
            $page->waitForSelector('#dbPlanSteps details[open] dd');
            self::assertStringContainsString('SCAN',$page->locator('#dbPlanSteps')->textContent());
            $page->keyboard()->press('Escape');
            $page->click('#dbRunDesign');
            $page->waitForSelector('#dbQueryGrid .databaseCellValue:text-is("Engineering")');
            self::assertSame('NULL',$page->locator('#dbQueryGrid .databaseNull')->textContent());
            self::assertStringContainsString('LEFT JOIN "teams"',$page->locator('#dbSql')->inputValue());
            $page->evaluate(<<<'JS'
                () => {
                    window.downloads = {};
                    const createUrl = URL.createObjectURL;
                    const blobs = new Map();
                    URL.createObjectURL = blob => {
                        const url = createUrl(blob);
                        blobs.set(url, blob);
                        return url;
                    };
                    const download = HTMLAnchorElement.prototype.click;
                    HTMLAnchorElement.prototype.click = function () {
                        blobs.get(this.href).text().then(text => { window.downloads[this.download] = text; });
                        download.call(this);
                    };
                }
                JS);
            $page->click('#dbSaveCsv');
            $page->click('#dbSaveJson');
            $page->waitForFunction('() => Object.keys(window.downloads).length === 2');
            $files = $page->evaluate('window.downloads');
            self::assertStringContainsString("\"'=SUM(1,2)\"",$files['query-result.csv']);
            self::assertSame([['people.name'=>"O'Brien",'teams.name'=>null],['people.name'=>'=SUM(1,2)','teams.name'=>'Engineering']],
                json_decode($files['query-result.json'],true));
            $page->click('#dbExplore');
            $page->locator('#dbGroup')->selectOption('teams.name');
            $page->locator('#dbValueSearch')->fill('NULL');
            self::assertSame(1,$page->locator('#dbDistributionList button')->count());
            $page->click('#dbDistributionList button');
            self::assertSame(1,$page->locator('#dbQueryGrid tbody tr')->count());
            self::assertTrue($page->locator('#dbQueryGrid .databaseNull')->isVisible());
            $page->evaluate('window.downloads = {}');
            $page->click('#dbSaveJson');
            $page->waitForFunction('() => !!window.downloads["query-result.json"]');
            self::assertCount(1,json_decode($page->evaluate('window.downloads["query-result.json"]'),true));
            $page->click('#dbClearResultFilter');
            self::assertSame(2,$page->locator('#dbQueryGrid tbody tr')->count());
            $page->click('#dbDesign');
            $page->waitForSelector('#dbDesignCount:text-is("2 of 6")');
            $page->keyboard()->press('Escape');
            $page->click('#dbPlain');
            self::assertSame('', $page->locator('#dbSeconds')->inputValue());
            $page->locator('#dbSeconds')->selectOption('1800');
            $page->evaluate(<<<'JS'
                () => {
                    const send = window.fetch;
                    window.readBudgets = [];
                    window.fetch = (url, options) => {
                        const fields = options?.body;
                        if (fields?.get?.('sql') && ['query','exportData'].includes(fields.get('operation'))) {
                            window.readBudgets.push(fields.get('seconds'));
                        }
                        return send(url, options);
                    };
                }
                JS);
            $page->locator('#dbSql')->fill('SELECT avatar FROM people; SELECT name FROM teams;');
            $page->evaluate('document.querySelector("#dbSql").setSelectionRange(0,26)');
            $page->click('#dbRunSelection');
            $page->waitForSelector('#dbQueryStatus:has-text("Export unavailable")');
            self::assertFalse($page->locator('#dbExport')->isVisible());
            $page->click('#dbExportAll');
            $page->locator('#dbWorkPanel [aria-label="Export as"]')->selectOption('jsonl');
            $page->click('#dbWorkPanel button:text-is("Prepare file")');
            $page->waitForSelector('#dbWorkPanel button:text-is("Download JSONL")');
            $page->click('#dbWorkbench header [data-dismiss]');
            self::assertFalse($page->locator('#dbQueryResultTabs')->isVisible());
            $page->click('#dbConsoleLog tbody tr:first-child button');
            self::assertSame('SELECT avatar FROM people;',$page->locator('#dbSql')->inputValue());
            $page->click('#dbExplain');
            $page->waitForSelector('#dbPlanSteps details');
            self::assertSame(['1800','1800','1800'], $page->evaluate('window.readBudgets'));
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
