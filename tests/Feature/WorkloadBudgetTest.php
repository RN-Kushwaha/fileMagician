<?php
declare(strict_types=1);

use Tests\Client;
use Tests\SiteTest;

/** Keep the fixture and measurement code identical for both sides of a release comparison. */
final class WorkloadBudgetTest extends SiteTest
{
    private const LIMITS = [
        // Warm median milliseconds, maximum PHP MiB including bootstrap.
        'folder'=>[350, 12], 'search'=>[800, 10], 'create'=>[750, 10], 'extract'=>[1500, 10],
    ];

    public function testWorkloads(): void
    {
        $this->seedUpdateCache($this->env['FM_STATE']);
        $site = $this->server(router:__DIR__ . '/../Support/performance-router.php');
        $site->login($this->password);
        $dir = $this->workspace . '/scratch';
        $payload = str_repeat('file', 1024);
        for ($i = 0; $i < 2500; ++$i) file_put_contents("$dir/file-$i.txt", $payload);
        $this->benchmark('folder', function () use ($site) {
            $query = ['id'=>'scratch','details'=>1,'page'=>0];
            $samples = [];
            $count = 0;
            do {
                [$sample,$page] = $this->request($site, 'get_node', $query);
                $samples[] = $sample;
                $count += count($page['files']);
                $query['snapshot'] = $page['snapshot'];
                $query['page'] = $page['next'] ?? null;
            } while ($query['page'] !== null && count($samples) < 10);
            self::assertSame(2500, $count);
            self::assertNull($query['page']);
            return $samples;
        });
        // Allow identical postings to become eligible for reuse even with second-resolution mtimes.
        $modified = filemtime("$dir/file-0.txt");
        while (time() <= $modified) usleep(20000);
        $this->benchmark('search', function () use ($site) {
            [$sample,$result] = $this->request($site, 'search_workspace', ['q'=>'absent','kind'=>'text']);
            self::assertFalse($result['limited']);
            self::assertSame([], $result['results']);
            return [$sample];
        });

        mkdir("$dir/group");
        for ($i = 0; $i < 400; ++$i) file_put_contents("$dir/group/$i.txt", $payload);
        $this->benchmark('create', function () use ($site,$dir) {
            [$sample,$result] = $this->request($site, 'compress', [
                'directory'=>'scratch','names'=>'["group"]','text'=>'group.zip',
            ]);
            self::assertSame('scratch/group.zip', $result['id']);
            $archive = new ZipArchive();
            self::assertTrue($archive->open("$dir/group.zip", ZipArchive::RDONLY));
            self::assertSame(401, $archive->numFiles);
            $archive->close();
            unlink("$dir/group.zip");
            return [$sample];
        });
        $this->remove("$dir/group");
        $this->zip("$dir/input.zip", array_fill_keys(array_map(fn($n)=>"group/$n.txt", range(0,399)), $payload));
        $this->benchmark('extract', function () use ($site,$dir,$payload) {
            [$sample,$result] = $this->request($site, 'extract', ['directory'=>'scratch','id'=>'input.zip']);
            self::assertSame('extracted', $result['success']);
            self::assertCount(402, scandir("$dir/group"));
            self::assertSame($payload, file_get_contents("$dir/group/399.txt"));
            $this->remove("$dir/group");
            return [$sample];
        });
    }

    private function request(Client $site, string $operation, array $fields): array
    {
        $file = $this->env['FM_STATE'] . '/benchmark.json';
        if (is_file($file)) unlink($file);
        $url = '?route=files&operation=' . $operation;
        $get = $operation === 'get_node';
        $handle = $site->prepare($get ? $url . '&' . http_build_query($fields) : $url, $get ? null : $fields);
        curl_setopt($handle, CURLOPT_HTTPHEADER, ['X-Benchmark: 1', 'X-CSRF-Token: ' . $site->csrf]);
        curl_setopt($handle, CURLOPT_ENCODING, 'gzip');
        $body = curl_exec($handle);
        self::assertNotFalse($body, curl_error($handle));
        self::assertSame(200, curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $operation . ' ' . substr($body,0,100));
        $metrics = json_decode(file_get_contents($file), true, flags:JSON_THROW_ON_ERROR);
        return [$metrics + ['ttfb'=>curl_getinfo($handle, CURLINFO_STARTTRANSFER_TIME)*1000,
            'elapsed'=>curl_getinfo($handle, CURLINFO_TOTAL_TIME)*1000,
            'wire'=>curl_getinfo($handle, CURLINFO_SIZE_DOWNLOAD_T),'bytes'=>strlen($body)],
            json_decode($body, true, flags:JSON_THROW_ON_ERROR)];
    }

    private function benchmark(string $name, callable $run): void
    {
        $samples = [];
        for ($i = 0; $i < 4; ++$i) {
            $requests = $run();
            $sample = $requests[0];
            $sample['firstPageMs'] = $sample['elapsed'];
            $sample['requests'] = count($requests);
            foreach (['ms','elapsed','wire','bytes'] as $key) $sample[$key] = array_sum(array_column($requests, $key));
            $sample['peak'] = max(array_column($requests, 'peak'));
            $samples[] = $sample;
        }
        $times = array_column(array_slice($samples,1), 'elapsed');
        sort($times);
        $peak = max(array_column($samples, 'peak'));
        if (getenv('FM_BENCHMARK')) {
            fwrite(STDERR, json_encode(['case'=>$name,'samples'=>$samples,'warmMedianMs'=>$times[1],
                'peakBytes'=>$peak], JSON_THROW_ON_ERROR) . "\n");
        }
        [$ms,$mib] = self::LIMITS[$name];
        foreach (['warm median ms'=>[$times[1],$ms], 'peak bytes'=>[$peak,$mib * 1048576]] as $unit=>[$value,$limit]) {
            self::assertLessThanOrEqual($limit, $value, sprintf('%s %s exceeds %d by %.2f', $name,$unit,$limit,$value-$limit));
        }
    }
}
