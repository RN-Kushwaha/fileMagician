<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;
use Tests\Client;
use Tests\SiteTest;

final class DatabaseEmptyStateTest extends SiteTest
{
    public static function modes(): iterable { yield 'clean routes' => [true]; yield 'query fallback' => [false]; }

    private function cleanRouteServer(array $settings = []): Client
    {
        if (getenv('FM_TEST_RELEASE') === '1') {
            return $this->server($settings + ['FM_TEST_ROOT'=>$this->unpack()],
                router:realpath(self::PROJECT . '/tests/Support/rewrite-router.php'));
        }
        return $this->server($settings, router:realpath(self::PROJECT . '/tools/dev-router.php'));
    }

    #[DataProvider('modes')]
    public function testEmptyCatalogWithoutSqlite(bool $clean): void
    {
        $site = $clean ? $this->cleanRouteServer(['FM_SQLITE'=>'0']) : $this->server(['FM_SQLITE'=>'0']);
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . ($clean ? 'database' : '?route=database'));
            $page->waitForSelector('#dbEmptyStatus:has-text("No database connections yet")');
            self::assertTrue($page->evaluate(<<<'JS'
                () => {
                    const root = getComputedStyle(document.documentElement);
                    const control = parseFloat(root.getPropertyValue('--toolbar-control-size'));
                    const icon = parseFloat(root.getPropertyValue('--toolbar-icon-size'));
                    return [...document.querySelectorAll('.databaseViews > button')].every(button =>
                        button.offsetHeight === control && button.querySelector('svg').getBoundingClientRect().width === icon);
                }
                JS));
            self::assertTrue($page->locator('#dbNewQuery')->isDisabled());
            self::assertTrue($page->locator('#dbSchemaToggle')->isDisabled());
            self::assertTrue($page->locator('#dbQueryView')->isHidden());
            self::assertStringContainsString('Add a MySQL, MariaDB, PostgreSQL or SQLite connection', $page->locator('#dbConnectionsStatus')->textContent());
            $page->click('#dbEmptyAdd');
            $page->waitForSelector('#dbConnectionDialog[open]');
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }

    public function testCatalogFailureAndConnectionRetry(): void
    {
        $site = $this->cleanRouteServer();
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $browser = $driver->chromium()->launch();
            $page = $browser->newPage();
            $page->addInitScript(<<<'JS'
                const originalFetch = window.fetch.bind(window);
                window.fetch = async (url, options) => {
                    if (!new URL(url, location.href).pathname.endsWith('/api/database')) return originalFetch(url, options);
                    const operation = new URLSearchParams(options.body).get('operation');
                    const state = sessionStorage.getItem('dbTest') || 'bad-catalog';
                    if (operation === 'connections') {
                        if (state === 'bad-catalog') return new Response('', {status:503});
                        if (state === 'bad-json') return new Response('', {status:200});
                        return Response.json({connections:state === 'empty' ? [] : [{id:'env-0', name:'Example', schema:'demo'}]});
                    }
                    if (operation === 'tables') return state === 'connected'
                        ? Response.json({tables:[]}) : Response.json({error:'Database unavailable.'}, {status:503});
                    return Response.json({error:'Unexpected request'}, {status:400});
                };
                JS);
            $page->goto($site->url);
            $page->locator('#inputEmail')->fill(self::EMAIL);
            $page->locator('#inputPassword')->fill($this->password);
            $page->click('[name=signin]');
            $page->goto($site->url . 'database');
            $page->waitForSelector('#dbEmptyStatus:has-text("Could not load database connections")');
            self::assertStringContainsString('HTTP 503', $page->locator('#dbConnectionsStatus')->textContent());
            self::assertFalse($page->locator('#dbEmptyAdd')->isVisible());
            self::assertTrue($page->locator('#dbNewQuery')->isDisabled());
            $page->evaluate('sessionStorage.setItem("dbTest", "bad-json")');
            $page->click('#dbEmptyRetry');
            $page->waitForSelector('#dbConnectionsStatus:has-text("invalid response")');
            self::assertFalse($page->locator('#dbEmptyAdd')->isVisible());
            $page->evaluate('sessionStorage.setItem("dbTest", "empty")');
            $page->click('#dbEmptyRetry');
            $page->waitForSelector('#dbEmptyStatus:has-text("No database connections yet")');
            $page->evaluate('sessionStorage.setItem("dbTest", "offline")');
            $page->goto($site->url . 'database?db=demo&view=query&query=1');
            $page->waitForSelector('#dbConnectionsStatus:has-text("Database unavailable")');
            self::assertTrue($page->locator('#dbNewQuery')->isDisabled());
            self::assertTrue($page->locator('#dbQueryView')->isHidden());
            $page->evaluate('sessionStorage.setItem("dbTest", "connected")');
            $page->click('#dbRetryTables');
            $page->waitForSelector('#dbQueryView:not([hidden])');
            self::assertFalse($page->locator('#dbNewQuery')->isDisabled());
            self::assertFalse($page->locator('#dbRunQuery')->isDisabled());
            self::assertSame([], $page->pageErrors());
            $browser->close();
        } finally { $driver->close(); }
    }
}
