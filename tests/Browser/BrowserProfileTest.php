<?php
declare(strict_types=1);

use Tests\SiteTest;

final class BrowserProfileTest extends SiteTest
{
    public function testRepeatedToolCleanup(): void
    {
        $this->unpack();
        file_put_contents($this->workspace . '/scratch/profile.txt', "profile document\n");
        $site = $this->server(['PATH'=>$this->home]);
        // Use Playwright's Node CDP client for forced GC and retained listener counts.
        $process = proc_open(['node',__DIR__ . '/../Support/browser-profile.mjs'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$this->home . '/profile.log','w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode([$site->url,self::EMAIL,$this->password], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), file_get_contents($this->home . '/profile.log'));
        $samples = json_decode($output, true, flags:JSON_THROW_ON_ERROR);
        if (getenv('FM_BENCHMARK')) fwrite(STDERR, "Browser cleanup $output");
        self::assertCount(5, $samples);
        foreach (['heap'=>8*1048576,'nodes'=>300,'listeners'=>60] as $key=>$growth) {
            self::assertLessThanOrEqual($samples[0][$key] + $growth, $samples[4][$key], "Retained $key after four more cycles");
        }
    }
}
