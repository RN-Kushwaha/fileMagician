<?php
declare(strict_types=1);

use Tests\Client;
use Tests\SiteTest;

final class WorkspaceContentionTest extends SiteTest
{
    public function testPrivateCopiesAllowReadersOnBothLocks(): void
    {
        file_put_contents($this->workspace . '/scratch/test.txt', 'original');
        $client = $this->signedIn();
        $config = fopen($this->env['FM_STATE'] . '/workspace-config.lock', 'c+b');
        $files = fopen($this->env['FM_STATE'] . '/workspace.lock', 'c+b');
        try {
            self::assertTrue(flock($config, LOCK_SH));
            self::assertTrue(flock($files, LOCK_SH));
            $post = function (string $url, array $fields) use ($client) {
                $request = $client->prepare($url, $fields);
                curl_setopt($request, CURLOPT_TIMEOUT, 4);
                $body = curl_exec($request);
                self::assertNotFalse($body, $url . ' blocked by another reader. ' . curl_error($request));
                self::assertSame(200, curl_getinfo($request, CURLINFO_RESPONSE_CODE), substr($body,0,100));
                return $body;
            };
            $plan = json_decode($post('?route=releaseApi', ['action'=>'plan']), true, flags:JSON_THROW_ON_ERROR);
            $created = $post('?route=releaseApi', ['action'=>'create','name'=>'Draft',
                'id'=>$plan['id'],'revision'=>$plan['revision']]);
            self::assertSame($plan['id'], json_decode($created,true)['id']);
            $temporary = $this->env['FM_STATE'] . '/.download-backup.tmp';
            file_put_contents($temporary, 'interrupted');
            $zip = $post('?route=files&operation=download_backup', []);
            self::assertStringStartsWith('PK', $zip);
            self::assertFileDoesNotExist($temporary);
        } finally {
            fclose($files);
            fclose($config);
        }
        self::assertSame('original', file_get_contents($this->workspace . '/scratch/test.txt'));
        self::assertSame([], glob($this->env['FM_STATE'] . '/history-*/pending-*'));
    }

    public function testConcurrentCopiesShareOneRemainingSlot(): void
    {
        $url = '?route=releaseApi';
        $create = static function (Client $site) use ($url): CurlHandle {
            $plan = json_decode($site->request($url, ['action'=>'plan']),true,flags:JSON_THROW_ON_ERROR);
            return $site->prepare($url, ['action'=>'create','name'=>'Copy',
                'id'=>$plan['id'],'revision'=>$plan['revision']]);
        };
        $left = $this->signedIn();
        $right = $this->signedIn();
        file_put_contents($this->workspace . '/scratch/file.txt','snapshot');
        for ($i = 0; $i < 4; ++$i) {
            $handle = $create($left);
            self::assertNotFalse(curl_exec($handle));
            self::assertSame(200, curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
        }
        self::assertSame([200,409], Client::race($create($left), $create($right)));
        $stages = json_decode($left->request($url, ['action'=>'list']),true,flags:JSON_THROW_ON_ERROR)['stages'];
        self::assertCount(5, $stages);
        foreach ($stages as $stage) {
            self::assertSame('ready', $stage['status']);
            self::assertSame('snapshot', file_get_contents($stage['path'] . '/scratch/file.txt'));
        }
    }

    public function testMixedReadersAndWriter(): void
    {
        $other = $this->home . '/other';
        mkdir($other);
        file_put_contents("$other/private.txt", 'other');
        file_put_contents($this->workspace . '/scratch/item.txt', 'before');
        $requests = [];
        $roots = ['write'=>$this->workspace,'same'=>$this->workspace,'nested'=>$this->workspace . '/scratch','other'=>$other];
        foreach ($roots as $case=>$root) {
            $settings = ['FM_ROOT'=>$root,'FM_TRACE'=>$this->home . "/$case.log"];
            $site = $this->server($settings, router:__DIR__ . '/../Support/concurrency-router.php');
            $site->login($this->password);
            file_put_contents($settings['FM_TRACE'], '');
            $requests[$case] = $case === 'write'
                ? $site->prepare('?route=files&operation=save_content', ['id'=>'scratch/item.txt',
                    'revision'=>hash('sha256','before'),'content'=>base64_encode('after')])
                : $site->prepare('?route=files&operation=get_node&id=%23&details=1&page=0', null);
        }
        self::assertSame([200,200,200,200], Client::race(...array_values($requests)));
        self::assertSame('after', file_get_contents($this->workspace . '/scratch/item.txt'));
        self::assertSame('other', file_get_contents("$other/private.txt"));
        foreach ($requests as $case=>$request) {
            if ($case !== 'write') {
                $listing = json_decode(curl_multi_getcontent($request),true,flags:JSON_THROW_ON_ERROR);
                $expected = ['same'=>['scratch'],'nested'=>['item.txt'],'other'=>['private.txt']];
                self::assertSame($expected[$case], array_column([...$listing['files'], ...$listing['folders']], 'id'));
            }
            // The packaged namespace is minified. Keep direct probes in checkout runs only.
            if (getenv('FM_TEST_RELEASE') === '1') continue;
            $locks = array_map(fn($line)=>json_decode($line,true,flags:JSON_THROW_ON_ERROR),
                file($this->home . "/$case.log", FILE_IGNORE_NEW_LINES));
            $modes = array_column($locks,'mode','lock');
            self::assertSame($case === 'write' ? LOCK_EX : LOCK_SH, $modes['workspace.lock']);
            if (getenv('FM_BENCHMARK')) fwrite(STDERR, json_encode(['concurrent'=>$case,'locks'=>$locks,
                'elapsedMs'=>curl_getinfo($request, CURLINFO_TOTAL_TIME)*1000]) . "\n");
        }
    }
}
