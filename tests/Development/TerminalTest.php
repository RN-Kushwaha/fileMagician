<?php
declare(strict_types=1);

/** Exercise a local PTY through the development launcher and the browser. */
use Playwright\Configuration\PlaywrightConfig;
use Playwright\Page\PageInterface;
use Playwright\PlaywrightFactory;
use Tests\Client;
use Tests\SiteTest;

final class TerminalTest extends SiteTest
{
    public function testLocalSystemTerminal(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $log = $this->home . '/development.log';
        $env = $this->env + [
            'FM_DEV_PORT'=>explode(':', $address)[1],
            'FM_DEV_TERMINAL'=>'1',
            'FM_TERMINAL_URL'=>'http://localhost:7681/',
        ] + getenv();
        $server = proc_open(['node','tools/dev.mjs'],
            [0=>['file','/dev/null','r'], 1=>['file',$log,'a'], 2=>['file',$log,'a']], $pipes, realpath(self::PROJECT), $env);
        self::assertIsResource($server);
        try {
            for ($i = 0; $i < 240 && !str_contains(file_get_contents($log), 'Development Server'); $i++) {
                if (!proc_get_status($server)['running']) break;
                usleep(50000);
            }
            self::assertStringContainsString('Development Server', file_get_contents($log));
            $site = new Client('http://' . $address . '/');
            $site->request('_dev/terminal-auth', [], 404);
            self::assertStringNotContainsString('id="systemMode"', $site->request('login'));
            $home = $site->login($this->password, 'login');
            self::assertSame(1, preg_match('/data-port="([1-9]\d+)"/', $home, $match), file_get_contents($log));
            self::assertStringContainsString('ws://127.0.0.1:' . $match[1], $site->headers['content-security-policy']);
            $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
            try {
                $browser = $driver->chromium()->launch();
                $page = $browser->newPage();
                $page->goto($site->url);
                $page->waitForSelector('#inputEmail');
                $page->goto($site->url . 'login.php');
                $page->click('#notFoundBack');
                $page->waitForSelector('#inputEmail');
                $page->goto($site->url . 'missing/page');
                $page->click('.notFoundActions a[href="/"]');
                $page->waitForSelector('#inputEmail');
                $page->locator('#inputEmail')->fill(self::EMAIL);
                self::assertSame($site->url . 'login?back=.%2F', $page->url());
                $page->locator('#inputPassword')->fill($this->password);
                $page->click('[name=signin]');
                $port = (int) $match[1];
                $result = $page->evaluate(<<<'JS'
port => new Promise(resolve => {
    const socket = new WebSocket('ws://127.0.0.1:' + port + '/terminal');
    socket.onopen = () => socket.send(JSON.stringify({type:'start',cols:80,rows:24,token:'0'.repeat(64)}));
    socket.onmessage = () => resolve(-1);
    socket.onclose = event => resolve(event.code);
})
JS, $port);
                self::assertSame(1008, $result, 'A signed-in socket still needs the correct CSRF token.');
                $page->click('#consoleButton')->click('#systemMode');
                $screen = '.focused .workspaceScreen:visible';
                $this->verifyShell($page, $screen);
                // Check presence only. The credential must never be printed to the terminal.
                $page->keyboard()->type("php -r \"echo 'private-config-'.(int)(getenv('FM_PASSWORD_HASH')===false);\"");
                $page->keyboard()->press('Enter');
                $page->waitForSelector($screen . ' .xterm-rows:has-text("private-config-1")');
                $page->click('#terminalFontUp');
                $page->waitForFunction("getComputedStyle(document.querySelector('.focused .workspaceScreen:not([hidden]) .xterm-rows')).fontSize === '15px'");
                $page->click('#splitRight');
                $this->verifyShell($page, $screen);
                self::assertSame('15px', $page->evaluate("getComputedStyle(document.querySelector('.focused .workspaceScreen:not([hidden]) .xterm-rows')).fontSize"));
                $page->keyboard()->type('exit');
                $page->keyboard()->press('Enter');
                $page->waitForSelector('.focused .xterm-rows:has-text("Press Enter to reconnect")');
                $page->keyboard()->press('Enter');
                $this->verifyShell($page, $screen);
                $page->click('#closeConsole');
                $page->waitForSelector('#console', ['state'=>'hidden']);
                self::assertSame([], $page->pageErrors());
                $browser->close();
            } catch (Throwable $error) {
                self::fail($error->getMessage() . "\n" . file_get_contents($log));
            } finally {
                $driver->close();
            }
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    private function verifyShell(PageInterface $page, string $screen): void
    {
        $page->waitForSelector($screen . ' .xterm-cursor');
        $page->waitForFunction(<<<'JS'
() => {
    const line = document.querySelector('.focused .workspaceScreen:not([hidden]) .xterm-rows')?.textContent.trim();
    return !!line && !line.includes('Connecting to local shell') && !line.includes('Press Enter to reconnect');
}
JS);
        // Assert on command results distinct from the echoed input.
        $page->keyboard()->type("git --version && pwd");
        $page->keyboard()->press('Enter');
        $page->waitForSelector($screen . ' .xterm-rows:has-text("git version ")');
        $page->waitForSelector($screen . ' .xterm-rows:has-text("' . realpath($this->workspace) . '")');
    }
}
