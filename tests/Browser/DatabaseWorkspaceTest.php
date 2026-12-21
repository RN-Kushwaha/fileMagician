<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class DatabaseWorkspaceTest extends SiteTest
{
    public function testDatabaseControlsAndExplorerState(): void
    {
        $app = $this->unpack('manager/');
        file_put_contents($this->workspace . '/scratch/notes.txt', 'original');
        file_put_contents($this->workspace . '/scratch/other.txt', 'other');
        $site = $this->server(['FM_TEST_ROOT'=>$app, 'FM_TEST_PREFIX'=>'/manager'], prefix:'manager/',
            router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:8000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->setDefaultTimeout(5000);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->locator('#fileLists .itemName[title="scratch"]')->dblclick();
            $page->locator('#fileLists .itemName[title="other.txt"]')->dblclick();
            $page->waitForSelector('.tab.active .open[title="scratch/other.txt"]');
            $page->click('#folderName [data-directory="scratch"]');
            $page->locator('#fileLists .itemName[title="notes.txt"]')->dblclick();
            $page->waitForSelector('.tab.active .open[title="scratch/notes.txt"]');
            $page->evaluate("ace.edit(document.querySelector('.editor:not([hidden])')).setValue('unsaved notes')");
            $page->context()->addInitScript(<<<'JS'
                const fetchOriginal = window.fetch.bind(window);
                window.databaseRequests = [];
                window.fetch = async (url, options) => {
                    if (!new URL(url, location.href).pathname.endsWith('/api/database')) return fetchOriginal(url, options);
                    const fields = Object.fromEntries(options.body);
                    databaseRequests.push(fields);
                    const savedConnection = JSON.parse(window.sessionStorage.getItem('fixtureDatabase'));
                    if (fields.operation === 'connections') {
                        const connections = savedConnection ? [savedConnection] : [];
                        if (window.sessionStorage.getItem('fixtureOtherDatabase')) {
                            connections.push({id:'env-1', name:'Reporting', schema:'reports'});
                        }
                        return Response.json({connections});
                    }
                    if (fields.operation === 'test' || fields.operation === 'testSaved') return Response.json({tested:true});
                    if (fields.operation === 'connection') return Response.json({connection:{id:'saved-test', name:'Local database',
                        schema:'demo', host:'localhost', port:3306, user:'reader', revision:'initial'}});
                    if (fields.operation === 'delete') {
                        window.sessionStorage.removeItem('fixtureDatabase');
                        return Response.json({deleted:true});
                    }
                    if (fields.operation === 'save' || fields.operation === 'update') {
                        const connection = {id:'saved-test', name:fields.name, schema:fields.schema};
                        window.sessionStorage.setItem('fixtureDatabase', JSON.stringify(connection));
                        return Response.json({connection});
                    }
                    if (fields.operation === 'schema') return Response.json({schema:'demo', truncated:false,
                        tables:[
                            {name:'records', columns:[{name:'id', type:'int', primary:true, nullable:false}]},
                            {name:'archive', columns:[{name:'record_id', type:'int', primary:false, nullable:true}]}
                        ],
                        relationships:[{name:'archive_record', from:'archive', to:'records', columns:[['record_id', 'id']]}]});
                    if (fields.operation === 'structure') return Response.json({schema:'demo', table:fields.table,
                        columns:[{name:'Name', label:'varchar(30)', nullable:true, default:'Example', comment:'A fixture label', extra:'', key:'UNI'}],
                        indexes:[{name:'name_unique', type:'BTREE', unique:true, columns:[{name:'Name'}]}],
                        foreignKeys:[{name:'archive_record', schema:'demo', table:'archive', columns:[['Name','record_id']]}],
                        ddl:'CREATE TABLE records (Name varchar(30))', revision:'fixture-schema', columnTypes:['TEXT']});
                    if (fields.operation === 'schemaPreview') return Response.json({sql:'ALTER TABLE demo.records ADD COLUMN notes TEXT NULL;', token:'fixture-preview'});
                    if (fields.operation === 'schemaApply') return Response.json({applied:true});
                    if (fields.operation === 'tables') {
                        return Response.json({tables:fields.connection === 'env-1' ? ['invoices'] : ['records', 'archive']});
                    }
                    if (fields.operation === 'rowForm') {
                        if (fields.id === 'missing') return Response.json({error:'This row is no longer available.'}, {status:404});
                        return Response.json({revision:fields.action === 'insert' ? null : 'fixture-version',
                            columns:[{name:'Name', type:'varchar', label:'varchar(30)', nullable:true, hasDefault:true,
                                value:fields.action === 'insert' ? null : 'First page'}]});
                    }
                    if (fields.operation === 'rowWrite') return Response.json({saved:true});
                    if (fields.operation === 'query') {
                        const archive = fields.sql.includes('archive');
                        if (archive) await new Promise(resolve => setTimeout(resolve, 250));
                        return Response.json({columns:[{name:'Name', label:'varchar(30)', sortable:false}],
                            rows:[[archive ? 'Archive query' : 'Query result']], hasMore:false});
                    }
                    if (fields.table === 'records' && !sessionStorage.getItem('fixtureRowsOpened')) {
                        sessionStorage.setItem('fixtureRowsOpened', '1');
                        return Response.json({error:'The table disappeared. Refresh the database sidebar.'}, {status:404});
                    }
                    const page = Number(fields.page);
                    const value = fields.table === 'archive' ? 'Archived row' :
                        JSON.parse(fields.filters).length ? 'Filtered' : page === 2 ? 'Second page' : 'First page';
                    return Response.json({columns:[{name:'Name', label:'varchar(30)', nullable:true, key:'', sortable:true, operators:['equals','contains']}],
                        rows:[[value]], rowIds:[page === 1 ? '23' : '24'], insertable:true,
                        page, offset:(page - 1) * 25, hasNext:page === 1, limitReached:false});
                };
                JS);
            $url = $page->url();
            $database = $page->waitForPopup(fn() => $page->click('#sidebarDatabase'));
            $database->setDefaultTimeout(5000);
            $database->waitForSelector('body[data-page=database]');
            self::assertSame($site->url . 'database', $database->url());
            $database->locator('#profileButton')->hover();
            self::assertSame(0, $database->locator('#profileMenu:popover-open')->count());
            $database->locator('#profileButton')->press('Enter');
            $database->waitForSelector('#profileMenu:popover-open');
            self::assertSame('modeSwitch', $database->evaluate('document.activeElement.id'));
            $database->keyboard()->press('Escape');
            self::assertSame('profileButton', $database->evaluate('document.activeElement.id'));
            $database->waitForSelector('#databaseConnectionsStatus:text-is("Add a MySQL or MariaDB connection to get started.")');
            self::assertSame(1, $database->locator('#databaseSidebar #databaseAddConnection')->count());
            self::assertSame(0, $database->locator('main #databaseAddConnection, main #databaseHome')->count());
            $database->click('#databaseAddConnection');
            self::assertSame($site->url . 'database?action=add-connection', $database->url());
            self::assertSame([28, 28, 28], $database->evaluate(<<<'JS'
                ['#databaseAddConnection', '[data-close-connection]', '#databaseConnectionForm [value=save]']
                    .map(selector => document.querySelector(selector).getBoundingClientRect().height)
                JS));
            $urlInput = $database->locator('#databaseConnectionUrl');
            $urlInput->fill('mysql://reader@localhost/demo?ssl-mode=REQUIRED');
            $database->click('#databaseImportUrl');
            $database->waitForSelector('#databaseConnectionUrl[aria-invalid=true]');
            $urlInput->fill('mysql://read%65r:fixture%40pass%3A%2F@localhost:3307/d%65mo');
            $database->click('#databaseImportUrl');
            self::assertSame(['demo', 'reader', 'fixture@pass:/', '3307', ''], $database->evaluate(<<<'JS'
                [...['name','user','password','port'].map(name => document.querySelector('#databaseConnectionForm').elements.namedItem(name).value),
                    document.querySelector('#databaseConnectionUrl').value]
                JS));
            $database->locator('#databaseConnectionForm [name=name]')->fill('Local database');
            $urlInput->fill('mariadb://reader@localhost/demo');
            $urlInput->press('Enter');
            $database->click('#databaseConnectionForm [value=test]');
            $database->waitForSelector('#databaseConnectionStatus:text-is("Connection successful. The database is accessible.")');
            self::assertSame(['operation'=>'test', 'name'=>'Local database', 'schema'=>'demo', 'host'=>'localhost',
                'port'=>'3306', 'user'=>'reader', 'password'=>''], $database->evaluate('databaseRequests.at(-1)'));
            $database->click('#databaseConnectionForm [value=save]');
            $database->waitForSelector('#databaseConnectionPicker option:checked:text-is("demo · Local database")', ['state'=>'attached']);
            self::assertSame(0, $database->locator('#databaseSidebar h2')->count());
            self::assertTrue($database->evaluate('() => {
                const bar = document.querySelector("#databaseConnectionBar");
                const bounds = bar.getBoundingClientRect();
                const controls = bar.querySelectorAll("select, button");
                return controls.length === 4 && bounds.height <= 36 && [...controls].every(control => {
                    const rect = control.getBoundingClientRect();
                    return rect.top >= bounds.top && rect.bottom <= bounds.bottom && rect.width > 0;
                });
            }'));
            self::assertSame('', $database->evaluate('databaseRequests.findLast(request => request.operation === "save").password'));
            self::assertSame('', $database->evaluate('document.querySelector("#databaseConnectionForm [name=password]").value'));
            $database->locator('#databaseFindTable')->fill('unmatched');
            $database->waitForSelector('#databaseConnectionsStatus:text-is("No matching tables.")');
            self::assertSame('0 / 2', $database->locator('#databaseTableCount')->textContent());
            $database->locator('#databaseFindTable')->fill('');
            $database->click('#databaseConnectionMenuButton');
            $database->click('#databasePinConnection');
            self::assertSame('true', $database->locator('#databasePinConnection')->getAttribute('aria-pressed'));
            $database->locator('#databasePinConnection')->press('Escape');
            self::assertSame('2', $database->locator('#databaseTableCount')->textContent());
            $database->click('#databaseTableList a[title=records]');
            $database->waitForSelector('#databaseStatus:text-is("The table disappeared. Refresh the database sidebar.")');
            $recordsUrl = $site->url . 'database?db=demo&table=records';
            self::assertSame($recordsUrl, $database->url());
            self::assertSame($recordsUrl, $database->locator('#databaseTableList a[title=records]')->evaluate('link => link.href'));
            $database->click('#databaseSidebar #databaseRefreshConnections');
            $database->waitForFunction('() => databaseRequests.filter(request => request.operation === "tables").length >= 2');
            $database->click('#databaseRetryRows');
            $database->waitForSelector('#databaseGrid td:text-is("First page")');
            self::assertSame(5, $database->locator('.databaseWorkbenchBar :is(#databaseTabs,#databaseRowsMode,#databaseColumnsMode,#databaseSchemaToggle,#databaseQueryToggle)')->count());
            self::assertSame(3, $database->locator('.topbar :is(#databaseTabs,#databaseRunQuery,#databaseConsoleToggle)')->count());
            self::assertTrue($database->evaluate('() => {
                const bar = document.querySelector(".databaseWorkbenchBar").getBoundingClientRect();
                return bar.height <= 38 && [...document.querySelectorAll(
                    "#databaseTabs, #databaseRowsMode, #databaseColumnsMode, #databaseSchemaToggle, #databaseQueryToggle"
                )].every(control => {
                    const bounds = control.getBoundingClientRect();
                    return bounds.top >= bar.top && bounds.bottom <= bar.bottom && bounds.height > 0;
                });
            }'));
            $database->click('#databaseSchemaToggle');
            $database->waitForSelector('#databaseDiagramCanvas .databaseDiagramEntityTitle:text-is("records")');
            self::assertSame($site->url . 'database?db=demo&view=schema', $database->url());
            $database->goBack();
            $database->waitForSelector('#databaseGrid td:text-is("First page")');
            self::assertSame($recordsUrl, $database->url());
            $database->goForward();
            $database->waitForSelector('#databaseDiagramCanvas .databaseDiagramEntityTitle:text-is("records")');
            $database->click('#databaseDiagramCanvas [aria-label="Inspect records"]');
            $database->waitForSelector('#databaseDiagramBody #databaseInspector li:has-text("name_unique")');
            self::assertSame($site->url . 'database?db=demo&view=schema&entity=records', $database->url());
            self::assertTrue($database->locator('#databaseDiagramCanvas [data-table=records][data-inspected]')->isVisible());
            $database->goBack();
            self::assertFalse($database->locator('#databaseInspector')->isVisible());
            self::assertSame(1, $database->locator('#databaseDiagramCanvas .databaseDiagramLink')->count());
            $database->click('#databaseDiagramRelationships summary');
            $database->waitForSelector('#databaseDiagramKeyList li:has-text("archive_record")');
            $database->click('#databaseDiagramZoomIn');
            self::assertSame('120%', $database->locator('#databaseDiagramScale')->textContent());
            $database->locator('#databaseDiagramSearch')->fill('record_id');
            self::assertSame(1, $database->locator('#databaseDiagramCanvas .databaseDiagramEntity')->count());
            $database->locator('#databaseDiagramSearch')->fill('');
            $database->click('#databaseDiagramCanvas .databaseDiagramEntityTitle:text-is("records")');
            $database->waitForSelector('#databaseGrid td:text-is("First page")');
            $database->click('#databaseTabs button[title="Close demo ER"]');
            $database->locator('#databaseFindTable')->fill('records');
            self::assertFalse($database->locator('#databaseTableList a[title=archive]')->isVisible());
            $database->locator('#databaseFindTable')->fill('');
            $database->locator('#databaseFindRow')->fill('unmatched');
            $database->waitForSelector('#databaseRowCount:text-is("0 of 1 rows on this page")');
            self::assertFalse($database->locator('#databaseGrid tbody tr')->isVisible());
            $database->locator('#databaseFindRow')->fill('');
            $database->click('#databaseColumnsMode');
            $database->waitForSelector('#databaseStructure td:text-is("varchar(30)")');
            self::assertSame($recordsUrl . '&view=columns', $database->url());
            $database->waitForSelector('#databaseStructure td:text-is("Yes")');
            $database->waitForSelector('#databaseStructure td:text-is("Example")');
            $database->waitForSelector('#databaseInspector dd:text-is("A fixture label")');
            $database->waitForSelector('#databaseInspector pre:has-text("CREATE TABLE records")');
            self::assertTrue($database->evaluate('() =>
                document.querySelector("#databaseStructureColumns").getBoundingClientRect().right <=
                document.querySelector("#databaseInspector").getBoundingClientRect().left
            '));
            $database->click('#databaseSchemaEditor summary');
            $database->locator('#databaseSchemaName')->fill('notes');
            $database->click('#databaseStageChange');
            $database->locator('#databaseSchemaKind')->selectOption('addIndex');
            $database->locator('#databaseSchemaName')->fill('ix_name');
            $database->locator('#databaseIndexColumn')->selectOption('Name');
            $database->click('#databaseAddIndexColumn');
            $database->click('#databaseStageChange');
            self::assertFalse($database->locator('#databaseApplySchema')->isVisible());
            $database->click('#databaseReviewSchema');
            $database->waitForSelector('#databaseSchemaSql:has-text("ALTER TABLE")');
            self::assertSame([['kind'=>'addColumn','name'=>'notes','type'=>'TEXT'],
                ['kind'=>'addIndex','name'=>'ix_name','type'=>'index','columns'=>['Name']]],
                $database->evaluate('JSON.parse(databaseRequests.findLast(request => request.operation === "schemaPreview").changes)'));
            $database->click('#databaseSchemaChanges button[aria-label="Remove change 2"]');
            self::assertFalse($database->locator('#databaseApplySchema')->isVisible());
            $database->click('#databaseReviewSchema');
            $database->click('#databaseApplySchema');
            $database->waitForSelector('#toastStatus :text("Schema changes applied.")');
            self::assertSame('fixture-preview', $database->evaluate('databaseRequests.findLast(request => request.operation === "schemaApply").preview'));
            $database->click('.toast:has-text("Schema changes applied.") .dismissToast');
            $database->click('#databaseRowsMode');
            $database->waitForSelector('#databaseGrid td:text-is("First page")');
            self::assertTrue($database->locator('#databaseConsoleToggle')->isVisible());
            self::assertFalse($database->locator('#databaseConsole')->isVisible());
            self::assertFalse($database->locator('#databaseConsoleBody')->isVisible());
            self::assertFalse($database->locator('#databaseRetryRows')->isVisible());
            $database->click('#databaseGrid thead th button');
            $database->waitForSelector('#databaseGrid th[aria-sort=ascending]');
            self::assertSame('Name', $database->evaluate('databaseRequests.at(-1).sort'));
            $database->locator('.databaseColumnGrip')->press('ArrowRight');
            self::assertSame('176px', $database->evaluate('document.querySelector("#databaseGrid col:nth-child(2)").style.width'));
            $database->click('#databaseNext');
            $database->waitForSelector('#databaseGrid td:text-is("Second page")');
            self::assertSame($recordsUrl . '&page=2&sort=Name', $database->url());
            self::assertSame('176px', $database->evaluate('document.querySelector("#databaseGrid col:nth-child(2)").style.width'));
            self::assertSame('26', $database->locator('#databaseGrid tbody .databaseRowNumber')->textContent());
            $database->click('#databaseFilterToggle');
            $database->locator('[aria-label="Filter value"]')->fill('target');
            $database->click('#databaseFilters [type=submit]');
            $database->waitForSelector('#databaseGrid td:text-is("Filtered")');
            self::assertSame([['column'=>'Name', 'operator'=>'equals', 'value'=>'target']], $database->evaluate('JSON.parse(databaseRequests.at(-1).filters)'));
            self::assertSame('Page 1', $database->locator('#databasePage')->textContent());
            $database->waitForSelector('#databaseTableQueryEditor #databaseSql');
            self::assertTrue($database->locator('#databaseRunQuery span')->isVisible());
            $size = $database->evaluate('() => [innerWidth, innerHeight]');
            $database->setViewportSize(320, 720);
            $database->waitForSelector('#sidebarOverflow #sidebarExplorer', ['state'=>'attached']);
            self::assertFalse($database->locator('#databaseRunQuery span')->isVisible());
            $layout = $database->evaluate('() => {
                const titlebar = document.querySelector(".databaseTitlebar").getBoundingClientRect();
                const run = document.querySelector("#databaseRunQuery").getBoundingClientRect();
                const refresh = document.querySelector("#refreshHandler").getBoundingClientRect();
                const profile = document.querySelector("#profileButton").getBoundingClientRect();
                return {height:titlebar.height, run:run.right, refresh:refresh.left, profile:profile.right, width:innerWidth};
            }');
            self::assertTrue($layout['height'] <= 40 && $layout['run'] <= $layout['refresh'] && $layout['profile'] <= $layout['width'],
                json_encode($layout, JSON_THROW_ON_ERROR));
            $database->setViewportSize($size[0], $size[1]);
            self::assertSame('records', $database->locator('#databaseTabs [aria-selected=true]')->getAttribute('title'));
            self::assertFalse($database->locator('#databaseQueryConnection')->isVisible());
            self::assertSame(0, $database->locator('#databaseSchema')->count());
            self::assertTrue($database->evaluate('() =>
                document.querySelector("#databaseSql").getBoundingClientRect().bottom <= document.querySelector("#databaseGrid").getBoundingClientRect().top
            '));
            $database->click('#databaseTableSqlToggle');
            self::assertFalse($database->locator('#databaseSql')->isVisible());
            $database->click('#databaseTableSqlToggle');
            $database->locator('#databaseSql')->fill('SELECT Name FROM records LIMIT 5;');
            $database->click('#databaseRunQuery');
            $database->waitForSelector('#databaseTableQueryResults #databaseQueryGrid td:text-is("Query result")');
            self::assertFalse($database->locator('#databaseGrid')->isVisible());
            $database->waitForSelector('#databaseConsoleLog td:text-is("SELECT Name FROM records LIMIT 5;")');
            $database->click('#databaseTableList a[title=archive]');
            $database->waitForSelector('#databaseGrid td:text-is("Archived row")');
            self::assertSame('SELECT * FROM `archive` LIMIT 25;', $database->locator('#databaseSql')->inputValue());
            self::assertFalse($database->locator('#databaseConsoleBody')->isVisible());
            $database->click('#databaseTabs [role=tab]:has-text("records")');
            $database->waitForSelector('#databaseTableQueryResults #databaseQueryGrid td:text-is("Query result")');
            $database->waitForSelector('#databaseConsoleLog td:text-is("SELECT Name FROM records LIMIT 5;")');
            $database->click('#databaseShowTableRows');
            $database->waitForSelector('#databaseGrid td:text-is("Filtered")');
            $database->click('#databaseQueryToggle');
            self::assertTrue($database->locator('#databaseQueryConnection')->isVisible());
            self::assertSame($site->url . 'database?db=demo&view=query&query=1', $database->url());
            self::assertSame('SELECT * FROM `records` LIMIT 25;', $database->evaluate('document.querySelector("#databaseSql").value'));
            $database->locator('#databaseSql')->fill('SELECT Name FROM records LIMIT 10;');
            $database->click('#databaseRunQuery');
            $database->waitForSelector('#databaseQueryGrid td:text-is("Query result")');
            $database->waitForSelector('#databaseConsoleLog td:text-is("Complete")');
            $database->locator('#databaseConsoleGrip')->press('ArrowUp');
            self::assertSame('176', $database->locator('#databaseConsoleGrip')->getAttribute('aria-valuenow'));
            $grip = $database->locator('#databaseConsoleGrip')->boundingBox();
            self::assertNotNull($grip);
            $x = $grip['x'] + $grip['width'] / 2;
            $y = $grip['y'] + $grip['height'] / 2;
            $database->mouse()->move($x, $y);
            $database->mouse()->down();
            $database->mouse()->move($x, $y - 24);
            $database->mouse()->up();
            self::assertSame('200', $database->locator('#databaseConsoleGrip')->getAttribute('aria-valuenow'));
            $database->click('#databaseConsoleClose');
            self::assertFalse($database->locator('#databaseConsole')->isVisible());
            $database->click('#databaseConsoleToggle');
            self::assertSame('200', $database->locator('#databaseConsoleGrip')->getAttribute('aria-valuenow'));
            self::assertSame('saved-test', $database->evaluate('databaseRequests.at(-1).connection'));
            self::assertSame('SELECT Name FROM records LIMIT 10;', $database->evaluate('databaseRequests.at(-1).sql'));
            $database->click('#databaseQueryToggle');
            $database->waitForSelector('#databaseGrid td:text-is("Filtered")');
            $database->locator('#databaseFilters [aria-label="Filter value"]')->fill('unapplied draft');
            $database->click('#databaseTableList a[title=archive]');
            $database->waitForSelector('#databaseGrid td:text-is("Archived row")');
            $rowRequests = $database->evaluate('databaseRequests.filter(request => request.operation === "rows").length');
            $database->click('#databaseTabs [role=tab]:has-text("records")');
            $database->waitForSelector('#databaseGrid td:text-is("Filtered")');
            self::assertSame('unapplied draft', $database->evaluate('document.querySelector("#databaseFilterRows input").value'));
            self::assertSame('SELECT Name FROM records LIMIT 5;', $database->locator('#databaseSql')->inputValue());
            self::assertSame($rowRequests, $database->evaluate('databaseRequests.filter(request => request.operation === "rows").length'));
            $database->click('#databaseNewQuery');
            $database->locator('#databaseSql')->fill('SELECT Name FROM archive;');
            $database->click('#databaseRunQuery');
            $database->click('#databaseTabs [role=tab]:has-text("Query 1")');
            $database->waitForSelector('#databaseQueryGrid td:text-is("Query result")');
            self::assertSame('SELECT Name FROM records LIMIT 10;', $database->evaluate('document.querySelector("#databaseSql").value'));
            $database->click('#databaseTabs [role=tab]:has-text("Query 2")');
            $database->waitForSelector('#databaseQueryGrid td:text-is("Archive query")');
            self::assertSame('SELECT Name FROM archive;', $database->evaluate('document.querySelector("#databaseSql").value'));
            self::assertSame(1, $database->locator('#databaseConsoleLog tbody tr')->count());
            $database->click('#databaseTabs button[title="Close Query 2"]');
            $database->waitForSelector('#databaseTabs [role=tab][aria-selected=true]:has-text("Query 1")');
            $database->waitForSelector('#databaseQueryGrid td:text-is("Query result")');
            $database->click('#databaseTabs [role=tab]:has-text("records")');
            $database->waitForSelector('#databaseGrid td:text-is("Filtered")');
            $database->click('#databaseQueryToggle');
            self::assertSame('SELECT Name FROM records LIMIT 10;', $database->evaluate('document.querySelector("#databaseSql").value'));
            $database->waitForSelector('#databaseQueryGrid td:text-is("Query result")');
            $database->click('#databaseConnectionMenuButton');
            $database->click('#databaseTestConnection');
            $database->waitForSelector('#toastStatus :text("Local database connected successfully.")');
            self::assertSame(['operation'=>'testSaved', 'connection'=>'saved-test'], $database->evaluate('databaseRequests.at(-1)'));
            $database->click('#databaseConnectionMenuButton');
            $database->click('#databaseEditConnection');
            $database->waitForSelector('#databaseConnectionDialog[open]');
            self::assertSame($site->url . 'database?db=demo&view=query&query=1&action=edit-connection', $database->url());
            $database->goBack();
            $database->waitForSelector('#databaseConnectionDialog:not([open])', ['state'=>'attached']);
            $database->waitForSelector('#databaseQueryGrid td:text-is("Query result")');
            $database->goForward();
            $database->waitForSelector('#databaseConnectionDialog[open]');
            self::assertSame('', $database->evaluate('document.querySelector("#databaseConnectionForm [name=password]").value'));
            self::assertSame('reader', $database->evaluate('document.querySelector("#databaseConnectionForm [name=user]").value'));
            $database->locator('#databaseConnectionForm [name=name]')->fill('Updated database');
            $database->locator('#databaseConnectionForm [name=password]')->fill('replacement-secret');
            $database->click('#databaseConnectionForm [value=save]');
            $database->waitForSelector('#databaseConnectionPicker option:checked:text-is("demo · Updated database")', ['state'=>'attached']);
            self::assertSame('replacement-secret', $database->evaluate('databaseRequests.findLast(request => request.operation === "update").password'));
            self::assertSame('', $database->evaluate('document.querySelector("#databaseConnectionForm [name=password]").value'));
            $database->goto($recordsUrl . '&page=2&sort=Name&dir=desc');
            $database->waitForSelector('#databaseGrid td:text-is("Second page")');
            $database->waitForSelector('#databaseGrid th[aria-sort=descending]');
            $database->waitForSelector('#databaseTableList a[aria-current][title=records]');
            $database->reload();
            $database->waitForSelector('#databaseGrid td:text-is("Second page")');
            $database->evaluate('window.sessionStorage.setItem("fixtureOtherDatabase", "1")');
            $database->click('#databaseRefreshConnections');
            $database->locator('#databaseConnectionPicker')->selectOption('env-1');
            $database->waitForSelector('#databaseTableList a[title=invoices]');
            self::assertSame($site->url . 'database?db=reports', $database->url());
            self::assertSame(1, $database->locator('#databaseTableList a')->count());
            $database->click('#databaseTableList a[title=invoices]');
            self::assertSame($site->url . 'database?db=reports&table=invoices', $database->url());
            $database->goBack();
            $database->goBack();
            $database->waitForSelector('#databaseGrid td:text-is("Second page")');
            $database->waitForSelector('#databaseTableList a[aria-current][title=records]');
            $database->evaluate('window.sessionStorage.removeItem("fixtureOtherDatabase")');
            $database->goto($site->url . 'database?db=demo&view=schema&entity=records');
            $database->waitForSelector('#databaseDiagramBody #databaseInspector li:has-text("name_unique")');
            $database->click('#databaseInspectClose');
            self::assertSame($site->url . 'database?db=demo&view=schema', $database->url());
            $database->goBack();
            $database->waitForSelector('#databaseDiagramBody #databaseInspector li:has-text("name_unique")');
            $database->goto($site->url . 'database?db=demo&view=query&query=4');
            $database->waitForSelector('#databaseTabs [role=tab]:has-text("Query 4")');
            self::assertSame('', $database->locator('#databaseSql')->inputValue());
            self::assertTrue($database->evaluate('databaseRequests.every(request => ["connections", "tables"].includes(request.operation))'));
            $database->goto($recordsUrl . '&action=edit&id=23');
            $database->waitForSelector('#databaseRowDialog[open] #databaseRowValue0');
            self::assertSame('First page', $database->locator('#databaseRowValue0')->inputValue());
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.operation === "rowWrite")'));
            $database->reload();
            $database->waitForSelector('#databaseRowDialog[open] #databaseRowValue0');
            $database->locator('#databaseRowValue0')->fill('Edited name');
            $database->click('#databaseSaveRow');
            $database->waitForSelector('#databaseRowDialog:not([open])', ['state'=>'attached']);
            self::assertSame([['name'=>'Name','mode'=>'value','value'=>'Edited name']],
                $database->evaluate('JSON.parse(databaseRequests.findLast(request => request.operation === "rowWrite").changes)'));
            self::assertSame($recordsUrl, $database->url());
            $database->click('#databaseInsertRow');
            $database->waitForSelector('#databaseRowDialog[open] #databaseRowValue0');
            self::assertSame($recordsUrl . '&action=insert', $database->url());
            $database->locator('#databaseRowValue0')->fill('New row');
            $database->click('#databaseSaveRow');
            $database->waitForSelector('#databaseRowDialog:not([open])', ['state'=>'attached']);
            $database->click('#databaseGrid button[aria-label="Select row 1"]');
            self::assertSame($recordsUrl . '&id=23', $database->url());
            $database->click('#databaseDuplicateRow');
            $database->waitForSelector('#databaseRowDialog[open] #databaseRowValue0');
            self::assertSame($recordsUrl . '&action=duplicate&id=23', $database->url());
            $database->click('#databaseSaveRow');
            $database->waitForSelector('#databaseRowDialog:not([open])', ['state'=>'attached']);
            $database->click('#databaseGrid button[aria-label="Select row 1"]');
            $database->click('#databaseDeleteRow');
            $database->waitForSelector('#databaseRowFields p:text-is("Delete this row? This change is permanent.")');
            self::assertSame($recordsUrl . '&action=delete&id=23', $database->url());
            $database->click('#databaseCancelRow');
            $database->waitForURL($recordsUrl . '&id=23');
            self::assertSame(['edit', 'insert', 'duplicate'], $database->evaluate('databaseRequests.filter(r => r.operation === "rowWrite").map(r => r.action)'));
            $database->click('#databaseDeleteRow');
            $database->click('#databaseSaveRow');
            $database->waitForSelector('#databaseRowDialog:not([open])', ['state'=>'attached']);
            self::assertSame('delete', $database->evaluate('databaseRequests.findLast(request => request.operation === "rowWrite").action'));
            $database->goto($recordsUrl . '&action=edit&id=missing');
            $database->waitForSelector('#databaseRowFeedback:text-is("This row is no longer available.")');
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.operation === "rowWrite")'));
            $database->click('#databaseCancelRow');
            $database->click('#databaseConnectionMenuButton');
            $database->click('#databaseDeleteConnection');
            $database->click('.decision button[aria-label="Cancel"]');
            self::assertSame(0, $database->evaluate('databaseRequests.filter(request => request.operation === "delete").length'));
            $database->click('#databaseConnectionMenuButton');
            $database->click('#databaseDeleteConnection');
            $database->click('.decision:not([inert]) button[aria-label="Delete connection"]');
            $database->waitForSelector('#databaseConnectionsStatus:text-is("Add a MySQL or MariaDB connection to get started.")');
            self::assertFalse($database->locator('#databaseConnectionPicker')->isVisible());
            self::assertSame([], $database->pageErrors());
            $database->close();
            $page->waitForSelector('.tab.active.unsaved .open[title="scratch/notes.txt"]');
            self::assertSame(2, $page->locator('#filesTab .tab')->count());
            self::assertSame($url, $page->url());
            self::assertSame('unsaved notes', $page->evaluate('ace.edit(document.querySelector(".editor:not([hidden])")).getValue()'));
            self::assertTrue($page->locator('#folderName [data-directory="scratch"]')->isVisible());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } catch (\Playwright\Exception\PlaywrightException $error) {
            $diagnostics = isset($database) ? $database->evaluate('() => ({
                status: document.querySelector("#databaseConnectionStatus")?.textContent,
                rowStatus: document.querySelector("#databaseRowFeedback")?.textContent,
                open: document.querySelector("#databaseConnectionDialog")?.open,
                invalid: [...document.querySelectorAll("#databaseConnectionForm :invalid")].map(input => input.name),
                requests: window.databaseRequests?.map(request => request.operation)
            })') : null;
            self::fail($error->getMessage() . "\n" . json_encode([$diagnostics, ($database ?? $page ?? null)?->pageErrors()], JSON_INVALID_UTF8_SUBSTITUTE));
        } finally {
            $driver->close();
        }
    }
}
