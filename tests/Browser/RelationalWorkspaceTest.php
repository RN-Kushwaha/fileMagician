<?php
declare(strict_types=1);

use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\SiteTest;

final class RelationalWorkspaceTest extends SiteTest
{
    public function testEngineFieldsAndLiveSqliteConnection(): void
    {
        $db = new PDO('sqlite:' . $this->workspace . '/scratch/app.db');
        $db->exec("CREATE TABLE records (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO records(name) VALUES ('Sample record')");
        $this->unpack();
        $site = $this->server();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . '?route=database');
            $page->click('#dbEmptyAdd');
            $form = $page->locator('#dbConnectionForm');
            $url = $form->locator('#dbConnectionUrl');
            $engine = $form->locator('#dbDriver');
            $url->fill('postgresql://reader@localhost/example');
            $page->click('#dbImportUrl');
            self::assertSame('pgsql',$engine->inputValue());
            self::assertSame('5432',$form->locator('[name=port]')->inputValue());
            self::assertSame('public',$form->locator('[name=namespace]')->inputValue());
            self::assertFalse($form->locator('[name=path]')->isVisible());
            if ($port = getenv('FM_DATABASE_PG_TEST_PORT')) {
                $url->fill("postgresql://fm_fixture@127.0.0.1:$port/postgres");
                $page->click('#dbImportUrl');
                $form->locator('[name=password]')->fill(getenv('FM_DATABASE_PG_TEST_PASSWORD'));
                $page->click('#dbConnectionForm [value=test]');
                $page->waitForSelector('#dbConnectionStatus:has-text("Connection successful")');
            }
            foreach (['pgsql','sqlite'] as $value) {
                $engine->selectOption($value);
                foreach ([320,768,1280] as $width) {
                    $page->setViewportSize($width, 760);
                    self::assertTrue($page->evaluate(<<<'JS'
                        () => {
                            const drawer = document.querySelector('#dbConnectionDialog');
                            const test = drawer.querySelector('[value=test]').getBoundingClientRect();
                            const cancel = drawer.querySelector('footer [data-close-connection]').getBoundingClientRect();
                            if (test.right > cancel.left && test.bottom >= cancel.top) return false;
                            return drawer.scrollWidth <= drawer.clientWidth && drawer.getBoundingClientRect().right <= innerWidth &&
                                [...drawer.querySelectorAll('input, select, button')].filter(el => el.offsetWidth).every(el =>
                                    el.getBoundingClientRect().left >= 0 && el.getBoundingClientRect().right <= innerWidth);
                        }
                        JS), "$value drawer fits at $width px");
                }
            }
            self::assertFalse($form->locator('[name=user]')->isVisible());
            self::assertFalse($form->locator('[name=host]')->isVisible());
            $url->fill('sqlite:scratch/app.db');
            $page->click('#dbImportUrl');
            self::assertSame('scratch/app.db',$form->locator('[name=path]')->inputValue());
            $page->click('#dbConnectionForm [value=test]');
            $page->waitForSelector('#dbConnectionStatus:has-text("Connection successful")');
            $page->click('#dbConnectionForm [value=save]');
            $page->click('#dbTableList a[title=records]');
            $page->waitForSelector('#dbGrid .databaseCellValue:text-is("Sample record")');
            self::assertSame('SELECT * FROM "records" LIMIT 25;', $page->locator('#dbSql')->inputValue());
            $page->click('#dbRunQuery');
            $page->waitForSelector('#dbQueryGrid .databaseCellValue:text-is("Sample record")');
            $page->click('#dbSchemaToggle');
            $page->waitForSelector('#dbDiagramCanvas .databaseDiagramEntityTitle:text-is("records")');
            $page->click('#dbConnectionMenuButton');
            $page->click('#dbEditConnection');
            $page->waitForSelector('#dbConnectionDialog[open]');
            self::assertTrue($engine->isDisabled());
            self::assertSame('scratch/app.db',$form->locator('[name=path]')->inputValue());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
