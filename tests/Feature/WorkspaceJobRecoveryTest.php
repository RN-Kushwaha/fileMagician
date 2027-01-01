<?php
declare(strict_types=1);

use Tests\SiteTest;
use Tests\Client;

final class WorkspaceJobRecoveryTest extends SiteTest
{
    private function step(Client $site,array $job): array
    {
        return $site->files('job_step',['job'=>$job['id']]);
    }

    private function finish(Client $site,array $job): array
    {
        for ($i=0;$i<20 && in_array($job['status'],['queued','running'],true);++$i) {
            $job = $this->step($site,$job);
        }
        return $job;
    }

    public function testBusyWorkspaceYieldsWithoutConsumingRetryOrHoldingSession(): void
    {
        $site = $this->signedIn();
        file_put_contents($this->workspace.'/source.txt','first');
        $job = $site->files('job_start',['kind'=>'compress','names'=>'["source.txt"]','text'=>'copy.zip']);
        $lock = fopen($this->env['FM_STATE'].'/workspace.lock','c+b');
        try {
            self::assertTrue(flock($lock,LOCK_EX));
            for ($i=0;$i<5;++$i) {
                $handle = $site->prepare('?route=files&operation=job_step',['job'=>$job['id']]);
                curl_setopt($handle,CURLOPT_TIMEOUT_MS,1500);
                $body = curl_exec($handle);
                self::assertNotFalse($body,'Job waited behind the workspace lock. '.curl_error($handle));
                self::assertSame('queued',json_decode($body,true)['status'],$body);
            }
        } finally { fclose($lock); }
        $done = $this->finish($site,$job);
        self::assertSame('completed',$done['status'],json_encode($done));
        unlink($this->workspace.'/copy.zip');
        self::assertSame($done,$this->step($site,$done));
        self::assertFileDoesNotExist($this->workspace.'/copy.zip');
    }

    public function testCrashAtZipPublicationNeverRecreatesDeletedOutput(): void
    {
        $site = $this->signedIn();
        file_put_contents($this->workspace.'/source.txt','keep');
        foreach ([true,false] as $removed) {
            $job = $site->files('job_start',['kind'=>'compress','names'=>'["source.txt"]','text'=>'copy.zip']);
            $job = $this->step($site,$this->step($site,$job));
            self::assertSame('publish',$job['phase']);
            $record = glob($this->env['FM_STATE'].'/jobs-*/job')[0];
            $work = dirname($record).'/work-'.$job['id'];
            $state = json_decode(file_get_contents($record),true,flags:JSON_THROW_ON_ERROR);
            // Simulate termination between the no-overwrite link and saving the result.
            $state['attempt'] = 1;
            file_put_contents($record,json_encode($state));
            file_put_contents($work.'/publishing','[]');
            $target = $this->workspace.'/copy.zip';
            self::assertTrue(link($work.'/part-'.$state['part'],$target));
            if ($removed) unlink($target);
            $recovered = $this->step($site,$job);
            if ($removed) {
                self::assertFileDoesNotExist($target);
                self::assertSame('failed',$recovered['status']);
            } else {
                self::assertSame('completed',$recovered['status']);
                self::assertFileExists($target);
            }
        }
    }

    public function testAbandonedJobExpiresAcrossSessionsWithoutCron(): void
    {
        $site = $this->signedIn();
        $job = $site->files('job_start',['kind'=>'backup']);
        $next = $this->signedIn();
        $next->files('job_start',['kind'=>'backup'],409);
        $next->files('job_status',['job'=>$job['id']],404);
        $record = glob($this->env['FM_STATE'].'/jobs-*/job')[0];
        $state = json_decode(file_get_contents($record),true,flags:JSON_THROW_ON_ERROR);
        $state['expires'] = time()-1;
        file_put_contents($record,json_encode($state));
        $replacement = $next->files('job_start',['kind'=>'backup']);
        self::assertSame('queued',$replacement['status']);
        self::assertNotSame($job['id'],$replacement['id']);
        self::assertDirectoryDoesNotExist(dirname($record).'/work-'.$job['id']);
        $site->files('job_cancel',['job'=>$replacement['id']],404);
    }

    public function testStageReviewSurvivesBrowserAndWorkerHandoff(): void
    {
        $site = $this->signedIn();
        for ($i=0;$i<130;++$i) file_put_contents($this->workspace."/scratch/$i.txt","content $i");
        $api = static fn($fields,$status=200)=>json_decode($site->request('?route=releaseApi',$fields+['background'=>'1'],$status),true);
        $plan = $this->finish($site,$api(['action'=>'plan']));
        self::assertSame('completed',$plan['status'],json_encode($plan));
        $args = ['action'=>'create','name'=>'Trial','id'=>$plan['result']['id'],'revision'=>$plan['result']['revision']];
        $job = $api($args);
        $api($args,409);
        for ($i=0;$i<10 && $job['phase']!=='copy';++$i) $job=$this->step($site,$job);
        $job = $this->step($site,$job);
        self::assertSame('copy',$job['phase'],json_encode($job));
        self::assertGreaterThan(0,$job['done']);
        self::assertLessThanOrEqual(64,$job['done']);
        $proc = proc_open([PHP_BINARY,$this->root.'/index.php','--workspace-jobs'],
            [1=>['pipe','w'],2=>['redirect',1]],$pipes,$this->home,$this->env);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0,proc_close($proc),$output);
        $done = $site->files('job_status',['job'=>$job['id']]);
        self::assertSame('completed',$done['status'],json_encode($done));
        self::assertSame($done,$this->step($site,$done));
        $list = $api(['action'=>'list']);
        self::assertSame([],$list['releases']);
        self::assertCount(1,$list['stages']);
        self::assertSame('ready',$list['stages'][0]['status']);
        self::assertFileEquals($this->workspace.'/scratch/129.txt',$list['stages'][0]['path'].'/scratch/129.txt');
    }
}
