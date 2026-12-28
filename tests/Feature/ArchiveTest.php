<?php
declare(strict_types=1);

/**
 * Check supported archive formats and verify rollback after rejected entries and
 * interrupted publication.
 */
use Tests\SiteTest;

final class ArchiveTest extends SiteTest
{
    public function testCreateZipWithFoldersAndConflictProtection(): void
    {
        $client = $this->signedIn();
        $dir = $this->workspace . '/scratch';
        mkdir($dir . '/nested');
        file_put_contents($dir . '/nested/test.txt', 'archive body');
        file_put_contents($dir . '/empty.csv', '');
        $fields = ['directory'=>'scratch', 'text'=>'result.zip', 'names'=>'["nested","empty.csv"]'];
        $result = $client->files('compress', $fields);
        self::assertSame('scratch/result.zip', $result['id']);
        $archive = new ZipArchive();
        self::assertTrue($archive->open($dir . '/result.zip'));
        self::assertSame('archive body', $archive->getFromName('nested/test.txt'));
        self::assertSame('', $archive->getFromName('empty.csv'));
        $archive->close();
        $before = hash_file('sha256', $dir . '/result.zip');
        $client->files('compress', $fields, 409);
        self::assertSame($before, hash_file('sha256', $dir . '/result.zip'));
        $fields['text'] = 'refused.zip';
        $client->files('compress', ['names'=>'["../test.txt"]'] + $fields, 400);
        symlink($dir . '/empty.csv', $dir . '/nested/link.csv');
        $client->files('compress', $fields, 400);
        self::assertFileDoesNotExist($dir . '/refused.zip');
        self::assertSame([], glob($this->home . '/state/history-*/pending-*'));
    }

    public function testStreamedEntriesRespectQuotaAndRollback(): void
    {
        $dir = $this->workspace . '/scratch';
        $payload = str_repeat("stream\n", 200000);
        $this->zip($dir . '/large.zip', ['first.txt'=>'ok', 'nested/empty.txt'=>'', 'nested/large.txt'=>$payload]);
        $limited = $this->server(['FM_QUOTA_BYTES'=>'131072']);
        $limited->login($this->password);
        $fields = ['directory'=>'scratch', 'id'=>'large.zip'];
        $limited->files('extract', $fields, 507);
        self::assertFileDoesNotExist($dir . '/first.txt');
        self::assertDirectoryDoesNotExist($dir . '/nested');
        self::assertSame([], glob($this->home . '/state/history-*/pending-*'));
        $this->signedIn()->files('extract', $fields);
        self::assertSame(0, filesize($dir . '/nested/empty.txt'));
        self::assertSame(hash('sha256', $payload), hash_file('sha256', $dir . '/nested/large.txt'));
    }

    public function testExtractionAndRollback(): void
    {
        $client = $this->signedIn();
        $dir = $this->workspace . '/scratch';
        $extract = fn(string $id, int $status = 200) => $client->files('extract', ['directory'=>'scratch','id'=>$id], $status);
        $this->zip($dir . '/sample.zip', ['extracted.txt'=>'test']);
        $extract('sample.zip');
        self::assertSame('test', file_get_contents($dir . '/extracted.txt'));
        $extract('sample.zip', 409);
        file_put_contents($dir . '/data.sql.gz', gzencode('sql'));
        $tar = new PharData($this->home . '/source.tar');
        $tar->addFromString('nested/sample.txt', 'sample');
        unset($tar);
        file_put_contents($dir . '/files.tar.gz', gzencode(file_get_contents($this->home . '/source.tar')));
        foreach (['data.sql.gz', 'files.tar.gz', 'files.tar'] as $archive) $extract($archive);
        self::assertSame('sql', file_get_contents($dir . '/data.sql'));
        self::assertSame('sample', file_get_contents($dir . '/files/nested/sample.txt'));
        $this->zip($dir . '/conflict.zip', ['partial/sub.txt'=>'first', 'extracted.txt'=>'changed']);
        $extract('conflict.zip', 409);
        self::assertDirectoryDoesNotExist($dir . '/partial');
        self::assertSame('test', file_get_contents($dir . '/extracted.txt'));
        $this->zip($dir . '/blocked.zip', ['safe.txt'=>'first', 'unsupported.bin'=>'second']);
        $extract('blocked.zip', 415);
        self::assertFileDoesNotExist($dir . '/safe.txt');
        self::assertFileDoesNotExist($dir . '/unsupported.bin');
    }

    public function testInterruptedExtraction(): void
    {
        $client = $this->signedIn();
        $client->files('create_node', ['id'=>'scratch','type'=>'file','text'=>'unfinished.txt']);
        $file = $this->workspace . '/scratch/unfinished.txt';
        $journal = glob($this->home . '/state/history-*')[0] . '/archive.jsonl';
        file_put_contents($journal, json_encode(['scratch/unfinished.txt', fileinode($file)]) . "\n");
        $client->files('get_node', ['id'=>'scratch']);
        self::assertFileDoesNotExist($file);
        self::assertFileDoesNotExist($journal);
    }
}
