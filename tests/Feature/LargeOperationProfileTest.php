<?php
declare(strict_types=1);

use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Releases\Services\ReleaseStore;
use FileMagician\Modules\Releases\Services\ReleaseTree;
use FileMagician\Modules\Releases\Services\Staging;
use FileMagician\Modules\SourceControl\Services\Checkpoints;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\SiteTest;

final class LargeOperationProfileTest extends SiteTest
{
    private function timed(string $name, callable $operation): mixed
    {
        memory_reset_peak_usage();
        $memory = memory_get_usage();
        $start = hrtime(true);
        $result = $operation();
        $ms = (hrtime(true) - $start) / 1e6;
        if (getenv('FM_BENCHMARK')) {
            printf("%s %.2f ms, %d extra peak PHP bytes\n", $name, $ms, memory_get_peak_usage() - $memory);
        }
        return $result;
    }

    #[RunInSeparateProcess]
    public function testCheckpointAndReleasePasses(): void
    {
        $root = realpath($this->workspace);
        putenv("FM_ROOT=$root");
        putenv('FM_STATE=' . $this->env['FM_STATE']);
        putenv('FM_SQLITE=0');
        $workspace = new Workspace($root);
        mkdir(dirname($workspace->storage->journal()) . '/snapshots', 0700);
        $control = new Checkpoints($workspace);
        for ($i = 0; $i < 128; ++$i) {
            file_put_contents("$root/scratch/$i.txt", str_pad((string)$i, 131072, 'a'));
        }
        $status = $this->timed('SHA-256 status', $control->status(...));
        self::assertCount(128, $status['changes']);
        $this->timed('Snapshot save', fn() => $control->save('', $status['changes'], 'Initial'));
        self::assertSame([], (new Checkpoints($workspace))->status()['changes']);

        $store = new ReleaseStore($root);
        $staging = new Staging($store, new ReleaseTree($root));
        $plan = $this->timed('Live plan', $staging->plan(...));
        $id = $plan['id'];
        $this->timed('Stage including replan and verification',
            fn() => $staging->create($id, $plan['snapshot']['revision'], 'Review'));
        $stage = $store->read('stage', $id);
        $draft = $store->stagePath($stage);
        file_put_contents("$draft/scratch/0.txt", 'draft');
        file_put_contents("$draft/scratch/1.txt", 'draft');
        file_put_contents("$root/scratch/1.txt", 'other');
        $review = $this->timed('Live vs draft', fn() => $staging->compare($stage));
        self::assertSame(1, $review['conflicts']);
        self::assertSame(['scratch/0.txt'], array_keys($review['changes']));
        self::assertSame($plan['snapshot']['files']['scratch/1.txt']['hash'],
            hash_file('sha256', $store->dir . "/base-$id/" . hash('sha256', 'scratch/1.txt')));
        $staging->remove($stage);
    }

    public function testPrivateBackupVerification(): void
    {
        $site = $this->server(router:__DIR__ . '/../Support/performance-router.php');
        $site->login($this->password);
        $zip = $this->home . '/backup.zip';
        $this->zip($zip, array_fill_keys(array_map(fn($i)=>"$i.txt", range(1,128)), str_repeat('a',131072)));
        $request = $site->prepare('?route=files&operation=verify_backup', ['backup'=>new CURLFile($zip)]);
        curl_setopt($request, CURLOPT_HTTPHEADER, ['X-Benchmark: 1', 'X-CSRF-Token: ' . $site->csrf]);
        $body = curl_exec($request);
        self::assertSame(200, curl_getinfo($request, CURLINFO_RESPONSE_CODE), (string)$body);
        $result = json_decode($body, true, flags:JSON_THROW_ON_ERROR);
        self::assertSame(128, $result['files']);
        self::assertSame(16777216, $result['bytes']);
        self::assertSame([], glob($this->home . '/state/history-*/pending-*'));
        $sample = json_decode(file_get_contents($this->env['FM_STATE'] . '/benchmark.json'), true);
        if (getenv('FM_BENCHMARK')) printf("Restore and verify %.2f ms, %d peak PHP bytes\n", $sample['ms'], $sample['peak']);
        self::assertLessThan(10 * 1048576, $sample['peak']);

        // Both headers agree, but the last file's restored bytes have a different CRC.
        $bytes = file_get_contents($zip);
        foreach (["PK\x03\x04"=>14, "PK\x01\x02"=>16] as $signature => $offset) {
            $bytes = substr_replace($bytes, pack('V', 0), strrpos($bytes, $signature) + $offset, 4);
        }
        file_put_contents($zip, $bytes);
        $site->request('?route=files&operation=verify_backup', ['backup'=>new CURLFile($zip)], 400);
        copy($zip, $this->workspace . '/scratch/bad.zip');
        $site->files('extract', ['directory'=>'scratch', 'id'=>'bad.zip'], 400);
        self::assertSame(['.', '..', 'bad.zip'], scandir($this->workspace . '/scratch'));
        self::assertSame([], glob($this->home . '/state/history-*/archive.jsonl'));
        self::assertSame([], glob($this->home . '/state/history-*/pending-*'));
    }
}
