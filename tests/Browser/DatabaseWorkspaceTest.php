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
                    if (fields.operation === 'schema') {
                        if (window.pauseSchema) await new Promise(resolve => { window.resumeSchema = resolve; });
                        return Response.json({schema:'demo', truncated:false,
                        tables:[
                            {name:'records', columns:[{name:'id', type:'int', primary:true, nullable:false}]},
                            {name:'archive', columns:[{name:'record_id', type:'int', primary:false, nullable:true}]}
                        ],
                            relationships:[{name:'archive_record', from:'archive', to:'records', columns:[['record_id', 'id']]}]});
                    }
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
                        if (fields.batch) return Response.json({rows:JSON.parse(fields.batch).map(({id}) => ({id, revision:'fixture-version'})),
                            columns:[{name:'Name', type:'varchar', label:'varchar(30)', nullable:true, hasDefault:true}]});
                        if (fields.id === 'missing') return Response.json({error:'This row is no longer available.'}, {status:404});
                        return Response.json({revision:fields.action === 'insert' ? null : 'fixture-version',
                            columns:[{name:'Name', type:'varchar', label:'varchar(30)', nullable:true, hasDefault:true,
                                value:fields.action === 'insert' ? null : 'First page'}]});
                    }
                    if (fields.operation === 'rowWrite') return Response.json({saved:true});
                    if (fields.operation === 'queryPreview') {
                        return Response.json({table:'records', action:'UPDATE', count:1, preview:'fixture-preview',
                            columns:[{name:'Name', label:'varchar(30)', sortable:false}], rows:[['First page']], proposedRows:[['Reviewed']]});
                    }
                    if (fields.operation === 'queryApplyBatch') return Response.json({results:JSON.parse(fields.writes)
                        .map(() => ({applied:true, count:1, table:'records'}))});
                    if (fields.operation === 'objects') return Response.json({objects:[{kind:'trigger', name:'test_trigger'}]});
                    if (fields.operation === 'objectDetail') return Response.json({kind:'trigger', name:'test_trigger', table_name:'records',
                        timing:'BEFORE', operation:'INSERT', definition:'SET NEW.Name = TRIM(NEW.Name)', definer:'test@localhost'});
                    if (fields.operation === 'objectChange') {
                        const header = 'CREATE TRIGGER test_trigger BEFORE INSERT ON records FOR EACH ROW ';
                        const body = 'SET NEW.Name = TRIM(NEW.Name)';
                        const current = header + body;
                        if (fields.action === 'editDefinition') return Response.json({current, body, revision:'definition-revision'});
                        if (fields.action === 'previewDefinition') return Response.json({current, proposed:header + fields.definition,
                            preview:'definition-preview', revision:fields.revision, canApply:true, script:header + fields.definition});
                        if (fields.action === 'applyDefinition') return Response.json({updated:true});
                    }
                    if (fields.operation === 'query') {
                        if (fields.sql === 'SELECT Missing FROM records;') {
                            return Response.json({error:'Unknown column Missing.'}, {status:400});
                        }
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
                    const batch = sessionStorage.getItem('fixtureBulkRows') === 'true';
                    return Response.json({columns:[{name:'Name', label:'varchar(30)', nullable:true, key:'', sortable:true, operators:['equals','contains']}],
                        rows:batch ? [[value], ['Extra row']] : [[value]], rowIds:batch ? ['23', '24'] : [page === 1 ? '23' : '24'],
                        insertable:true, batchEditable:batch,
                        page, offset:(page - 1) * 25, hasNext:page === 1, limitReached:false});
                };
                JS);
            $url = $page->url();
            $database = $page->waitForPopup(fn() => $page->click('#sidebarDatabase'));
            $database->events()->onDialog(static function ($dialog): void {
                if ($dialog->type() === 'beforeunload') $dialog->accept();
                else $dialog->dismiss();
            });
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
            $database->waitForSelector('#dbConnectionsStatus:text-is("Add a MySQL, MariaDB, PostgreSQL or SQLite connection to get started.")');
            self::assertSame(1, $database->locator('#dbSidebar #dbAddConnection')->count());
            self::assertSame(0, $database->locator('main #dbAddConnection, main #databaseHome')->count());
            $database->click('#dbAddConnection');
            self::assertSame($site->url . 'database/add-connection', $database->url());
            self::assertTrue($database->evaluate(<<<'JS'
                ['#dbAddConnection', '[data-close-connection]', '#dbConnectionForm [value=save]']
                    .every(selector => document.querySelector(selector).getBoundingClientRect().height
                        === parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--toolbar-control-size')))
                JS));
            $urlInput = $database->locator('#dbConnectionUrl');
            $urlInput->fill('mysql://reader@localhost/demo?ssl-mode=REQUIRED');
            $database->click('#dbImportUrl');
            $database->waitForSelector('#dbConnectionUrl[aria-invalid=true]');
            $urlInput->fill('mysql://read%65r:fixture%40pass%3A%2F@localhost:3307/d%65mo');
            $database->click('#dbImportUrl');
            self::assertSame(['demo', 'reader', 'fixture@pass:/', '3307', ''], $database->evaluate(<<<'JS'
                [...['name','user','password','port'].map(name => document.querySelector('#dbConnectionForm').elements.namedItem(name).value),
                    document.querySelector('#dbConnectionUrl').value]
                JS));
            $database->locator('#dbConnectionForm [name=name]')->fill('Local database');
            $urlInput->fill('mariadb://reader@localhost/demo');
            $urlInput->press('Enter');
            $database->click('#dbConnectionForm [value=test]');
            $database->waitForSelector('#dbConnectionStatus:text-is("Connection successful. The database is accessible.")');
            self::assertSame(['operation'=>'test', 'name'=>'Local database', 'schema'=>'demo', 'host'=>'localhost',
                'port'=>'3306', 'user'=>'reader', 'password'=>''], $database->evaluate('databaseRequests.at(-1)'));
            $database->click('#dbConnectionForm [value=save]');
            $database->waitForSelector('#dbConnectionPicker option:checked:text-is("demo · Local database")', ['state'=>'attached']);
            self::assertSame('Connections', $database->locator('#dbSidebar h2')->textContent());
            self::assertTrue($database->evaluate('() => {
                const bar = document.querySelector("#dbConnectionBar");
                const bounds = bar.getBoundingClientRect();
                const controls = bar.querySelectorAll("select, button");
                return controls.length === 4 && bounds.height <= 36 && [...controls].every(control => {
                    const rect = control.getBoundingClientRect();
                    return rect.top >= bounds.top && rect.bottom <= bounds.bottom && rect.width > 0;
                });
            }'));
            self::assertSame('', $database->evaluate('databaseRequests.findLast(request => request.operation === "save").password'));
            self::assertSame('', $database->evaluate('document.querySelector("#dbConnectionForm [name=password]").value'));
            $database->locator('#dbFindTable')->fill('unmatched');
            $database->waitForSelector('#dbConnectionsStatus:text-is("No matching tables.")');
            self::assertSame('0 / 2', $database->locator('#dbTableCount')->textContent());
            $database->locator('#dbFindTable')->fill('');
            $database->click('#dbConnectionMenuButton');
            $database->click('#dbPinConnection');
            self::assertSame('true', $database->locator('#dbPinConnection')->getAttribute('aria-pressed'));
            $database->locator('#dbPinConnection')->press('Escape');
            self::assertSame('2', $database->locator('#dbTableCount')->textContent());
            $database->click('#dbTableList a[title=records]');
            $database->waitForSelector('#dbStatus:text-is("The table disappeared. Refresh the database sidebar.")');
            $recordsUrl = $site->url . 'database/db/demo/tables/records';
            self::assertSame($recordsUrl, $database->url());
            self::assertSame($recordsUrl, $database->locator('#dbTableList a[title=records]')->evaluate('link => link.href'));
            $database->click('#dbSidebar #dbRefreshConnections');
            $database->waitForFunction('() => databaseRequests.filter(request => request.operation === "tables").length >= 2');
            $database->click('#dbRetryRows');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("First page"))');
            self::assertSame(4, $database->locator('.topbar .databaseViews button')->count());
            self::assertSame('Data', $database->locator('#dbRowsMode')->getAttribute('aria-label'));
            self::assertSame(0, $database->locator('#databaseQueryToggle')->count());
            self::assertSame(0, $database->locator('.topbar :is(#dbTabs,#dbRunQuery,#dbConsoleToggle)')->count());
            $tabBounds = $database->locator('#dbTabs')->boundingBox();
            $database->click('#dbSchemaToggle');
            $database->waitForSelector('#dbDiagramCanvas .databaseDiagramEntityTitle:text-is("records")');
            self::assertSame($tabBounds['width'], $database->locator('#dbTabs')->boundingBox()['width']);
            foreach (['#dbRowsMode', '#dbColumnsMode'] as $control) {
                self::assertTrue($database->locator($control)->isVisible());
                self::assertFalse($database->locator($control)->isDisabled());
                self::assertSame('false', $database->locator($control)->getAttribute('aria-pressed'));
            }
            $database->evaluate('window.pauseSchema = true');
            $database->click('#dbDiagramRefresh');
            $database->waitForFunction('typeof window.resumeSchema === "function"');
            self::assertTrue($database->locator('#dbDiagramCanvas .databaseDiagramEntityTitle:text-is("records")')->isVisible());
            $database->evaluate('window.pauseSchema = false; window.resumeSchema();');
            self::assertSame($site->url . 'database/db/demo/schema', $database->url());
            $database->goBack();
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("First page"))');
            self::assertSame($recordsUrl, $database->url());
            $database->goForward();
            $database->waitForSelector('#dbDiagramCanvas .databaseDiagramEntityTitle:text-is("records")');
            $database->click('#dbDiagramCanvas [aria-label="Inspect records"]');
            $database->waitForSelector('#dbDiagramBody #dbInspector li:has-text("name_unique")');
            self::assertSame($site->url . 'database/db/demo/schema/entity/records', $database->url());
            self::assertTrue($database->locator('#dbDiagramCanvas [data-table=records][data-inspected]')->isVisible());
            $database->goBack();
            self::assertFalse($database->locator('#dbInspector')->isVisible());
            self::assertSame(1, $database->locator('#dbDiagramCanvas .databaseDiagramLink')->count());
            $database->click('#dbDiagramRelationships summary');
            $database->waitForSelector('#dbDiagramKeyList li:has-text("archive_record")');
            $database->click('#dbDiagramZoomIn');
            self::assertSame('120%', $database->locator('#dbDiagramScale')->textContent());
            $database->locator('#dbDiagramSearch')->fill('record_id');
            self::assertSame(1, $database->locator('#dbDiagramCanvas .databaseDiagramEntity')->count());
            $database->locator('#dbDiagramSearch')->fill('');
            $database->click('#dbDiagramCanvas .databaseDiagramEntityTitle:text-is("records")');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("First page"))');
            $database->click('#dbTabs button[title="Close demo ER"]');
            $database->locator('#dbFindTable')->fill('records');
            self::assertFalse($database->locator('#dbTableList a[title=archive]')->isVisible());
            $database->locator('#dbFindTable')->fill('');
            $database->locator('#dbFindRow')->fill('unmatched');
            $database->waitForSelector('#dbRowCount:text-is("0 of 1 rows on this page")');
            self::assertFalse($database->locator('#dbGrid tbody tr')->isVisible());
            $database->locator('#dbFindRow')->fill('');
            $database->click('#dbColumnsMode');
            $database->waitForSelector('#dbStructure td:text-is("varchar(30)")');
            self::assertSame($recordsUrl . '/columns', $database->url());
            $database->waitForSelector('#dbStructure td:text-is("Yes")');
            $database->waitForSelector('#dbStructure td:text-is("Example")');
            $database->waitForSelector('#dbInspector dd:text-is("A fixture label")');
            $database->waitForSelector('#dbInspector pre:has-text("CREATE TABLE records")');
            self::assertTrue($database->evaluate('() =>
                document.querySelector("#dbStructureColumns").getBoundingClientRect().right <=
                document.querySelector("#dbInspector").getBoundingClientRect().left
            '));
            $database->click('#dbSchemaEditor summary');
            $database->locator('#dbSchemaName')->fill('notes');
            $database->click('#dbStageChange');
            $database->locator('#dbSchemaKind')->selectOption('addIndex');
            $database->locator('#dbSchemaName')->fill('ix_name');
            $database->locator('#dbIndexColumn')->selectOption('Name');
            $database->click('#dbAddIndexColumn');
            $database->click('#dbStageChange');
            self::assertFalse($database->locator('#dbApplySchema')->isVisible());
            $database->click('#dbReviewSchema');
            $database->waitForSelector('#dbSchemaSql:has-text("ALTER TABLE")');
            self::assertSame([['kind'=>'addColumn','name'=>'notes','type'=>'TEXT'],
                ['kind'=>'addIndex','name'=>'ix_name','type'=>'index','columns'=>['Name']]],
                $database->evaluate('JSON.parse(databaseRequests.findLast(request => request.operation === "schemaPreview").changes)'));
            $database->click('#dbSchemaChanges button[aria-label="Remove change 2"]');
            self::assertFalse($database->locator('#dbApplySchema')->isVisible());
            $database->click('#dbReviewSchema');
            $database->click('#dbApplySchema');
            $database->waitForSelector('#toastStatus :text("Schema changes applied.")');
            self::assertSame('fixture-preview', $database->evaluate('databaseRequests.findLast(request => request.operation === "schemaApply").preview'));
            $database->click('.toast:has-text("Schema changes applied.") .dismissToast');
            $database->click('#dbRowsMode');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("First page"))');
            self::assertTrue($database->locator('#dbConsoleToggle')->isVisible());
            self::assertFalse($database->locator('#dbConsole')->isVisible());
            self::assertFalse($database->locator('#dbConsoleBody')->isVisible());
            self::assertFalse($database->locator('#dbRetryRows')->isVisible());
            $database->click('#dbGrid thead th button');
            $database->waitForSelector('#dbGrid th[aria-sort=ascending]');
            self::assertSame('Name', $database->evaluate('databaseRequests.at(-1).sort'));
            $database->locator('.databaseColumnGrip')->press('ArrowRight');
            self::assertSame('176px', $database->evaluate('document.querySelector("#dbGrid col:nth-child(2)").style.width'));
            $database->click('#dbNext');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Second page"))');
            self::assertSame($recordsUrl . '?page=2&sort=Name', $database->url());
            self::assertSame('176px', $database->evaluate('document.querySelector("#dbGrid col:nth-child(2)").style.width'));
            self::assertSame('26', $database->locator('#dbGrid tbody .databaseRowNumber')->textContent());
            $database->click('#dbFilterToggle');
            $database->waitForSelector('#dbFilterPanel.inlinePanel[open]');
            $database->locator('[aria-label="Filter value"]')->fill('target');
            $database->click('#dbFilters [type=submit]');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Filtered"))');
            self::assertSame([['column'=>'Name', 'operator'=>'equals', 'value'=>'target']], $database->evaluate('JSON.parse(databaseRequests.at(-1).filters)'));
            self::assertSame('Page 1', $database->locator('#dbPage')->textContent());
            $database->click('#dbPlain');
            $database->waitForSelector('#dbTableQueryEditor #dbSql');
            self::assertTrue($database->locator('#dbTabbar #dbRunQuery svg')->isVisible());
            self::assertSame('Run query', $database->locator('#dbRunQuery')->getAttribute('aria-label'));
            $size = $database->evaluate('() => [innerWidth, innerHeight]');
            $database->setViewportSize(320, 720);
            $database->waitForSelector('.sidebarTabs #sidebarExplorer:visible');
            self::assertSame(0, $database->locator('.databaseQueryToolbar button span')->count());
            $layout = $database->evaluate('() => {
                const titlebar = document.querySelector(".databaseTitlebar").getBoundingClientRect();
                const run = document.querySelector("#dbRunQuery").getBoundingClientRect();
                const workbench = document.querySelector(".dbTabbar").getBoundingClientRect();
                const profile = document.querySelector("#profileButton").getBoundingClientRect();
                return {height:titlebar.height, run:run.right, workbench:workbench.right, profile:profile.right, width:innerWidth};
            }');
            self::assertTrue($layout['height'] <= 80 && $layout['run'] <= $layout['workbench'] && $layout['profile'] <= $layout['width'],
                json_encode($layout, JSON_THROW_ON_ERROR));
            $database->setViewportSize($size[0], $size[1]);
            self::assertSame('records', $database->locator('#dbTabs [aria-selected=true]')->getAttribute('title'));
            self::assertFalse($database->locator('#dbQueryConnection')->isVisible());
            self::assertSame(0, $database->locator('#databaseSchema')->count());
            self::assertTrue($database->evaluate('() =>
                document.querySelector("#dbSql").getBoundingClientRect().bottom <= document.querySelector("#dbGrid").getBoundingClientRect().top
            '));
            $database->click('#dbTableSqlToggle');
            self::assertFalse($database->locator('#dbSql')->isVisible());
            $database->click('#dbTableSqlToggle');
            $database->locator('#dbSql')->fill('SELECT Name FROM records LIMIT 5;');
            $database->click('#dbRunQuery');
            $database->waitForSelector('#dbTableQueryResults #dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            self::assertFalse($database->locator('#dbGrid')->isVisible());
            $database->waitForSelector('#dbConsoleLog td:text-is("SELECT Name FROM records LIMIT 5;")');
            $database->click('#dbTableList a[title=archive]');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Archived row"))');
            self::assertSame('SELECT * FROM `archive` LIMIT 25;', $database->locator('#dbSql')->inputValue());
            self::assertFalse($database->locator('#dbConsoleBody')->isVisible());
            $database->click('#dbTabs [role=tab]:has-text("records")');
            $database->waitForSelector('#dbTableQueryResults #dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            $database->waitForSelector('#dbConsoleLog td:text-is("SELECT Name FROM records LIMIT 5;")');
            $database->click('#dbShowTableRows');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Filtered"))');
            $database->click('#dbNewQuery');
            self::assertTrue($database->locator('#dbQueryConnection')->isVisible());
            self::assertSame($site->url . 'database/db/demo/query/tabs/1', $database->url());
            self::assertSame('SELECT * FROM `records` LIMIT 25;', $database->evaluate('document.querySelector("#dbSql").value'));
            $database->locator('#dbSql')->fill('SELECT Name FROM records LIMIT 10;');
            $database->click('#dbRunQuery');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            $database->waitForSelector('#dbConsoleLog td:text-is("Complete")');
            $database->locator('#dbConsoleGrip')->press('ArrowUp');
            self::assertSame('176', $database->locator('#dbConsoleGrip')->getAttribute('aria-valuenow'));
            $grip = $database->locator('#dbConsoleGrip')->boundingBox();
            self::assertNotNull($grip);
            $x = $grip['x'] + $grip['width'] / 2;
            $y = $grip['y'] + $grip['height'] / 2;
            $database->mouse()->move($x, $y);
            $database->mouse()->down();
            $database->mouse()->move($x, $y - 24);
            $database->mouse()->up();
            self::assertSame('200', $database->locator('#dbConsoleGrip')->getAttribute('aria-valuenow'));
            $database->click('#dbConsoleClose');
            self::assertFalse($database->locator('#dbConsole')->isVisible());
            $database->click('#dbConsoleToggle');
            self::assertSame('200', $database->locator('#dbConsoleGrip')->getAttribute('aria-valuenow'));
            self::assertSame('saved-test', $database->evaluate('databaseRequests.at(-1).connection'));
            self::assertSame('SELECT Name FROM records LIMIT 10;', $database->evaluate('databaseRequests.at(-1).sql'));
            $database->click('#dbRowsMode');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Filtered"))');
            $database->click('#dbFilterToggle');
            $database->locator('#dbFilters [aria-label="Filter value"]')->fill('unapplied draft');
            $database->click('#dbTableList a[title=archive]');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Archived row"))');
            $rowRequests = $database->evaluate('databaseRequests.filter(request => request.operation === "rows").length');
            $database->click('#dbTabs [role=tab]:has-text("records")');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Filtered"))');
            self::assertSame('unapplied draft', $database->evaluate('document.querySelector("#dbFilterRows input").value'));
            self::assertSame('SELECT Name FROM records LIMIT 5;', $database->locator('#dbSql')->inputValue());
            self::assertSame($rowRequests, $database->evaluate('databaseRequests.filter(request => request.operation === "rows").length'));
            $database->click('#dbNewQuery');
            $database->locator('#dbSql')->fill('SELECT Name FROM archive;');
            $database->click('#dbRunQuery');
            $database->click('#dbTabs [role=tab]:has-text("Query 1")');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            self::assertSame('SELECT Name FROM records LIMIT 10;', $database->evaluate('document.querySelector("#dbSql").value'));
            $database->click('#dbTabs [role=tab]:has-text("Query 2")');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Archive query"))');
            self::assertSame('SELECT Name FROM archive;', $database->evaluate('document.querySelector("#dbSql").value'));
            self::assertSame(1, $database->locator('#dbConsoleLog tbody tr')->count());
            $database->click('#dbTabs button[title="Close Query 2"]');
            $database->waitForSelector('#dbTabs [role=tab][aria-selected=true]:has-text("Query 1")');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            $database->click('#dbTabs [role=tab]:has-text("records")');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Filtered"))');
            $database->click('#dbTabs [role=tab]:has-text("Query 1")');
            self::assertSame('SELECT Name FROM records LIMIT 10;', $database->evaluate('document.querySelector("#dbSql").value'));
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            $database->click('#dbConnectionMenuButton');
            $database->click('#dbTestConnection');
            $database->waitForSelector('#toastStatus :text("Local database connected successfully.")');
            self::assertSame(['operation'=>'testSaved', 'connection'=>'saved-test'], $database->evaluate('databaseRequests.at(-1)'));
            $database->click('#dbConnectionMenuButton');
            $database->click('#dbEditConnection');
            $database->waitForSelector('#dbConnectionDialog.drawer[open]');
            self::assertSame($site->url . 'database/db/demo/query/tabs/1/edit-connection', $database->url());
            $database->goBack();
            $database->waitForSelector('#dbConnectionDialog:not([open])', ['state'=>'attached']);
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            $database->goForward();
            $database->waitForSelector('#dbConnectionDialog[open]');
            self::assertSame('', $database->evaluate('document.querySelector("#dbConnectionForm [name=password]").value'));
            self::assertSame('reader', $database->evaluate('document.querySelector("#dbConnectionForm [name=user]").value'));
            $database->locator('#dbConnectionForm [name=name]')->fill('Updated database');
            $database->locator('#dbConnectionForm [name=password]')->fill('replacement-secret');
            $database->click('#dbConnectionForm [value=save]');
            $database->waitForSelector('#dbConnectionPicker option:checked:text-is("demo · Updated database")', ['state'=>'attached']);
            self::assertSame('replacement-secret', $database->evaluate('databaseRequests.findLast(request => request.operation === "update").password'));
            self::assertSame('', $database->evaluate('document.querySelector("#dbConnectionForm [name=password]").value'));
            $database->goto($recordsUrl . '?page=2&sort=Name&dir=desc');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Second page"))');
            $database->waitForSelector('#dbGrid th[aria-sort=descending]');
            $database->waitForSelector('#dbTableList a[aria-current][title=records]');
            $database->reload();
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Second page"))');
            $database->evaluate('window.sessionStorage.setItem("fixtureOtherDatabase", "1")');
            $database->click('#dbRefreshConnections');
            $database->locator('#dbConnectionPicker')->selectOption('env-1');
            $database->waitForSelector('#dbTableList a[title=invoices]');
            self::assertSame($site->url . 'database/db/reports', $database->url());
            self::assertSame(1, $database->locator('#dbTableList a')->count());
            $database->click('#dbTableList a[title=invoices]');
            self::assertSame($site->url . 'database/db/reports/tables/invoices', $database->url());
            $database->goBack();
            $database->goBack();
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Second page"))');
            $database->waitForSelector('#dbTableList a[aria-current][title=records]');
            $database->evaluate('window.sessionStorage.removeItem("fixtureOtherDatabase")');
            $database->goto($site->url . 'database/db/demo/schema/entity/records');
            $database->waitForSelector('#dbDiagramBody #dbInspector li:has-text("name_unique")');
            $database->click('#dbInspectClose');
            self::assertSame($site->url . 'database/db/demo/schema', $database->url());
            $database->goBack();
            $database->waitForSelector('#dbDiagramBody #dbInspector li:has-text("name_unique")');
            $database->goto($site->url . 'database?db=demo&view=query&query=4');
            $database->waitForSelector('#dbTabs [role=tab]:has-text("Query 4")');
            self::assertSame('', $database->locator('#dbSql')->inputValue());
            self::assertTrue($database->evaluate('databaseRequests.every(request => ["connections", "tables"].includes(request.operation))'));
            $database->goto($recordsUrl . '/rows/23/edit');
            $database->waitForSelector('#dbRowDialog.drawer[open] #dbRowValue0');
            self::assertSame('First page', $database->locator('#dbRowValue0')->inputValue());
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.operation === "rowWrite")'));
            $database->reload();
            $database->waitForSelector('#dbRowDialog[open] #dbRowValue0');
            $database->locator('#dbRowValue0')->fill('Edited name');
            $database->click('#dbSaveRow');
            $database->waitForSelector('#dbRowDialog:not([open])', ['state'=>'attached']);
            self::assertSame([['name'=>'Name','mode'=>'value','value'=>'Edited name']],
                $database->evaluate('JSON.parse(databaseRequests.findLast(request => request.operation === "rowWrite").changes)'));
            self::assertSame($recordsUrl, $database->url());
            $database->click('#dbInsertRow');
            $database->waitForSelector('#dbRowDialog[open] #dbRowValue0');
            self::assertSame($recordsUrl . '/insert', $database->url());
            $database->locator('#dbRowValue0')->fill('New row');
            $database->click('#dbSaveRow');
            $database->waitForSelector('#dbRowDialog:not([open])', ['state'=>'attached']);
            $database->click('#dbGrid button[aria-label="Select row 1"]');
            self::assertSame($recordsUrl . '/rows/23', $database->url());
            $database->click('#dbDuplicateRow');
            $database->waitForSelector('#dbRowDialog[open] #dbRowValue0');
            self::assertSame($recordsUrl . '/rows/23/duplicate', $database->url());
            $database->click('#dbSaveRow');
            $database->waitForSelector('#dbRowDialog:not([open])', ['state'=>'attached']);
            $database->click('#dbGrid button[aria-label="Select row 1"]');
            $database->click('#dbDeleteRow');
            $database->waitForSelector('#dbRowDialog.inlinePanel[open]');
            $database->waitForSelector('#dbRowFields p:text-is("Delete this row? This change is permanent.")');
            self::assertSame($recordsUrl . '/rows/23/delete', $database->url());
            $database->click('#dbCancelRow');
            $database->waitForURL($recordsUrl . '/rows/23');
            self::assertSame(['edit', 'insert', 'duplicate'], $database->evaluate('databaseRequests.filter(r => r.operation === "rowWrite").map(r => r.action)'));
            $database->click('#dbDeleteRow');
            $database->click('#dbSaveRow');
            $database->waitForSelector('#dbRowDialog:not([open])', ['state'=>'attached']);
            self::assertSame('delete', $database->evaluate('databaseRequests.findLast(request => request.operation === "rowWrite").action'));
            $database->goto($recordsUrl . '/rows/missing/edit');
            $database->waitForSelector('#dbRowFeedback:text-is("This row is no longer available.")');
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.operation === "rowWrite")'));
            $database->click('#dbCancelRow');
            $database->evaluate(<<<'JS'
                () => {
                    sessionStorage.setItem('fixtureBulkRows', 'true');
                    Object.defineProperty(navigator, 'clipboard', {value:{writeText:async text => { window.copiedSql = text; }}});
                }
                JS);
            $database->click('#refreshHandler');
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Extra row"))');
            $database->click('#dbCopySql');
            self::assertSame($database->locator('#dbSql')->inputValue(), $database->evaluate('window.copiedSql'));
            $cell = $database->locator('#dbGrid td.databaseValueCell')->first();
            $cell->hover();
            $cell->locator('button[aria-label="Copy Name value"]')->click();
            self::assertSame($cell->locator('.databaseCellValue')->textContent(), $database->evaluate('window.copiedSql'));
            $cell->locator('button[aria-label="Edit Name value"]')->click();
            $database->waitForSelector('#dbRowDialog.databaseCellEditor[open]');
            $database->locator('#dbRowValue0')->fill('Edited cell');
            $database->locator('#dbRowValue0')->press('Enter');
            $database->waitForSelector('#dbRowDialog:not([open])', ['state'=>'attached']);
            $database->waitForSelector('#dbDraftCount:text-is("1 cell staged")');
            self::assertSame('Edited cell', $cell->locator('.databaseCellValue')->textContent());
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.operation === "rowWrite")'));
            $database->click('#dbGrid button[aria-label="Select row 1"]');
            $database->click('#dbGrid button[aria-label="Select row 2"]');
            $database->click('#dbBulkEdit');
            $database->waitForSelector('#dbRowDialog.drawer[open]');
            $database->locator('#dbRowValue0')->fill('Updated together');
            $database->click('#dbSaveRow');
            $database->waitForSelector('#dbDraftCount:text-is("2 cells staged")');
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.operation === "rowWrite")'));
            $database->click('#dbSaveDraft');
            $database->waitForSelector('#dbDraftBar', ['state'=>'hidden']);
            $request = $database->evaluate('databaseRequests.findLast(request => request.operation === "rowWrite")');
            self::assertSame('1', $request['staged']);
            $batch = json_decode($request['batch'], true);
            self::assertSame(['23', '24'], array_column($batch, 'id'));
            self::assertSame([
                [['name'=>'Name', 'mode'=>'value', 'value'=>'Updated together']],
                [['name'=>'Name', 'mode'=>'value', 'value'=>'Updated together']],
            ], array_column($batch, 'changes'));
            $database->waitForSelector('#dbGrid td:has(.databaseCellValue:text-is("Extra row"))');
            $database->click('#dbGrid button[aria-label="Select row 1"]');
            $database->click('#dbGrid button[aria-label="Select row 2"]');
            $database->click('#dbDeleteRow');
            $database->waitForSelector('#dbRowFields p:has-text("Permanently delete all 2")');
            $database->click('#dbSaveRow');
            $database->waitForSelector('#dbRowDialog:not([open])', ['state'=>'attached']);
            $request = $database->evaluate('databaseRequests.findLast(request => request.operation === "rowWrite")');
            self::assertSame('delete', $request['action']);
            self::assertSame(['23', '24'], array_column(json_decode($request['batch'], true), 'id'));
            $database->click('#dbPlain');
            $queries = ["SELECT Name FROM records WHERE Name = 'it''s; fine';", 'SELECT Missing FROM records;', 'SELECT Name FROM archive'];
            $database->locator('#dbSql')->fill(implode("\n", $queries));
            $database->click('#dbRunQuery');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Query result"))');
            $database->locator('#dbQueryResultTabs [aria-selected=true]')->press('ArrowRight');
            $database->waitForSelector('#dbQueryStatus:text-is("Unknown column Missing.")');
            $database->click('#dbQueryResultTabs button:text-is("Result 3")');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Archive query"))');
            self::assertSame($queries, $database->evaluate('databaseRequests.filter(request => request.operation === "query").slice(-3).map(request => request.sql)'));
            $update = "UPDATE records SET Name = 'Reviewed' WHERE Name = 'First page';";
            $updateAgain = "UPDATE records SET Name = 'Also reviewed' WHERE Name = 'Extra row';";
            $batch = array_merge(array_fill(0, 11, 'SELECT Name FROM records;'), [$update, $updateAgain]);
            $database->locator('#dbSql')->fill(implode("\n", $batch));
            $database->click('#dbRunQuery');
            $database->click('#dbQueryResultTabs button:text-is("Result 12")');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("First page"))');
            $database->click('#dbToggleProposed');
            $database->waitForSelector('#dbQueryGrid td:has(.databaseCellValue:text-is("Reviewed"))');
            $database->waitForSelector('#dbQueryBatchStatus:text-is("2 writes pending")');
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.operation === "queryApplyBatch")'));
            $database->click('#dbReviewQueryBatch');
            $database->waitForSelector('#dbQueryBatchDialog[open]');
            self::assertSame(2, $database->locator('#dbQueryBatchEntries details')->count());
            $database->click('#dbApplyQueryBatch');
            $database->waitForSelector('#dbQueryStatus:has-text("1 row applied")');
            self::assertSame([$update, $updateAgain], $database->evaluate(
                'JSON.parse(databaseRequests.find(request => request.operation === "queryApplyBatch").writes).map(entry => entry.sql)'));
            $database->click('#dbObjectsToggle');
            $database->locator('#dbObjectPicker')->selectOption('0');
            $database->waitForSelector('#dbObjectDetail pre:text-is("SET NEW.Name = TRIM(NEW.Name)")');
            $database->click('#dbObjectDetail button:text-is("Edit SQL")');
            $database->locator('[aria-label="Proposed SQL body"]')->fill('SET NEW.Name = UPPER(NEW.Name)');
            $database->click('#dbObjectDetail button:text-is("Review changes")');
            $database->waitForSelector('pre[aria-label="Proposed definition"]:has-text("UPPER")');
            $database->waitForSelector('pre[aria-label="Current definition"]:has-text("TRIM")');
            self::assertFalse($database->evaluate('databaseRequests.some(request => request.action === "applyDefinition")'));
            $database->click('#dbObjectDetail button:text-is("Apply definition")');
            $database->waitForSelector('#dbObjectStatus:text-is("SQL definition updated.")');
            self::assertSame('definition-preview', $database->evaluate(
                'databaseRequests.find(request => request.action === "applyDefinition").preview'));
            $database->click('#dbObjectsClose');
            $database->click('#dbConnectionMenuButton');
            $database->click('#dbDeleteConnection');
            $database->click('.decision button[aria-label="Cancel"]');
            self::assertSame(0, $database->evaluate('databaseRequests.filter(request => request.operation === "delete").length'));
            $database->click('#dbConnectionMenuButton');
            $database->click('#dbDeleteConnection');
            $database->click('.decision:not([inert]) button[aria-label="Delete connection"]');
            $database->waitForSelector('#dbConnectionsStatus:text-is("Add a MySQL, MariaDB, PostgreSQL or SQLite connection to get started.")');
            self::assertFalse($database->locator('#dbConnectionPicker')->isVisible());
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
                status: document.querySelector("#dbConnectionStatus")?.textContent,
                rowStatus: document.querySelector("#dbRowFeedback")?.textContent,
                open: document.querySelector("#dbConnectionDialog")?.open,
                invalid: [...document.querySelectorAll("#dbConnectionForm :invalid")].map(input => input.name),
                requests: window.databaseRequests?.map(request => request.operation)
            })') : ($page ?? null)?->evaluate('() => ({
                path: location.pathname,
                page: document.body.dataset.page,
                heading: document.querySelector("h1")?.textContent
            })');
            self::fail($error->getMessage() . "\n" . json_encode([$diagnostics, ($database ?? $page ?? null)?->pageErrors()], JSON_INVALID_UTF8_SUBSTITUTE));
        } finally {
            $driver->close();
        }
    }
}
