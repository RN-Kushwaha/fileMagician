<?php
declare(strict_types=1);

use Tests\Client;
use Tests\SiteTest;

final class PerformanceBudgetTest extends SiteTest
{
    public function testPreviewBudgets(): void
    {
        $this->seedUpdateCache($this->env['FM_STATE']);
        $site = $this->server(['PATH'=>$this->home], router:__DIR__ . '/../Support/performance-router.php');
        $site->login($this->password);
        $id = 'scratch/preview.txt';
        $path = $this->workspace . '/' . $id;
        $idle = $this->measure($site, 'empty history', '?route=source&history=1', '{"rows":[],"next":""}');
        $versions = [];
        foreach (['a','b'] as $letter) {
            // Multibyte characters cross chunk boundaries and expand under JSON escaping.
            $versions[] = $text = 'prefix' . str_repeat($letter . "中/\n\"x", 131071) . '!!';
            file_put_contents($path, $text);
            $status = json_decode($site->request('?route=source'), true, flags:JSON_THROW_ON_ERROR);
            $saved = $site->request('?route=source', ['head'=>$status['head'], 'message'=>$letter,
                'files'=>json_encode($status['changes'], JSON_THROW_ON_ERROR)]);
        }
        $head = json_decode($saved, true, flags:JSON_THROW_ON_ERROR)['id'];
        $history = $this->measure($site, 'history', "?route=source&checkpoint=$head&path=$id",
            json_encode(['before'=>strlen($text), 'after'=>strlen($text), 'previous'=>$versions[0], 'current'=>$text,
                'restoreNotice'=>'Workspace already contains this version.'], JSON_THROW_ON_ERROR));

        $base = str_repeat("abc/", 1048576);
        $draft = str_repeat("\xff\xfe\x00", 1398101) . 'xy';
        file_put_contents($path, $base);
        $queue = $site->files('stage_content', ['id'=>$id, 'content'=>base64_encode($draft), 'revision'=>hash('sha256', $base)]);
        $token = $queue['queue'][0]['token'];
        $preview = $this->measure($site, 'staged', '?route=files&operation=publish_preview&token=' . $token,
            json_encode(['content'=>base64_encode($draft), 'base'=>base64_encode($base), 'conflict'=>false], JSON_THROW_ON_ERROR));
        // Account for the different bootstrap costs of a checkout and a compiled release.
        self::assertLessThan(4 * 1048576, $history - $idle, 'History preview additional peak PHP bytes');
        self::assertLessThan(2 * 1048576, $preview - $idle, 'Staged comparison additional peak PHP bytes');
    }

    private function measure(Client $site, string $name, string $url, string $expected): int
    {
        $file = $this->env['FM_STATE'] . '/benchmark.json';
        $samples = [];
        $digest = hash('sha256', $expected);
        for ($i = 0; $i < 4; ++$i) {
            if (is_file($file)) unlink($file);
            $request = $site->prepare($url, null);
            curl_setopt($request, CURLOPT_HTTPHEADER, ['X-Benchmark: 1']);
            $body = curl_exec($request);
            self::assertSame(200, curl_getinfo($request, CURLINFO_RESPONSE_CODE));
            self::assertSame($digest, hash('sha256', $body), $name);
            $sample = json_decode(file_get_contents($file), true, flags:JSON_THROW_ON_ERROR);
            $samples[] = $sample + ['ttfb'=>curl_getinfo($request, CURLINFO_STARTTRANSFER_TIME)*1000, 'bytes'=>strlen($body)];
            unset($body);
        }
        $peak = max(array_column($samples, 'peak'));
        if (getenv('FM_BENCHMARK')) {
            $warm = array_column(array_slice($samples, 1), 'ms');
            sort($warm);
            fwrite(STDERR, json_encode(['case'=>$name, 'first'=>$samples[0], 'warmMedianMs'=>$warm[1], 'peakBytes'=>$peak]) . "\n");
        }
        return $peak;
    }
}
