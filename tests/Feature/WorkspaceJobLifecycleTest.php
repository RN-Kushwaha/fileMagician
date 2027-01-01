<?php
declare(strict_types=1);

use Tests\Client;
use Tests\SiteTest;

final class WorkspaceJobLifecycleTest extends SiteTest
{
    private Client $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->env['FM_SQLITE'] = '0';
        $this->site = $this->signedIn();
    }

    private function archive(string $kind, array $fields = []): array
    {
        return $this->site->files('job_start', compact('kind') + $fields);
    }

    private function release(string $action, array $args = [], int $status = 200): array
    {
        return json_decode($this->site->request('?route=releaseApi', compact('action') + ['background'=>'1'] + $args, $status),
            true, flags:JSON_THROW_ON_ERROR);
    }

    private function step(array $job, string $operation = 'job_step'): array
    {
        return $this->site->files($operation, ['job'=>$job['id']]);
    }

    private function finish(array $job, string $expected = 'completed'): array
    {
        for ($i = 0; $i < 25 && in_array($job['status'], ['queued','running'], true); ++$i) $job = $this->step($job);
        self::assertSame($expected, $job['status'], json_encode($job));
        self::assertSame($job, $this->step($job));
        return $job['result'] ?? [];
    }

    private function record(): string
    {
        return glob($this->env['FM_STATE'] . '/jobs-*/job')[0];
    }

    private function interrupt(array $values): void
    {
        $file = $this->record();
        $job = json_decode(file_get_contents($file), true, flags:JSON_THROW_ON_ERROR);
        file_put_contents($file, json_encode($values + $job, JSON_THROW_ON_ERROR));
    }

    private function worker(array $arguments = [], array $environment = []): void
    {
        $proc = proc_open([PHP_BINARY, $this->root . '/index.php', '--workspace-jobs', ...$arguments],
            [1=>['pipe','w'],2=>['redirect',1]], $pipes, $this->home, $environment + $this->env);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($proc), $out);
    }

    public function testArchiveBatchesWorkerAndNoReplay(): void
    {
        for ($i = 0; $i < 135; ++$i) file_put_contents("$this->workspace/scratch/$i.txt", "data$i");
        $job = $this->archive('compress', ['names'=>'["scratch"]','text'=>'a.zip']);
        self::assertSame('queued', $job['status']);
        $job = $this->step($this->step($job));
        self::assertGreaterThan(0, $job['done']);
        self::assertLessThan($job['total'], $job['done']);
        self::assertFileDoesNotExist("$this->workspace/a.zip");
        $this->interrupt(['attempt'=>1]);
        $this->worker();
        $status = $this->step($job,'job_status');
        self::assertSame('completed', $status['status'], json_encode($status));
        $zip = new ZipArchive();
        self::assertTrue($zip->open("$this->workspace/a.zip", ZipArchive::RDONLY));
        self::assertSame(136, $zip->numFiles);
        $zip->close();
        rename("$this->workspace/scratch", "$this->workspace/source");
        $job = $this->archive('extract', ['id'=>'a.zip']);
        $job = $this->step($this->step($job));
        self::assertDirectoryDoesNotExist("$this->workspace/scratch");
        self::assertSame('cancelled', $this->step($job, 'job_cancel')['status']);
        self::assertSame([], glob(dirname($this->record()) . '/work-*/*'));
        $job = $this->archive('extract', ['id'=>'a.zip']);
        self::assertSame('extracted', $this->finish($job)['success']);
        self::assertSame('data134', file_get_contents("$this->workspace/scratch/134.txt"));
        unlink("$this->workspace/scratch/134.txt");
        $this->worker();
        $this->step($job);
        self::assertFileDoesNotExist("$this->workspace/scratch/134.txt");
    }

    public function testChangedInputsAndCrashAtPublicationBoundary(): void
    {
        $source = "$this->workspace/input.txt";
        file_put_contents($source, 'unchanged');
        $prepare = function () {
            $job = $this->archive('compress', ['names'=>'["input.txt"]','text'=>'snapshot.zip']);
            $job = $this->step($this->step($job));
            self::assertSame('publish', $job['phase']);
            return $job;
        };
        $job = $prepare();
        file_put_contents($source, 'external edit');
        $this->finish($job, 'failed');
        $destination = "$this->workspace/snapshot.zip";
        self::assertFileDoesNotExist($destination);

        // Model a worker killed between the exclusive link and saving the result.
        $job = $prepare();
        $record = json_decode(file_get_contents($this->record()), true, flags:JSON_THROW_ON_ERROR);
        $part = dirname($this->record()) . '/work-' . $job['id'] . '/part-' . $record['part'];
        self::assertTrue(link($part, $destination));
        $inode = fileinode($destination);
        $this->interrupt(['attempt'=>3,'expires'=>time()-1]);
        self::assertSame('snapshot.zip', $this->finish($job)['id']);
        clearstatcache();
        self::assertSame($inode, fileinode($destination));
        self::assertSame(1, stat($destination)['nlink']);
    }

    public function testProjectRightsAreEnforcedByJobEndpoints(): void
    {
        mkdir("$this->workspace/other");
        $projects = ['Read'=>['root'=>"$this->workspace/scratch",'mode'=>'readonly'], 'Other'=>"$this->workspace/other"];
        file_put_contents("$this->workspace/scratch/input.txt", 'read only');
        $env = ['FM_PROJECTS'=>json_encode($projects, JSON_THROW_ON_ERROR)];
        $site = $this->server($env);
        $site->signIn($this->password);
        $site->csrf = json_decode($site->request('?route=session&project=read'), true)['csrf'];
        $url = '?route=files&project=read&operation=';
        $site->request($url.'job_start', ['kind'=>'compress','names'=>'["input.txt"]','text'=>'a.zip'], 403);
        $site->request($url.'job_start', ['kind'=>'extract','id'=>'a.zip'], 403);
        $job = json_decode($site->request($url.'job_start', ['kind'=>'backup']), true);
        $site->csrf = json_decode($site->request('?route=session&project=other'), true)['csrf'];
        foreach (['job_status','job_step','job_cancel','job_download'] as $action) {
            $site->request('?route=files&project=other&operation='.$action, ['job'=>$job['id']], 404);
        }
        $site->csrf = json_decode($site->request('?route=session&project=read'), true)['csrf'];
        $status = static fn() => json_decode($site->request($url.'job_status', ['job'=>$job['id']]), true);
        $this->worker(['other'], $env);
        self::assertSame('queued', $status()['status']);
        $this->worker(['read'], $env);
        self::assertSame('completed', $status()['status']);
    }

    public function testWorkerTimeoutRemainsVisibleToPollingBrowser(): void
    {
        $job = $this->archive('backup');
        $this->interrupt(['expires'=>time()-1]);
        $this->worker();
        self::assertSame('timed_out', $this->step($job,'job_status')['status']);
    }

    public function testPrivateBackupAndOtherFormats(): void
    {
        file_put_contents("$this->workspace/a.txt", 'test');
        $job = $this->archive('backup');
        $result = $this->finish($job);
        $data = $this->site->request('?route=files&operation=job_download', ['job'=>$job['id']]);
        self::assertSame($result['bytes'], strlen($data));
        $result = $this->finish($this->archive('verify', ['backup'=>new CURLStringFile($data,'backup.zip')]));
        self::assertSame(['files'=>1,'bytes'=>4], $result);
        $tar = new PharData("$this->workspace/docs.tar");
        $tar->addFromString('sub/doc.txt', 'contents');
        unset($tar);
        file_put_contents("$this->workspace/example.txt.gz", gzencode('hello'));
        foreach (['docs.tar', 'example.txt.gz'] as $id) $this->finish($this->archive('extract', compact('id')));
        self::assertSame('contents', file_get_contents("$this->workspace/docs/sub/doc.txt"));
        self::assertSame('hello', file_get_contents("$this->workspace/example.txt"));
    }

    public function testScopeContentionExpiryAndInterruptionLimit(): void
    {
        $job = $this->archive('backup');
        $other = $this->signedIn();
        foreach (['job_status','job_step','job_cancel','job_download'] as $action) {
            $other->files($action, ['job'=>$job['id']], 404);
        }
        $this->site->files('job_start', ['kind'=>'stage_create'], 400);
        $this->site->files('job_start', ['kind'=>'backup'], 409);
        $lock = fopen($this->env['FM_STATE'] . '/workspace.lock','c+b');
        self::assertTrue(flock($lock,LOCK_EX));
        try {
            self::assertSame('queued', $this->step($job)['status']);
            self::assertSame('queued', $this->step($job,'job_status')['status']);
        } finally { fclose($lock); }
        $this->interrupt(['expires'=>time()-1]);
        $this->finish($job,'timed_out');
        $job = $this->archive('backup');
        $this->interrupt(['attempt'=>3]);
        $this->finish($job,'failed');
        self::assertSame([], glob(dirname($this->record()) . '/work-*/*'));
    }

    public function testStageReviewCancellationDriftAndRecovery(): void
    {
        for ($i = 0; $i < 72; ++$i) file_put_contents("$this->workspace/scratch/$i.txt", "file $i");
        $start = function () {
            $plan = $this->finish($this->release('plan'));
            $fields = ['id'=>$plan['id'], 'revision'=>$plan['revision'], 'name'=>'Review'];
            $job = $this->release('create', $fields);
            $this->release('create', $fields, 409);
            for ($i=0; $i<10 && !($job['phase']==='copy' && $job['done'] > 0); ++$i) $job = $this->step($job);
            self::assertSame('copy',$job['phase'],json_encode($job));
            return [$plan,$job];
        };
        [$plan,$job] = $start();
        self::assertSame('cancelled',$this->step($job,'job_cancel')['status']);
        self::assertDirectoryDoesNotExist($plan['destination']);
        [$plan,$job] = $start();
        file_put_contents("$this->workspace/scratch/0.txt", 'external');
        $this->finish($job,'failed');
        self::assertDirectoryDoesNotExist($plan['destination']);
        [$plan,$job] = $start();
        $this->interrupt(['done'=>0,'attempt'=>1]);
        $result = $this->finish($job);
        self::assertSame($plan['id'], $result['id']);
        file_put_contents($plan['destination'] . '/scratch/0.txt','staged');
        $review = $this->finish($this->release('compare', $result));
        self::assertSame(1, $review['count']);
        self::assertSame('external', file_get_contents("$this->workspace/scratch/0.txt"));
        $this->worker();
        $list = $this->release('list');
        self::assertCount(1, $list['stages']);
        self::assertSame([], $list['releases']);
    }
}
