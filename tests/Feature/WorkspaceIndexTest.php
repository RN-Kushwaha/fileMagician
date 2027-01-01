<?php
declare(strict_types=1);

use FileMagician\Core\Storage\MetadataIndex;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Files\Services\WorkspaceSearch;
use FileMagician\Modules\SourceControl\Services\Checkpoints;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\SiteTest;

#[RunTestsInSeparateProcesses]
final class WorkspaceIndexTest extends SiteTest
{
    private Workspace $fs;
    private Checkpoints $control;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('FM_ROOT=' . $this->workspace);
        putenv('FM_STATE=' . $this->env['FM_STATE']);
        putenv('FM_SQLITE=0');
        $this->fs = new Workspace($this->workspace);
        $history = dirname($this->fs->storage->journal());
        mkdir("$history/snapshots", 0700);
        file_put_contents("$history/retained", 'history');
        $this->control = new Checkpoints($this->fs);
    }

    private function runScan(string $case, string $mode): array
    {
        clearstatcache(true);
        putenv('FM_METADATA_INDEX=' . (int)($mode === 'sqlite'));
        return match ($case) {
            'search' => (new WorkspaceSearch($this->fs))->search('needle', true, fresh:$mode === 'fresh'),
            'usage' => $this->fs->storage->usage(MetadataIndex::open($this->fs->path('/'), 'usage')),
            'status' => $this->control->status(),
        };
    }

    private function parity(): void
    {
        foreach (['search','usage','status'] as $case) {
            self::assertSame($this->runScan($case, 'fresh'), $this->runScan($case, 'sqlite'), $case);
        }
    }

    private function stable(): void
    {
        $now = time();
        while (time() === $now) usleep(20000);
    }

    public function testExternalChangesAndCacheRecovery(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite unavailable.');
        putenv('FM_SQLITE=1');
        $dir = $this->workspace . '/scratch';
        $file = "$dir/article.txt";
        file_put_contents($file, 'needle');
        file_put_contents("$dir/other.txt", 'needle');
        $this->stable();
        $this->parity();
        $slots = glob($this->env['FM_STATE'] . '/metadata-*.sqlite');
        self::assertCount(3, $slots);
        foreach ($slots as $slot) {
            self::assertSame(0600, fileperms($slot) & 0777);
            self::assertGreaterThanOrEqual(2, (new PDO("sqlite:$slot"))->query('SELECT count(*) FROM entries')->fetchColumn());
            $bytes = file_get_contents($slot);
            self::assertStringNotContainsString('article.txt', $bytes);
            self::assertStringNotContainsString('needle', $bytes);
            copy($slot, "$slot.old");
        }
        $this->parity();
        $review = $this->runScan('status', 'sqlite');
        $time = filemtime($file);
        file_put_contents($file, 'absent');
        touch($file, $time);
        $this->parity();
        try {
            $this->control->save('', $review['changes'], 'Stale');
            self::fail('A stale review must not publish.');
        } catch (RuntimeException $error) {
            self::assertSame(409, $error->getCode());
        }
        rename("$dir/other.txt", "$dir/moved.txt");
        $this->parity();
        file_put_contents("$dir/.filemagicianignore", "moved.txt\n");
        $this->parity();
        self::assertSame([], $this->runScan('search', 'sqlite')['results']);
        unlink("$dir/.filemagicianignore");
        $this->stable();
        $this->parity();
        chmod("$dir/moved.txt", 0000);
        try {
            self::assertSame($this->runScan('search', 'fresh'), $this->runScan('search', 'sqlite'));
            self::assertSame($this->runScan('usage', 'fresh'), $this->runScan('usage', 'sqlite'));
            if (!is_readable("$dir/moved.txt")) {
                self::assertSame([], $this->runScan('search', 'sqlite')['results']);
                foreach (['fresh','sqlite'] as $mode) {
                    try {
                        $this->runScan('status', $mode);
                        self::fail('Unreadable content must not return a cached digest.');
                    } catch (RuntimeException $error) {
                        self::assertSame('Could not read workspace file.', $error->getMessage());
                    }
                }
            }
        } finally {
            chmod("$dir/moved.txt", 0600);
        }
        chmod($file, 0400);
        $this->parity();
        unlink($file);
        symlink($this->home, $file);
        $this->parity();
        unlink($file);
        file_put_contents("$dir/added.txt", 'needle');
        $this->stable();
        foreach ($slots as $slot) copy("$slot.old", $slot);
        $this->parity();
        foreach ($slots as $slot) (new PDO("sqlite:$slot"))->exec("UPDATE entries SET value='damaged'");
        $this->parity();
        foreach ($slots as $slot) file_put_contents($slot, 'not a database');
        $this->parity();
        foreach ($slots as $slot) {
            $db = new PDO("sqlite:$slot");
            self::assertSame('ok', $db->query('PRAGMA integrity_check')->fetchColumn());
            self::assertGreaterThanOrEqual(2, $db->query('SELECT count(*) FROM entries')->fetchColumn());
        }
    }

    public function testBusyOrLinkedCacheFallsBackWithoutTouchingOtherFiles(): void
    {
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite unavailable.');
        putenv('FM_SQLITE=1');
        file_put_contents($this->workspace . '/scratch/sample.txt', 'needle');
        $this->parity();
        $slot = glob($this->env['FM_STATE'] . '/metadata-status-*.sqlite')[0];
        $lock = fopen(substr($slot, 0, -7) . '.lock', 'rb');
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->parity();
        } finally {
            fclose($lock);
        }
        $other = $this->home . '/other';
        file_put_contents($other, 'untouched');
        symlink($other, $slot . '-journal');
        $this->parity();
        self::assertSame('untouched', file_get_contents($other));
        self::assertTrue(is_link($slot . '-journal'));
    }

    public function testFileOnlyFallback(): void
    {
        file_put_contents($this->workspace . '/scratch/a.txt', 'needle');
        $this->parity();
        self::assertSame([], glob($this->env['FM_STATE'] . '/metadata-*'));
    }

    public function testTextSearchSkipsStableMediaFoldersButChargesTheirScanBudget(): void
    {
        $dir = $this->workspace . '/scratch/media';
        mkdir($dir);
        $count = getenv('FM_BENCHMARK') ? 2000 : 32;
        for ($i = 0; $i < $count; ++$i) file_put_contents("$dir/$i.jpg", 'needle');
        $this->stable();
        putenv('FM_SQLITE=1');
        $modes = extension_loaded('pdo_sqlite') ? ['file','sqlite'] : ['file'];
        $compare = function () use ($modes) {
            $fresh = $this->runScan('search', 'fresh');
            foreach ($modes as $mode) self::assertSame($fresh, $this->runScan('search', $mode));
            return $fresh;
        };
        self::assertSame([], $compare()['results']);
        if (getenv('FM_BENCHMARK')) {
            foreach (['fresh', ...$modes] as $mode) {
                $times = [];
                for ($i = 0; $i < 5; ++$i) {
                    $start = hrtime(true);
                    self::assertSame([], $this->runScan('search', $mode)['results']);
                    $times[] = (hrtime(true) - $start) / 1e6;
                }
                sort($times);
                printf("media folder %s %.2f ms\n", $mode, $times[2]);
            }
        }
        $slots = glob($this->env['FM_STATE'] . '/search-?');
        self::assertCount(1, $slots);
        $cache = file_get_contents($slots[0]);
        self::assertStringContainsString('"nonTextFiles":' . $count, $cache);
        self::assertStringNotContainsString('media', $cache);
        self::assertCount(1, (new WorkspaceSearch($this->fs))->search('media/1.jpg', false)['results']);
        $time = filemtime($dir);
        rename("$dir/1.jpg", "$dir/found.txt");
        touch($dir, $time);
        self::assertCount(1, $compare()['results']);
        file_put_contents("$dir/.filemagicianignore", "found.txt\n");
        self::assertSame([], $compare()['results']);
        $this->stable();
        $compare();
        unlink("$dir/.filemagicianignore");
        mkdir("$dir/nested");
        file_put_contents("$dir/nested/another.txt", 'needle');
        self::assertCount(2, $compare()['results']);
        if (getenv('FM_BENCHMARK')) {
            foreach (['more','last'] as $name) {
                mkdir("$dir/$name");
                for ($i = 0; $i < 1550; ++$i) touch("$dir/$name/$i.jpg");
            }
            $this->stable();
            self::assertTrue($compare()['limited']);
            self::assertTrue($compare()['limited']);
        }
    }

    public function testScanCosts(): void
    {
        if (!getenv('FM_BENCHMARK')) self::markTestSkipped('Run with make benchmark.');
        if (!extension_loaded('pdo_sqlite')) self::markTestSkipped('Optional SQLite unavailable.');
        putenv('FM_SQLITE=1');
        $dir = $this->workspace . '/scratch';
        for ($i = 0; $i < 2000; ++$i) {
            file_put_contents("$dir/$i.txt", str_pad($i % 100 ? '' : 'needle', 8192, 'x'));
        }
        $this->stable();
        foreach (['initial','repeat','update','rebuild'] as $phase) {
            if ($phase === 'update') {
                for ($i = 0; $i < 100; ++$i) file_put_contents("$dir/$i.txt", "new $i");
                $this->stable();
            }
            if ($phase === 'rebuild') {
                foreach (['metadata-*.sqlite','search-?'] as $pattern) {
                    foreach (glob($this->env['FM_STATE'] . "/$pattern") as $file) unlink($file);
                }
            }
            foreach (['search','usage','status'] as $case) {
                $reference = null;
                foreach ($case === 'search' ? ['fresh','file','sqlite'] : ['fresh','sqlite'] as $mode) {
                    $times = [];
                    $peak = 0;
                    for ($i = 0; $i < ($phase === 'repeat' ? 5 : 1); ++$i) {
                        memory_reset_peak_usage();
                        $base = memory_get_usage();
                        $start = hrtime(true);
                        $result = $this->runScan($case, $mode);
                        $times[] = (hrtime(true) - $start) / 1e6;
                        $peak = max($peak, memory_get_peak_usage() - $base);
                        $reference ??= $result;
                        self::assertSame($reference, $result);
                        unset($result);
                    }
                    sort($times);
                    printf("%s %s %s %.2f ms, %d extra peak PHP bytes\n", $phase,$case,$mode,$times[intdiv(count($times),2)],$peak);
                }
            }
        }
    }
}
