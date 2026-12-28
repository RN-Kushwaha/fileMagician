<?php
declare(strict_types=1);

use FileMagician\Core\Http\FolderResponse;
use Tests\SiteTest;

final class RuntimePerformanceTest extends SiteTest
{
    public function testDirectoryPagesAreBoundedAndDetectChangedMembership(): void
    {
        $dir = $this->workspace . '/scratch';
        for ($i = 0; $i < 4100; $i++) touch("$dir/file-$i.txt");
        mkdir($dir . '/nested');
        symlink($this->home, $dir . '/link');
        mkdir($dir . '/.git');
        $client = $this->signedIn();
        $query = ['id'=>'scratch', 'details'=>1];
        $first = $client->files('get_node', $query + ['page'=>0]);
        self::assertSame(1, $first['next']);
        self::assertLessThanOrEqual(2048, count($first['files']));
        $ids = [];
        for ($page = $first; ; ) {
            array_push($ids, ...array_column([...$page['files'], ...$page['folders']], 'id'));
            if (!isset($page['next'])) break;
            $page = $client->files('get_node', $query + ['page'=>$page['next'], 'snapshot'=>$first['snapshot']]);
        }
        self::assertCount(4101, array_unique($ids));
        self::assertCount(4101, $ids);
        self::assertNotContains('scratch/link', $ids);
        self::assertNotContains('scratch/.git', $ids);
        $tree = $client->files('get_node', ['id'=>'scratch','page'=>0]);
        self::assertSame($first['snapshot'], $tree['snapshot']);
        self::assertArrayNotHasKey('metadata', $tree['nodes'][0]);
        foreach (['-1','1.2','1000000', ['1']] as $bad) $client->files('get_node', $query + ['page'=>$bad], 400);
        rename("$dir/file-10.txt", "$dir/replaced.txt");
        $client->files('get_node', $query + ['page'=>1, 'snapshot'=>$first['snapshot']], 409);
        $client->files('get_node', ['id'=>'scratch/link','page'=>0], 400);
    }

    public function testCompressionNegotiation(): void
    {
        self::assertSame(['br','gzip'], FolderResponse::encodings('gzip, br'));
        self::assertSame(['gzip','br'], FolderResponse::encodings('br;q=0.4, GZIP;q=1'));
        self::assertSame(['gzip'], FolderResponse::encodings('br;q=0, *;q=0.5'));
        self::assertSame([], FolderResponse::encodings('gzip;q=0.1, identity;q=1'));
        self::assertSame([], FolderResponse::encodings('br;q=0, gzip;q=0, *'));
        self::assertSame([], FolderResponse::encodings(''));
    }

