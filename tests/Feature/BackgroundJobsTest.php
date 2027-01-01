<?php
declare(strict_types=1);

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use Tests\SiteTest;

require_once __DIR__ . '/../../tools/bundle.php';

final class BackgroundJobsTest extends SiteTest
{
    private function runJob(array $args, int $expected = 0): string
    {
        // No external checks or real delivery in scheduler tests.
        $process = proc_open([PHP_BINARY, '-d', 'disable_functions=curl_init', ...$args],
            [1=>['pipe','w'], 2=>['redirect',1]], $pipes, $this->home, $this->env + ['FM_MAIL_MODE'=>'capture']);
        self::assertIsResource($process);
        stream_set_blocking($pipes[1], false);
        $output = '';
        $until = microtime(true) + 5;
        while (proc_get_status($process)['running']) {
            $output .= stream_get_contents($pipes[1]);
            if (microtime(true) >= $until) {
                proc_terminate($process);
                proc_close($process);
                self::fail('Scheduler blocked on an existing run.');
            }
            usleep(10000);
        }
        $output .= stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame($expected, proc_close($process), $output);
        return trim($output);
    }

    public function testScheduledChecksSkipBusyAndFreshCachesAndRecordFailures(): void
    {
        if (getenv('FM_TEST_RELEASE') === '1') $this->unpack();
        $args = [$this->root . '/index.php', '--check-updates'];
        $state = $this->env['FM_STATE'];
        $this->seedUpdateCache($state);
        $lock = fopen($state . '/update-check.lock', 'c+b');
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            self::assertSame('Update check already running.', $this->runJob($args));
        } finally {
            fclose($lock);
        }
        $path = $state . '/update-check.json';
        $old = time() - 3600;
        $cache = ['tag'=>'v0.1.0', 'attemptedAt'=>$old, 'checkedAt'=>$old];
        file_put_contents($path, json_encode($cache));
        self::assertSame('Update check not due.', $this->runJob($args));
        $cache['attemptedAt'] -= 86400;
        $cache['checkedAt'] -= 86400;
        file_put_contents($path, json_encode($cache));
        self::assertStringContainsString('Update check failed', $this->runJob($args, 1));
        $result = json_decode(file_get_contents($path), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame($cache['tag'], $result['tag']);
        self::assertSame($cache['checkedAt'], $result['checkedAt']);
        self::assertGreaterThan($old, $result['attemptedAt']);
        self::assertSame('Update check not due.', $this->runJob($args));
    }

    public function testStandaloneCronSkipsOverlapThenResumesInBatches(): void
    {
        $root = $this->home . '/public_html';
        mkdir($root, 0700);
        file_put_contents($root . '/forms.php', (new Bundle())->receiver());
        $args = [$root . '/forms.php', 'cron', $root];
        $dir = FormStorage::directory(realpath($root), realpath($root));
        Connections::update($dir, ['execution'=>'cron']);
        $queue = new DeliveryQueue($dir);
        for ($i = 0; $i < 7; ++$i) {
            $queue->enqueue('user@example.invalid', "Example $i", 'Test', '', '', false, captureOnly:true);
        }
        $lock = fopen($dir . '/scheduler.lock', 'c+b');
        self::assertTrue(flock($lock, LOCK_EX));
        try {
            $this->runJob($args);
            self::assertNull($queue->summary()['scheduler']);
        } finally {
            fclose($lock);
        }
        foreach ([5,7,7] as $expected) {
            $this->runJob($args);
            $jobs = $queue->summary()['jobs'];
            self::assertCount(7, $jobs);
            self::assertSame($expected, array_count_values(array_column($jobs, 'state'))['captured'] ?? 0);
            self::assertSame($expected, array_sum(array_column($jobs, 'attempts')));
        }
    }
}
