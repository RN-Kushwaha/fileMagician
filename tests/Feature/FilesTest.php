<?php
declare(strict_types=1);

/**
 * Verify file operations against disposable disk contents, including duplicate names,
 * empty saves, concurrent edits, recovery and upload limits.
 */
use Tests\Client;
use Tests\SiteTest;

final class FilesTest extends SiteTest
{
    public function testSearchPreviewAndPrivateBackupVerification(): void
    {
        $client = $this->signedIn();
        $file = $this->workspace . '/scratch/notes.txt';
        file_put_contents($file,"first\nneedle\n");
        file_put_contents($this->workspace . '/.filemagicianignore',"ignored.txt\n");
        file_put_contents($this->workspace . '/ignored.txt','needle');
        file_put_contents($this->workspace . '/.env','needle');
        $search = $client->files('search_workspace',['q'=>'needle','kind'=>'text']);
        self::assertSame([['id'=>'scratch/notes.txt','line'=>2,'matches'=>1]],$search['results']);
        $preview = $client->files('preview_replacements',['q'=>'needle','replacement'=>'updated'])['files'][0];
        self::assertSame("first\nupdated\n",base64_decode($preview['after']));
        $reviewed = json_encode([array_intersect_key($preview,array_flip(['id','revision']))],JSON_THROW_ON_ERROR);
        file_put_contents($file,'external change');
        $client->files('stage_replacements',['q'=>'needle','replacement'=>'updated','reviewed'=>$reviewed],409);
        file_put_contents($file,base64_decode($preview['before']));
        $result = $client->files('stage_replacements',['q'=>'needle','replacement'=>'updated','reviewed'=>$reviewed]);
        self::assertCount(1,$result['queue']);
        self::assertSame("first\nneedle\n",file_get_contents($file));

        $backup = $client->request('?route=files&operation=download_backup',[]);
        self::assertSame('application/zip',$client->headers['content-type']);
        $download = $this->home . '/workspace.zip';
        file_put_contents($download,$backup);
        $archive = new ZipArchive();
        self::assertTrue($archive->open($download,ZipArchive::RDONLY | ZipArchive::CHECKCONS));
        $archive->close();
        $verified = json_decode($client->request('?route=files&operation=verify_backup',
            ['backup'=>new CURLFile($download,'application/zip','backup.zip')]),true,flags:JSON_THROW_ON_ERROR);
        self::assertSame(4,$verified['files']);
        $bad = $this->home . '/bad.zip';
        $this->zip($bad,['../escape.txt'=>'no']);
        $client->request('?route=files&operation=verify_backup',
            ['backup'=>new CURLStringFile(file_get_contents($bad),'bad.zip','application/zip')],400);
        self::assertFileDoesNotExist($this->home . '/escape.txt');
    }

    public function testCreationAndRevisionCheckedSaves(): void
    {
        $client = $this->signedIn();
        $root = $client->files('get_node', ['id'=>'#']);
        self::assertSame('scratch', $root[0]['children'][0]['text']);
        $item = ['id'=>'scratch', 'type'=>'file', 'text'=>'hello.txt'];
        $file = ['id'=>'scratch/hello.txt'];
        $path = $this->workspace . '/' . $file['id'];
        self::assertSame($file['id'], $client->files('create_node', $item)['id']);
        $first = ['content'=>base64_encode('Hello!')];
        $empty = ['revision'=>hash('sha256', '')];
        $client->files('save_content', ['id'=>'missing.txt'] + $first, 404);
        $client->files('save_content', $file + $first, 428);
        $result = $client->files('save_content', $file + $first + $empty);
        self::assertSame($first['content'], $client->files('get_content', $file)['content']);
        $client->files('save_content', $file + ['content'=>''] + $empty, 409);
        $client->files('create_node', $item, 409);
        $client->files('save_content', $file + ['newfile'=>1,'content'=>''], 409);
        $client->files('save_content', $file, 400);
        self::assertSame('Hello!', file_get_contents($path));
        $client->files('save_content', $file + ['content'=>'', 'revision'=>$result['revision']]);
        self::assertSame('', file_get_contents($path));
        self::assertSame('OK', $client->files('delete_node', $file)['status']);
        self::assertFileDoesNotExist($path);
    }