    public function testFolderTransferBudgetAndEncodingBoundaries(): void
    {
        for ($i = 0; $i < 1000; $i++) touch($this->workspace . "/scratch/example-$i.txt");
        mkdir($this->workspace . '/#');
        touch($this->workspace . '/#/literal.txt');
        $client = $this->signedIn();
        $literal = $client->files('get_node', ['id'=>'#','literal'=>1,'details'=>1]);
        self::assertSame(['#/literal.txt'], array_column($literal['files'], 'id'));
        $url = '?route=files&operation=get_node&id=scratch&details=1';
        $json = $client->request($url);
        self::assertLessThan(170000, strlen($json));
        self::assertCount(1000, json_decode($json, true, flags:JSON_THROW_ON_ERROR)['files']);
        self::assertSame(json_decode($client->request('?route=uploads&directory=scratch&compact=1'), true),
            json_decode($json, true));
        $fetch = function (string $url, string $accept, int $status = 200) use ($client): string {
            $handle = $client->prepare($url, null);
            curl_setopt($handle, CURLOPT_HTTPHEADER, ['Accept-Encoding: ' . $accept]);
            $body = curl_exec($handle);
            self::assertSame($status, curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
            return $body;
        };
        self::assertSame($json, $fetch($url, 'br;q=0, gzip;q=0'));
        self::assertArrayNotHasKey('content-encoding', $client->headers);
        self::assertStringContainsString('Accept-Encoding', $client->headers['vary']);
        if (function_exists('gzencode')) {
            $compressed = $fetch($url, 'gzip');
            self::assertSame('gzip', $client->headers['content-encoding']);
            self::assertLessThan(12000, strlen($compressed));
            self::assertSame($json, gzdecode($compressed));
        }
        if (function_exists('brotli_compress')) {
            $compressed = $fetch($url, 'gzip, br');
            self::assertSame('br', $client->headers['content-encoding']);
            self::assertSame($json, brotli_uncompress($compressed));
        }
        $fetch('?route=files&operation=get_node&id=..&details=1', 'gzip', 400);
        self::assertArrayNotHasKey('content-encoding', $client->headers);
        file_put_contents($this->workspace . '/large.txt', str_repeat('x', 8000));
        $fetch('?route=files&operation=get_content&id=large.txt', 'gzip');
        self::assertArrayNotHasKey('content-encoding', $client->headers);
    }

    public function testSearchSkipsUnsafeContentAndAppliesAncestorRules(): void
    {
        $dir = $this->workspace . '/scratch';
        mkdir("$dir/nested");
        file_put_contents("$dir/.filemagicianignore", "nested/hide.txt\n");
        file_put_contents("$dir/nested/hide.txt", "phrase");
        file_put_contents("$dir/nested/show.txt", "phrase");
        file_put_contents("$dir/nested/binary.txt", "phrase\0");
        file_put_contents("$dir/nested/bad.txt", "\xffphrase");
        file_put_contents("$dir/nested/credentials.txt", "phrase");
        symlink("$dir/nested", "$dir/link");
        symlink("$dir/nested/show.txt", "$dir/copy.txt");
        $client = $this->signedIn();
        $query = ['q'=>'phrase', 'kind'=>'text'];
        foreach (['search_workspace','preview_replacements'] as $operation) {
            $result = $client->files($operation, $query + ['replacement'=>'updated']);
            self::assertSame(['scratch/nested/show.txt'], array_column($result['results'] ?? $result['files'], 'id'));
        }
    }

    public function testSearchIndexRefreshesOnlyEligibleFilesAndSurvivesDamage(): void
    {
        $path = $this->workspace . '/scratch/article.txt';
        file_put_contents($path, "first\nunique phrase\n");
        file_put_contents($this->workspace . '/scratch/other.txt', 'unchanged');
        $time = filemtime($path);
        $client = $this->signedIn();
        // Let the filesystem timestamp tick so a stable posting can be written.
        while (time() <= $time) usleep(20000);
        $search = fn() => $client->files('search_workspace', ['q'=>'unique phrase', 'kind'=>'text'])['results'];
        $expected = [['id'=>'scratch/article.txt', 'line'=>2, 'matches'=>1]];
        self::assertSame($expected, $search());
        $slots = glob($this->home . '/state/search-?');
        self::assertCount(1, $slots);
        $slot = $slots[0];
        self::assertSame(0600, fileperms($slot) & 0777);
        $record = file_get_contents($slot);
        self::assertStringNotContainsString('unique phrase', $record);
        self::assertStringNotContainsString('article.txt', $record);
        touch($slot, 1);
        self::assertSame($expected, $search());
        clearstatcache();
        self::assertSame(1, filemtime($slot));
        file_put_contents($slot, 'broken');
        self::assertSame($expected, $search());
        self::assertSame($record, file_get_contents($slot));
        file_put_contents($this->workspace . '/scratch/.filemagicianignore', "article.txt\n");
        self::assertSame([], $search());
        unlink($this->workspace . '/scratch/.filemagicianignore');
        self::assertSame($expected, $search());
        file_put_contents($path, "first\nunique change\n");
        touch($path, $time);
        self::assertSame([], $search());
        file_put_contents($path, 'unique phrase');
        self::assertSame(1, $search()[0]['line']);
        unlink($path);
        symlink($this->home . '/state', $path);
        self::assertSame([], $search());
    }
}
