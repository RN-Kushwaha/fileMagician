<?php
declare(strict_types=1);

/**
 * Run the same-origin smoke page in Safari's isolated WebDriver session. Release
 * the session before removing the disposable site.
 */
use Tests\SiteTest;

final class NativeSafariTest extends SiteTest
{
    public function testNativeSafari(): void
    {
        if (PHP_OS_FAMILY !== 'Darwin') self::markTestSkipped('Requires Safari on macOS.');
        $app = $this->unpack();
        file_put_contents($this->workspace . '/example.txt', 'initial');
        copy(self::PROJECT . '/tests/Fixtures/crop-sample.png', $this->workspace . '/example.png');

        // Only the disposable smoke page can submit its report.
        $token = bin2hex(random_bytes(24));
        $router = $this->home . '/router.php';
        file_put_contents($router, str_replace('TOKEN', $token, <<<'ROUTER'
<?php
if ($_SERVER['REQUEST_URI'] !== '/TOKEN') return false;
header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    file_put_contents(__DIR__ . '/report.tmp', file_get_contents('php://input', false, null, 0, 4096));
    rename(__DIR__ . '/report.tmp', __DIR__ . '/report.json');
    exit;
}
readfile(__DIR__ . '/check.html');
ROUTER));
        $page = str_replace(['TEST_EMAIL', 'TEST_PASSWORD'], [self::EMAIL, $this->password],
            file_get_contents(__DIR__ . '/check.html'));
        file_put_contents($this->home . '/check.html', $page);
        $site = $this->server(router: $router);
        $result = $this->runSmokePage($site->url . $token);
        self::assertMatchesRegularExpression('~Version/[^ ]+ .*Safari/~', $result['browser']);
        self::assertTrue($result['success'], $result['error'] ?? '');
        self::assertSame('Safari save', file_get_contents($this->workspace . '/example.txt'));
        self::assertFileExists($this->workspace . '/created.txt');
        self::assertSame([36,230], array_slice(getimagesize($this->workspace . '/example.png'),0,2));
        $project = json_decode(file_get_contents($this->workspace . '/example.fm.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('Safari', $project['layers'][1]['text']);
    }

    private function runSmokePage(string $url): array
    {
        self::assertTrue(is_executable('/usr/bin/safaridriver'), 'Safari WebDriver is unavailable.');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket, 'Could not allocate a local WebDriver port.');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = substr(strrchr($address, ':'), 1);
        $driver = 'http://' . $address;
        $log = $this->home . '/safaridriver.log';
        $process = proc_open(['/usr/bin/safaridriver', '--port', $port],
            [0=>['file','/dev/null','r'], 1=>['file',$log,'a'], 2=>['file',$log,'a']], $pipes);
        self::assertIsResource($process);

        $session = null;
        try {
            $status = null;
            for ($i = 0; $i < 100 && proc_get_status($process)['running']; $i++) {
                $status = self::driverRequest('GET', $driver . '/status', timeout: 1);
                if (isset($status['value']['ready'])) break;
                usleep(50000);
            }
            self::assertTrue($status['value']['ready'] ?? false,
                'Safari WebDriver did not start. ' . ($status['value']['message'] ?? file_get_contents($log)));
            $response = self::driverRequest('POST', $driver . '/session', [
                'capabilities'=>['alwaysMatch'=>['browserName'=>'safari']],
            ]);
            $id = $response['value']['sessionId'] ?? null;
            self::assertNotEmpty($id, $response['value']['message'] ?? 'Could not start an isolated Safari session.');
            $session = $driver . '/session/' . rawurlencode($id);
            $response = self::driverRequest('POST', $session . '/url', ['url'=>$url]);
            self::assertArrayHasKey('value', $response ?? [], 'Could not open the smoke page in Safari.');
            self::assertNull($response['value'], $response['value']['message'] ?? 'Could not open the smoke page in Safari.');
            $report = $this->home . '/report.json';
            for ($i = 0; $i < 450 && !is_file($report); ++$i) usleep(100000);
            self::assertFileExists($report, 'No report received from Safari within 45 seconds.');
            $result = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            $closed = $session === null ? null : self::driverRequest('DELETE', $session);
            proc_terminate($process);
            proc_close($process);
        }
        self::assertArrayHasKey('value', $closed ?? [], 'Safari WebDriver did not confirm session cleanup.');
        self::assertNull($closed['value'], $closed['value']['message'] ?? 'Could not close the Safari test session.');
        return $result;
    }

    private static function driverRequest(string $method, string $url, ?array $data = null, int $timeout = 15): ?array
    {
        $request = curl_init($url);
        curl_setopt_array($request, [
            CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_TIMEOUT=>$timeout, CURLOPT_PROXY=>'',
        ]);
        if ($data !== null) {
            curl_setopt($request, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($request, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($request);
        return is_string($body) ? json_decode($body, true) : null;
    }
}
