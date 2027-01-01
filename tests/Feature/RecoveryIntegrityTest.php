<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\TestWith;
use Tests\SiteTest;

final class RecoveryIntegrityTest extends SiteTest
{
    private PDO $source;
    private PDO $target;
    private Tests\Client $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = new PDO('sqlite:'.$this->workspace.'/source.db');
        $this->source->exec("CREATE TABLE colors(id INTEGER PRIMARY KEY, label TEXT COLLATE NOCASE NOT NULL,
            code TEXT COLLATE RTRIM UNIQUE, note TEXT DEFAULT 'COLLATE xyz');
            INSERT INTO colors VALUES(1,'RED','r ' ,NULL),(4,'amber','a',NULL)");
        $this->target = new PDO('sqlite:'.$this->workspace.'/target.db');
        $this->target->exec('PRAGMA user_version=1');
        $this->env['FM_DATABASES'] = json_encode([
            ['name'=>'Source','driver'=>'sqlite','path'=>'source.db','backupRoot'=>$this->workspace],
            ['name'=>'Target','driver'=>'sqlite','path'=>'target.db']]);
        $this->site = $this->signedIn();
    }

    private function api(string $operation,array $args=[],int $status=200,string $connection='env-0'): array|string
    {
        $raw = $this->site->request('?route=databaseApi',compact('operation','connection')+$args,$status);
        return $operation==='downloadData' && $status===200 ? $raw : json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
    }

    private function upload(string $bytes,string $connection='env-0'): array
    {
        $file = $this->api('startUpload',['size'=>strlen($bytes)],200,$connection);
        $this->api('uploadChunk',$file+['chunk'=>base64_encode($bytes),'offset'=>0],200,$connection);
        return $file;
    }

    #[TestWith(['csv','DELETE FROM colors WHERE id=1'])]
    #[TestWith(['jsonl',"INSERT INTO colors(id,label) VALUES(3,'black')"])]
    #[TestWith(['csv','UPDATE colors SET id=3 WHERE id=1'])]
    public function testSkipDecisionsAreBoundToRowPositions(string $format,string $change): void
    {
        $body = $format==='csv' ? "id,label\n2,blue\n1,green\n3,pink\n"
            : '{"id":2,"label":"blue"}'."\n".'{"id":1,"label":"green"}'."\n".'{"id":3,"label":"pink"}';
        $args = $this->upload($body)+compact('format')+['table'=>'colors','duplicates'=>'skip'];
        $plan = $this->api('reviewData',$args);
        self::assertSame(1,$plan['skipped']);
        $this->source->exec($change);
        $attempt = $args+['preview'=>$plan['token'],'decisions'=>'000'];
        $this->api('applyData',$attempt,409);
        $this->api('applyData',$attempt,409);
        self::assertSame(0,$this->source->query('SELECT count(*) FROM colors WHERE id=2')->fetchColumn());
        $fresh = $this->api('reviewData',$args);
        $result = $this->api('applyData',$args+['preview'=>$fresh['token']]);
        self::assertSame($fresh['count'],$result['count']);
    }

    private function portable(bool $legacy, bool $ambiguous=false): array
    {
        $backup = $this->api('exportData',['format'=>'fmbackup','tables'=>'["colors"]']);
        $body = $this->api('downloadData',['transfer'=>$backup['transfer']]);
        if ($legacy) {
            $lines = explode("\n",trim($body));
            $table = json_decode($lines[1],true);
            unset($table['model']['collations']);
            if ($ambiguous) $table['ddl'] = str_replace('NOCASE','unknown_sort',$table['ddl']);
            $lines[1] = json_encode($table);
            $footer = json_decode(array_pop($lines),true);
            $body = implode("\n",$lines)."\n";
            $footer['sha256'] = hash('sha256',$body);
            $body .= json_encode($footer)."\n";
        }
        return $this->upload($body,'env-1')+['format'=>'fmbackup'];
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testColumnComparisonRoundTrip(bool $legacy): void
    {
        $args = $this->portable($legacy)+['fresh'=>'1'];
        $plan = $this->api('reviewData',$args,200,'env-1');
        $copy = $this->api('applyData',$args+['preview'=>$plan['token']],200,'env-1');
        self::assertSame('rows and column collations',$copy['verification']);
        self::assertSame(1,$this->target->query("SELECT count(*) FROM colors WHERE label='red'")->fetchColumn());
        self::assertSame(['amber','RED'],$this->target->query('SELECT label FROM colors ORDER BY label')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(0,$this->target->exec("INSERT OR IGNORE INTO colors VALUES(5,'blue','r',NULL)"));
    }

    public function testUncertainCollationAllowsOnlyMatchingImport(): void
    {
        $args = $this->portable(true,true);
        $error = $this->api('reviewData',$args+['fresh'=>'1'],400,'env-1');
        self::assertStringContainsString('colors.label',json_encode($error));
        $this->target->exec($this->source->query("SELECT sql FROM sqlite_schema WHERE name='colors'")->fetchColumn());
        $review = $this->api('reviewData',$args,200,'env-1');
        self::assertSame(2,$this->api('applyData',$args+['preview'=>$review['token']],200,'env-1')['count']);
    }

    public function testRemovedArchiveRevokesBothTicketsWithoutAffectingAnotherCopy(): void
    {
        $this->api('backupPolicy',['minutes'=>'0','keep'=>'1','days'=>'30','restore'=>'1','revision'=>'']);
        $one = $this->api('saveBackup')['archives'][0];
        $two = $this->api('saveBackup')['archives'][0];
        $archive = $one['id'];
        $review = $this->api('prepareRecovery',compact('archive')+['destination'=>'removed.db']);
        $download = $this->api('openBackup',compact('archive'));
        $other = $this->api('openBackup',['archive'=>$two['id']]);
        $this->signedIn()->request('?route=databaseApi',['operation'=>'removeBackup','connection'=>'env-0','archive'=>$archive,'confirm'=>$one['sha256']]);
        $this->api('restoreRecovery',['transfer'=>$review['transfer'],'preview'=>$review['review'],'confirm'=>'removed.db'],410);
        $this->api('downloadData',$download,410);
        self::assertFileDoesNotExist($this->workspace.'/removed.db');
        self::assertSame($two['sha256'],hash('sha256',$this->api('downloadData',$other)));
    }
}
