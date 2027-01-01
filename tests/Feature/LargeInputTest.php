<?php
declare(strict_types=1);

use FileMagician\Core\Http\JsonBudget;
use FileMagician\Modules\Archives\Services\ArchiveExtractor;
use FileMagician\Modules\Archives\Services\ArchiveTransfer;
use FileMagician\Modules\Archives\Services\ZipCreator;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Images\Services\Images;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\SiteTest;

#[RunTestsInSeparateProcesses]
final class LargeInputTest extends SiteTest
{
    private Workspace $fs;
    private string $dir;
    private string $history;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('FM_ROOT=' . $this->workspace);
        putenv('FM_STATE=' . $this->env['FM_STATE']);
        putenv('FM_SQLITE=0');
        $this->fs = new Workspace($this->workspace);
        $this->dir = $this->workspace . '/scratch';
        $this->history = dirname($this->fs->storage->journal());
    }

    private function sparse(string $name, int $bytes): void
    {
        $file = fopen("$this->dir/$name", 'xb');
        self::assertTrue(ftruncate($file, $bytes));
        fclose($file);
    }

    private function rejected(int $code, callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected rejection.');
        } catch (RuntimeException $error) {
            self::assertSame($code, $error->getCode(), $error->getMessage());
        }
        self::assertSame([], glob("$this->history/pending-*"));
        self::assertFileDoesNotExist($this->fs->storage->journal());
        self::assertFileDoesNotExist($this->env['FM_STATE'] . '/.download-backup.tmp');
    }

    private function bounded(string $case, int $mib, callable $operation): mixed
    {
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $result = $operation();
        $extra = memory_get_peak_usage() - $base;
        if (getenv('FM_BENCHMARK')) printf("%s %d extra peak PHP bytes\n", $case, $extra);
        self::assertLessThan($mib * 1048576, $extra, $case);
        return $result;
    }

    public function testLargeZipAndMidStreamCancellation(): void
    {
        $large = "$this->dir/large.txt";
        $this->sparse('large.txt', 32 * 1048576);
        $digest = hash_file('sha256', $large);
        file_put_contents("$this->dir/small.txt", 'first');
        $selection = '["small.txt","large.txt"]';
        $checks = 0;
        $stop = new ArchiveTransfer(static function () use (&$checks) { return ++$checks >= 5; });
        $this->rejected(409, fn() => (new ZipCreator($this->fs, $stop))->create('scratch', 'cancel.zip', $selection));
        self::assertFileDoesNotExist("$this->dir/cancel.zip");

        $this->bounded('ZIP creation', 2, fn() => (new ZipCreator($this->fs))->create('scratch', 'input.zip', $selection));
        unlink($large);
        unlink("$this->dir/small.txt");
        $partial = false;
        $stop = new ArchiveTransfer(function () use (&$partial) {
            if (!is_file("$this->dir/small.txt")) return false;
            foreach (glob("$this->history/pending-*") as $file) {
                clearstatcache(true, $file);
                if (filesize($file) >= 1048576) return $partial = true;
            }
            return false;
        });
        $this->rejected(409, fn() => (new ArchiveExtractor($this->fs, $stop))->extract('scratch', 'input.zip'));
        self::assertTrue($partial);
        self::assertFileDoesNotExist($large);
        self::assertFileDoesNotExist("$this->dir/small.txt");
        $this->bounded('ZIP extraction', 2, fn() => (new ArchiveExtractor($this->fs))->extract('scratch', 'input.zip'));
        self::assertSame($digest, hash_file('sha256', $large));
        self::assertSame('first', file_get_contents("$this->dir/small.txt"));
    }

    public function testArchiveLimitsAndCleanup(): void
    {
        $this->sparse('oversize.txt', ArchiveTransfer::BYTES + 1);
        $this->rejected(413, fn() => (new ZipCreator($this->fs))->create('scratch', 'big.zip', '["oversize.txt"]'));
        self::assertFileDoesNotExist("$this->dir/big.zip");
        unlink("$this->dir/oversize.txt");
        $this->sparse('oversize.zip', ArchiveTransfer::ZIP_BYTES + 1);
        $extract = fn($name) => (new ArchiveExtractor($this->fs))->extract('scratch', $name);
        $this->rejected(413, fn() => $extract('oversize.zip'));
        $this->zip("$this->dir/many.zip", array_fill_keys(array_map(fn($i)=>"$i.txt", range(0,5000)), ''));
        $this->rejected(413, fn() => $extract('many.zip'));
        self::assertFileDoesNotExist("$this->dir/0.txt");

        // Oversized declared length must fail before the entry stream can expand.
        $this->zip("$this->dir/declared.zip", ['partial/first.txt'=>'a','second.txt'=>'b']);
        $path = "$this->dir/declared.zip";
        $bytes = file_get_contents($path);
        foreach (["PK\x03\x04"=>22, "PK\x01\x02"=>24] as $signature => $offset) {
            $bytes = substr_replace($bytes, pack('V', ArchiveTransfer::BYTES), strrpos($bytes, $signature) + $offset, 4);
        }
        file_put_contents($path, $bytes);
        $this->rejected(413, fn() => $extract('declared.zip'));
        self::assertDirectoryDoesNotExist("$this->dir/partial");
        self::assertFileDoesNotExist("$this->dir/second.txt");
    }

    public function testZipDirectoryAndStreamBounds(): void
    {
        $path = "$this->dir/headers.zip";
        $this->zip($path, ['one.txt'=>'one']);
        $zip = file_get_contents($path);
        $end = strrpos($zip, "PK\x05\x06");
        $transfer = new ArchiveTransfer();
        $open = fn() => $transfer->openZip($path);
        file_put_contents($path, substr_replace($zip, pack('V', 16777217), $end + 12, 4));
        $this->rejected(413, $open);
        $locator = "PK\x06\x07" . pack('VPV', 0, $end, 1);
        $record = "PK\x06\x06" . pack('PvvVVPPPP', 44, 45, 45, 0, 0, 5001, 5001, 53, 40);
        file_put_contents($path, substr_replace($zip, $record . $locator, $end, 0));
        $this->rejected(413, $open);
        file_put_contents($path, 'bad');
        $this->rejected(400, $open);
        foreach ([0,2] as $declared) {
            $input = fopen('php://memory', 'w+b');
            $output = fopen('php://memory', 'w+b');
            fwrite($input, 'x');
            rewind($input);
            $this->rejected(400, fn() => $transfer->copy($input, $output, $declared));
            fclose($input);
            fclose($output);
        }
    }

    public function testImageBoundariesAndStrictDecoding(): void
    {
        $path = "$this->dir/sample.png";
        $png = file_get_contents(self::PROJECT . '/public/images/logo.png');
        file_put_contents($path, $png);
        $before = hash('sha256', $png);
        $input = str_pad($png, 16777216, "\0");
        $digest = hash('sha256', $input);
        $url = 'data:image/png;base64,' . base64_encode($input);
        unset($input);
        $save = fn($data) => Images::save($this->fs, 'scratch/sample.png', $data, $before);
        $this->rejected(415, fn() => $save(substr_replace($url, '=', 65550, 1)));
        $this->rejected(413, fn() => $save(substr($url, 0, -2) . 'AA'));
        self::assertSame($before, hash_file('sha256', $path));
        $saved = $this->bounded('16 MiB image save', 34, fn() => $save($url));
        self::assertSame($digest, $saved['revision']);
        self::assertSame($digest, hash_file('sha256', $path));
        self::assertTrue(Images::exceedsLimits([4001,3000]));
        self::assertTrue(Images::exceedsLimits([8193,1]));
        JsonBudget::check(json_encode([str_repeat('",[{', 10000)]), 1);
        $this->rejected(413, fn() => JsonBudget::check('[' . str_repeat('[],', 50000) . '[]]', 50000));
    }

    public function testStableThumbnailAndSameSizeExternalReplacement(): void
    {
        if (!extension_loaded('gd')) self::markTestSkipped('Optional GD unavailable.');
        $path = "$this->dir/padded.png";
        $write = static function (int $color) use ($path) {
            $source = imagecreatetruecolor(100,100);
            imagefill($source,0,0,$color);
            imagepng($source,$path);
            $file = fopen($path, 'r+b');
            ftruncate($file, 8 * 1048576);
            fclose($file);
            touch($path, 100);
            clearstatcache(true,$path);
        };
        $preview = static function () use ($path) {
            ob_start();
            try {
                Images::thumbnail($path, Images::inspect($path));
                return ob_get_contents();
            } finally { ob_end_clean(); }
        };
        $write(0);
        // A preview created before timestamps settle must become eligible for
        // fast hits once a full read confirms the same digest.
        touch($path, time() + 60);
        $first = $preview();
        $slot = glob($this->env['FM_STATE'] . '/thumb-??')[0];
        $unstable = file_get_contents($slot);
        touch($path, 100);
        clearstatcache(true, $path);
        while (time() <= filectime($path)) usleep(20000);
        self::assertSame($first, $preview());
        self::assertNotSame($unstable, file_get_contents($slot), 'Stable fingerprint was not saved.');
        $samples = [];
        for ($i=0; $i<5; ++$i) {
            $start = hrtime(true);
            self::assertSame($first,$preview());
            $samples[] = (hrtime(true)-$start)/1e6;
        }
        sort($samples);
        if (getenv('FM_BENCHMARK')) printf("8 MiB thumbnail warm median %.3f ms\n",$samples[2]);
        $write(0xff0000);
        $second = $preview();
        self::assertNotSame($first,$second);
        $write(0x00ff00);
        self::assertNotSame($second,$preview());
    }

    public function testTwelveMegapixelPreviewRespectsWorkerBudget(): void
    {
        if (!extension_loaded('gd')) self::markTestSkipped('Optional GD unavailable.');
        define('FM_PUBLIC', self::PROJECT . '/public');
        require self::PROJECT . '/src/Core/Http/functions.php';
        $path = "$this->dir/test.jpg";
        $source = imagecreatetruecolor(4000, 3000);
        imagejpeg($source, $path);
        unset($source);
        $image = Images::inspect($path);
        self::assertSame(4000, $image['width']);
        $preview = static function () use ($path, $image) {
            ob_start();
            try {
                Images::thumbnail($path, $image);
                return ob_get_contents();
            } finally { ob_end_clean(); }
        };
        $limit = ini_set('memory_limit', (string)(memory_get_usage(true) + 16777216));
        try {
            self::assertSame('', $preview());
            self::assertSame(413, http_response_code());
            self::assertSame([], glob($this->env['FM_STATE'] . '/thumb-??'));
        } finally {
            ini_set('memory_limit', $limit);
            http_response_code(200);
        }
        $result = $this->bounded('12 MP preview', 64, $preview);
        self::assertSame([80,60], array_slice(getimagesizefromstring($result), 0, 2));
        self::assertSame($result, $this->bounded('Cached preview', 1, $preview));
    }
}