    public function testNewTabCopyMoveAndRestore(): void
    {
        $client = $this->signedIn();
        $draft = ['id'=>'scratch/new_file_1.txt'];
        $saved = $client->files('save_content', $draft + ['newfile'=>1, 'content'=>'']);
        self::assertSame('', file_get_contents($this->workspace . '/' . $draft['id']));
        $client->files('save_content', $draft + ['newfile'=>0, 'content'=>base64_encode('Hello!'), 'revision'=>$saved['revision']]);
        $folder = $client->files('create_node', ['id'=>'scratch','type'=>'default','text'=>'sub'])['id'];
        $dest = ['parent'=>$folder];
        self::assertSame($folder . '/new_file_1.txt', $client->files('copy_node', $draft + $dest)['id']);
        $client->files('move_node', $draft + $dest, 409);
        $renamed = $client->files('rename_node', $draft + ['text'=>'renamed.txt']);
        $moved = $client->files('move_node', $renamed + $dest);
        self::assertSame($folder . '/renamed.txt', $moved['id']);
        $deleted = $client->files('delete_node', ['id'=>$folder]);
        self::assertDirectoryDoesNotExist($this->workspace . '/' . $folder);
        $run = function (string ...$args): string {
            $cmd = [PHP_BINARY, $this->root . '/index.php', ...$args];
            $proc = proc_open($cmd, [1=>['pipe','w']], $pipes, null, $this->env + getenv());
            $text = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($proc));
            return $text;
        };
        self::assertStringContainsString($deleted['recovery'], $run());
        $run('restore', $deleted['recovery']);
        self::assertSame('Hello!', file_get_contents($this->workspace . '/' . $moved['id']));
    }

    public function testConcurrentSavesAndQuota(): void
    {
        $path = $this->workspace . '/scratch/sample.txt';
        file_put_contents($path, 'sample');
        $left = $this->signedIn();
        $right = $this->signedIn();
        $url = '?route=files&operation=save_content';
        $fields = ['id'=>'scratch/sample.txt','revision'=>hash('sha256', 'sample')];
        self::assertSame([200,409], Client::race(
            $left->prepare($url, $fields + ['content'=>base64_encode('one')]),
            $right->prepare($url, $fields + ['content'=>base64_encode('two')])
        ));
        self::assertContains(file_get_contents($path), ['one','two']);
        $limited = $this->server(['FILEMAGICIAN_QUOTA_BYTES'=>'1']);
        $limited->cookie = $left->cookie;
        $limited->csrf = $left->csrf;
        $limited->files('create_node', ['id'=>'scratch','type'=>'file','text'=>'over.txt'], 507);
        self::assertFileDoesNotExist($this->workspace . '/scratch/over.txt');
    }

    public function testDirectoryLimit(): void
    {
        $client = $this->signedIn();
        for ($i = 0; $i < 5000; ++$i) touch($this->workspace . "/scratch/$i.txt");
        $client->files('create_node', ['id'=>'scratch','type'=>'file','text'=>'extra.txt'], 413);
        self::assertFileDoesNotExist($this->workspace . '/scratch/extra.txt');
        self::assertCount(5000, $client->files('get_node', ['id'=>'scratch']));
    }

    public function testPublishQueueRejectsStaleReviewAndRecoversInterruptedWrite(): void
    {
        $client = $this->server(['FILEMAGICIAN_SQLITE'=>'0','PATH'=>$this->home]);
        $client->login($this->password);
        $path = $this->workspace . '/scratch/current.txt';
        file_put_contents($path, 'original');
        $queue = $client->files('stage_content', ['id'=>'scratch/current.txt',
            'content'=>base64_encode('changed'), 'revision'=>hash('sha256', 'original')])['queue'];
        $client->files('stage_content', ['id'=>'scratch/new.txt','newfile'=>'1','content'=>base64_encode('new')]);
        $client->files('publish_batch', ['reviewed'=>$queue[0]['token']], 409);
        self::assertSame('original', file_get_contents($path));
        self::assertFileDoesNotExist($this->workspace . '/scratch/new.txt');

        $statePath = $this->env['FILEMAGICIAN_STATE'] . '/history-' . hash('sha256', realpath($this->workspace)) . '/publishing/state.json';
        $state = json_decode(file_get_contents($statePath), true, flags:JSON_THROW_ON_ERROR);
        $entry = $state['queue']['scratch/current.txt'];
        $state['transaction'] = ['rollback'=>false,'attempted'=>1,'batch'=>['entries'=>[
            $entry + ['original'=>$entry['baseline'],'mode'=>fileperms($path) & 0777],
            $state['queue']['scratch/new.txt'] + ['original'=>null,'mode'=>0644],
        ]]];
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
        file_put_contents($path, 'changed');
        $response = json_decode($client->request('?route=files&operation=publish_queue'), true, flags:JSON_THROW_ON_ERROR);
        self::assertCount(2, $response['queue']);
        self::assertSame([], $response['history']);
        self::assertSame('original', file_get_contents($path));
        self::assertFileDoesNotExist($this->workspace . '/scratch/new.txt');
    }

    public function testUploadDownloadThumbnailAndImageRevision(): void
    {
        $client = $this->signedIn();
        $route = '?route=uploads&directory=scratch';
        self::assertArrayHasKey('files', json_decode($client->request($route), true));
        $upload = function (string $name, string $data, int $status = 200) use ($client, $route): array {
            $file = new CURLStringFile($data, $name);
            return json_decode($client->request($route, ['files[]'=>$file], $status), true, flags: JSON_THROW_ON_ERROR);
        };
        self::assertArrayHasKey('error', $upload('unsupported.bin', 'data', 415));
        self::assertFileDoesNotExist($this->workspace . '/scratch/unsupported.bin');
        $client->request($route, [
            'files[0]'=>new CURLStringFile('valid', 'first.txt'),
            'files[1]'=>new CURLStringFile('unsupported', 'second.bin'),
        ], 415);
        self::assertFileDoesNotExist($this->workspace . '/scratch/first.txt');
        $record = $upload('sample.txt', 'sample')['files'][0];
        self::assertStringStartsWith('/?route=download&', $record['url']);
        self::assertSame('sample', $client->request(ltrim($record['url'], '/')));
        $client->request('scratch/sample.txt', status:404);
        $upload('sample.txt', 'second');
        self::assertSame('second', file_get_contents($this->workspace . '/scratch/sample (1).txt'));
        $png = file_get_contents(self::PROJECT . '/public/images/logo.png');
        $image = $upload('sample.png', $png)['files'][0];
        self::assertStringStartsWith("\x89PNG", $client->request(ltrim($image['thumbnailUrl'], '/')));
        $file = ['id'=>$image['id']];
        $preview = $client->files('get_content', $file);
        self::assertSame($png, $client->request(ltrim($preview['content'], '/')));
        $fields = $file + ['img'=>'data:image/png;base64,' . base64_encode($png)];
        $client->files('save_image', $fields + ['revision'=>'obsolete'], 409);
        $client->files('save_image', $fields + ['revision'=>$preview['info']['revision']]);
    }
}
