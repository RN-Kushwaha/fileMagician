<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

final class SourceControlTest extends SiteTest
{
    public static function backends(): array
    {
        return [['Git'], ['Snapshots']];
    }

    public function testGitBatchesOnlyReviewedFilesAndRejectsStaleSelections(): void
    {
        if (!is_dir('/dev/fd') || PHP_OS_FAMILY === 'Windows') self::markTestSkipped('Descriptor paths unavailable.');
        $git = $this->home . '/git';
        file_put_contents($git, <<<'SH'
            #!/bin/sh
            case " $* " in *" hash-object "*) echo batch >> "$0.log";; esac
            case " $* " in *" /dev/fd/"*) if test -f "$0.restricted"; then exit 1; fi;; esac
            PATH="${PATH#*:}"
            exec git "$@"
            SH
        );
        chmod($git, 0700);
        $site = $this->server(['PATH'=>$this->home . ':' . getenv('PATH')]);
        $site->login($this->password);
        $status = fn() => json_decode($site->request('?route=source'), true, flags:JSON_THROW_ON_ERROR);
        if ($status()['backend'] !== 'Git') self::markTestSkipped('Git unavailable.');
        for ($i = 0; $i < 37; $i++) {
            file_put_contents($this->workspace . "/scratch/-file $i.bin", "$i\0data");
        }
        $changes = $status()['changes'];
        $remaining = array_pop($changes);
        $request = ['head'=>'', 'message'=>'Partial batch', 'files'=>json_encode(array_reverse($changes))];
        $first = $this->workspace . '/' . $changes[0]['path'];
        $original = file_get_contents($first);
        file_put_contents($first, 'changed');
        $site->request('?route=source', $request, 409);
        self::assertSame('', $status()['head']);
        file_put_contents($first, $original);
        $site->request('?route=source', $request);
        self::assertSame([$remaining], $status()['changes']);
        self::assertLessThanOrEqual(3, count(file("$git.log")));

        // Some hosts expose /dev/fd to PHP but restrict its use in subprocesses.
        touch("$git.restricted");
        file_put_contents($first, 'new revision');
        $next = $status();
        self::assertCount(2, $next['changes']);
        $site->request('?route=source', ['head'=>$next['head'], 'message'=>'Fallback', 'files'=>json_encode($next['changes'])]);
        self::assertSame([], $status()['changes']);
    }

    #[DataProvider('backends')]
    public function testRevertChecksVersionAndHandlesAddedAndDeletedFiles(string $backend): void
    {
        $site = $this->server($backend === 'Snapshots' ? ['PATH'=>'/nonexistent'] : []);
        $site->login($this->password);
        $status = fn() => json_decode($site->request('?route=source'), true, flags:JSON_THROW_ON_ERROR);
        if ($backend === 'Git' && $status()['backend'] !== 'Git') self::markTestSkipped('Git unavailable.');
        file_put_contents($this->workspace . '/tracked.txt', 'baseline');
        $initial = $status();
        $site->request('?route=source', ['head'=>$initial['head'], 'message'=>'Baseline', 'files'=>json_encode($initial['changes'])]);
        file_put_contents($this->workspace . '/tracked.txt', 'changed');
        file_put_contents($this->workspace . '/added.txt', 'new');
        $changed = $status();
        $rows = array_column($changed['changes'], null, 'path');
        $revert = fn($row, $head, $code=200) => $site->request('?route=source',
            ['action'=>'revert', 'path'=>$row['path'], 'head'=>$head, 'hash'=>$row['hash']], $code);
        file_put_contents($this->workspace . '/tracked.txt', 'later edit');
        $revert($rows['tracked.txt'], $changed['head'], 409);
        self::assertSame('later edit', file_get_contents($this->workspace . '/tracked.txt'));
        $current = $status();
        $revert(array_column($current['changes'], null, 'path')['tracked.txt'], $current['head']);
        self::assertSame('baseline', file_get_contents($this->workspace . '/tracked.txt'));
        $revert($rows['added.txt'], $changed['head']);
        self::assertFileDoesNotExist($this->workspace . '/added.txt');
        unlink($this->workspace . '/tracked.txt');
        $deleted = $status();
        $revert(array_column($deleted['changes'], null, 'path')['tracked.txt'], $deleted['head']);
        self::assertSame('baseline', file_get_contents($this->workspace . '/tracked.txt'));
    }

    #[DataProvider('backends')]
    public function testLargeTextPreviewBoundary(string $backend): void
    {
        $site = $this->server($backend === 'Snapshots' ? ['PATH'=>'/nonexistent'] : []);
        $site->login($this->password);
        $get = fn(array $query = []) => json_decode($site->request('?route=source&' . http_build_query($query)),true, flags:JSON_THROW_ON_ERROR);
        if ($backend === 'Git' && $get()['backend'] !== 'Git') self::markTestSkipped('Git unavailable.');
        $path = 'large.txt';
        $limit = 1024 * 1024;
        $initial = str_repeat("sample\n", intdiv($limit,7)) . str_repeat('x', $limit % 7);
        file_put_contents($this->workspace . '/' . $path,$initial);
        $save = function () use ($site,$get) {
            $status = $get();
            return json_decode($site->request('?route=source',['head'=>$status['head'],'files'=>json_encode($status['changes']),'message'=>'Large text']),true)['id'];
        };
        $first = $save();
        $edited = substr($initial,0,-1) . 'Z';
        file_put_contents($this->workspace . '/' . $path,$edited);
        $status = $get();
        $workspace = $get(['path'=>$path,'head'=>$first,'hash'=>$status['changes'][0]['hash']]);
        self::assertSame($edited,$workspace['current']);
        unset($workspace);
        $second = $save();
        $pair = $get(['from'=>$first,'to'=>$second,'path'=>$path]);
        self::assertSame($initial,$pair['previous']);
        self::assertSame($edited,$pair['current']);
        unset($pair);
        file_put_contents($this->workspace . '/' . $path,'!',FILE_APPEND);
        $third = $save();
        $above = $get(['checkpoint'=>$third,'path'=>$path]);
        self::assertStringContainsString('1 MiB',$above['summary']);
        self::assertSame($limit + 1,$above['after']);
        self::assertArrayNotHasKey('current',$above);
    }

    #[DataProvider('backends')]
    public function testHistoryDiffAndIndividualRestore(string $backend): void
    {
        $env = ['FM_SQLITE'=>'0'];
        if ($backend === 'Snapshots') $env['PATH'] = '/nonexistent';
        $site = $this->server($env);
        $site->login($this->password);
        $get = fn(array $query = [], int $code = 200) => json_decode($site->request('?route=source&' . http_build_query($query), status:$code), true);
        $save = function (string $message) use ($site,$get) {
            $status = $get();
            return json_decode($site->request('?route=source',['message'=>$message,'head'=>$status['head'],
                'files'=>json_encode($status['changes'])]),true)['id'];
        };
        $restore = fn(string $checkpoint,string $path,string $expected,int $status=200) =>
            $site->request('?route=source',compact('checkpoint','path','expected') + ['action'=>'restore'],$status);
        if ($backend === 'Git' && $get()['backend'] !== 'Git') self::markTestSkipped('Git unavailable.');
        self::assertSame([], $get(['history'=>1])['rows']);
        $path = 'scratch/data.bin';
        $bytes = str_repeat("a\0b", 250000);
        file_put_contents($this->workspace . '/' . $path, $bytes);
        file_put_contents($this->workspace . '/notes.txt', 'first');
        file_put_contents($this->workspace . '/keep.txt', 'kept');
        $first = $save('First');
        unlink($this->workspace . '/' . $path);
        rmdir($this->workspace . '/scratch');
        file_put_contents($this->workspace . '/notes.txt', 'second');
        $second = $save('Second');
        file_put_contents($this->workspace . '/notes.txt', 'third');
        file_put_contents($this->workspace . '/new.bin', "abc\0d");
        $third = $save('Third');
        self::assertSame([$third,$second,$first],array_column($get(['history'=>1])['rows'],'id'));
        self::assertSame(['Modified','Deleted'],array_column($get(['checkpoint'=>$second])['changes'],'kind'));
        self::assertContains('keep.txt',$get(['checkpoint'=>$second])['files']);
        $review = $get(['checkpoint'=>$second,'path'=>'notes.txt']);
        self::assertSame(['first','second'],[$review['previous'],$review['current']]);
        file_put_contents($this->workspace . '/notes.txt', 'external edit');
        $restore($second,'notes.txt',$review['expected'],409);
        $fresh = $get(['checkpoint'=>$second,'path'=>'notes.txt']);
        $restore($second,'notes.txt',$fresh['expected']);
        self::assertSame('second',file_get_contents($this->workspace . '/notes.txt'));
        self::assertSame('external edit',file_get_contents(glob($this->home . '/state/history-*/*/item')[0]));
        $deleted = $get(['checkpoint'=>$second,'path'=>$path]);
        self::assertSame([$first,''],[$deleted['source'],$deleted['expected']]);
        $restore($first,$path,'');
        self::assertSame($bytes,file_get_contents($this->workspace . '/' . $path));
        self::assertSame('kept',file_get_contents($this->workspace . '/keep.txt'));
        self::assertSame($third,$get()['head']);
        $restore($second,$path,'',404);
        $get(['checkpoint'=>'invalid'],404);
        $get(['checkpoint'=>$first,'path'=>'../notes.txt'],404);
        unlink($this->workspace . '/' . $path);
        rmdir($this->workspace . '/scratch');
        symlink($this->home,$this->workspace . '/scratch');
        $restore($first,$path,'',409);
        self::assertFileDoesNotExist($this->home . '/data.bin');
        for ($index = 0; $index < 18; $index++) {
            file_put_contents($this->workspace . '/notes.txt', (string)$index);
            $save('Edit ' . $index);
        }
        // Neither endpoint is HEAD. The current workspace has other edits and a symlink.
        $pair = ['from'=>$first, 'to'=>$third];
        $changes = $get($pair)['changes'];
        self::assertSame(['new.bin'=>'Added','notes.txt'=>'Modified',$path=>'Deleted'],array_column($changes,'kind','path'));
        $notes = $get($pair + ['path'=>'notes.txt']);
        self::assertSame(['first','third'],[$notes['previous'],$notes['current']]);
        self::assertArrayNotHasKey('source',$notes);
        self::assertStringContainsString('Binary',$get($pair + ['path'=>'new.bin'])['summary']);
        $large = $get($pair + ['path'=>$path]);
        self::assertSame([strlen($bytes),null],[$large['before'],$large['after']]);
        self::assertStringContainsString('Binary',$large['summary']);
        $reverse = ['from'=>$third,'to'=>$first];
        self::assertSame(['Deleted','Modified','Added'],array_column($get($reverse)['changes'],'kind'));
        $notes = $get($reverse + ['path'=>'notes.txt']);
        self::assertSame(['third','first'],[$notes['previous'],$notes['current']]);
        self::assertSame([], $get(['from'=>$second,'to'=>$second])['changes']);
        $get($pair + ['path'=>'absent.txt'],404);
        $get(['from'=>$first],400);
        $get(['from'=>$first,'to'=>['bad']],400);
        $get(['from'=>'invalid','to'=>$third],404);
        $get(['from'=>$first,'to'=>'invalid'],404);
        $page = $get(['history'=>1]);
        self::assertCount(20,$page['rows']);
        self::assertSame($first,$page['next']);
        $older = $get(['history'=>1,'cursor'=>$page['next']]);
        self::assertSame([$first],array_column($older['rows'],'id'));
        self::assertSame('',$older['next']);
    }

    #[DataProvider('backends')]
    public function testReviewAndCheckpoint(string $backend): void
    {
        $env = ['FM_SQLITE'=>'0'];
        if ($backend === 'Snapshots') $env['PATH'] = '/nonexistent';
        $site = $this->server($env);
        $site->request('?route=source', status:302);
        $manager = $site->login($this->password);
        self::assertStringContainsString('id="sidebarSource"', $manager);
        self::assertStringNotContainsString('id="sourceButton"', $manager);
        $status = fn() => json_decode($site->request('?route=source'), true, flags: JSON_THROW_ON_ERROR);
        $save = fn($head,$changes,$code=200) => $site->request('?route=source',
            ['head'=>$head,'message'=>'Example checkpoint','files'=>json_encode($changes)],$code);
        $diff = fn($change,$head) => json_decode($site->request('?route=source&' . http_build_query($change + ['head'=>$head])),true);
        file_put_contents($this->workspace . '/123', 'one');
        file_put_contents($this->workspace . '/.env', 'private');
        file_put_contents($this->workspace . '/scratch/a b.txt', 'hello');
        file_put_contents($this->workspace . '/large.bin', str_repeat('x',262144) . str_repeat('a',16));
        $initial = $status();
        if ($backend === 'Git' && $initial['backend'] !== 'Git') self::markTestSkipped('Git unavailable.');
        self::assertSame($backend, $initial['backend']);
        self::assertSame(['123','large.bin','scratch/a b.txt'], array_column($initial['changes'],'path'));
        $site->csrf = '';
        $save('', $initial['changes'],403);
        $site->login($this->password);
        $save('', array_slice($initial['changes'],0,2));
        $second = $status();
        self::assertSame(['scratch/a b.txt'],array_column($second['changes'],'path'));
        file_put_contents($this->workspace . '/123', 'two');
        file_put_contents($this->workspace . '/large.bin', str_repeat('x',262144) . "b\0");
        $third = $status();
        $review = $diff($third['changes'][0], $third['head']);
        self::assertSame(['one','two'],[$review['previous'],$review['current']]);
        self::assertStringContainsString('Binary',$diff($third['changes'][1], $third['head'])['summary']);
        unlink($this->workspace . '/123');
        $save($third['head'],$third['changes'],409);
        $fourth = $status();
        self::assertSame('Deleted',$fourth['changes'][0]['kind']);
        self::assertSame('one',$diff($fourth['changes'][0],$fourth['head'])['previous']);
        $save($fourth['head'],$fourth['changes']);
        $save($fourth['head'],$fourth['changes'],409);
        self::assertSame([], $status()['changes']);
        $limited = $this->server(['FM_QUOTA_BYTES'=>'128'] + $env);
        $limited->login($this->password);
        file_put_contents($this->workspace . '/oversize.txt',str_repeat('q',3000));
        $pending = $status();
        $limited->request('?route=source',['files'=>json_encode($pending['changes']), 'head'=>$pending['head'], 'message'=>'Over quota'],507);
        self::assertSame($pending['head'],$status()['head']);
        self::assertSame([],glob($this->home . '/state/history-*/pending-*'));
        if ($backend === 'Snapshots') {
            $dir = glob($this->home . '/state/history-*/snapshots')[0];
            self::assertCount(2,glob("$dir/*.json"));
            // 'one', the common chunk, the two distinct tails and 'hello'.
            self::assertCount(5,glob($dir . '/' . str_repeat('[a-f0-9]',64)));
            $normal = $this->server();
            $normal->login($this->password);
            self::assertSame('Snapshots',json_decode($normal->request('?route=source'),true)['backend']);
        } else {
            $repo = glob($this->home . '/state/history-*/checkpoints.git')[0];
            self::assertSame('hello',shell_exec('git --git-dir=' . escapeshellarg($repo) . ' show ' . escapeshellarg('HEAD:scratch/a b.txt')));
        }
    }
}
