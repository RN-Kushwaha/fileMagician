<?php
declare(strict_types=1);

use Tests\SiteTest;

final class ProjectNotesTest extends SiteTest
{
    public function testManageBuilderProjectsRenamesAndDuplicatesSavedDrafts(): void
    {
        $this->unpack();
        $client = $this->signedIn();
        $builder = $client->request('?route=builder&scope=account');
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $builder, $token);
        $client->csrf = $token[1];
        $base = '?route=builderDraft&scope=account';
        $projects = $base . '&collection=projects';
        $id = str_repeat('c', 32);
        $source = $base . '&site=' . $id;
        $read = static fn(string $url, ?array $fields = null): array => json_decode($client->request($url,$fields), true, flags:JSON_THROW_ON_ERROR);
        $draft = ['name'=>'Original','layouts'=>[['id'=>'shared']], 'files'=>['css/site.css'=>'p{color:red}']];
        $saved = $read($source, ['text'=>json_encode($draft), 'revision'=>$read($source)['revision']]);
        $read($projects, ['text'=>json_encode([['id'=>$id,'name'=>'Original']]), 'revision'=>$read($projects)['revision']]);
        $rename = $read($source, ['action'=>'rename','name'=>'Renamed','revision'=>$saved['revision']]);
        self::assertSame('Renamed',$rename['projects'][0]['name']);
        self::assertSame($rename['revision'],$read($source)['revision']);
        $copy = $read($source, ['action'=>'duplicate'])['project'];
        self::assertSame('Renamed copy',$copy['name']);
        self::assertNotSame($id,$copy['id']);
        self::assertSame(array_replace($draft,['name'=>'Renamed copy']),json_decode($read($base . '&site=' . $copy['id'])['text'],true));
        self::assertSame(array_replace($draft,['name'=>'Renamed']),json_decode($read($source)['text'],true));
        self::assertSame('Renamed copy 2',$read($source, ['action'=>'duplicate'])['project']['name']);
        $client->request($source, ['action'=>'rename','name'=>'Stale','revision'=>$saved['revision']],409);
    }

    public function testDeleteNamedBuilderProjectRemovesItsDraftAndRejectsStaleWrites(): void
    {
        $this->unpack();
        $client = $this->signedIn();
        $builder = $client->request('?route=builder&scope=account');
        preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $builder, $token);
        $client->csrf = $token[1];
        $base = '?route=builderDraft&scope=account';
        $projects = $base . '&collection=projects';
        $id = str_repeat('a', 32);
        $keep = str_repeat('b', 32);
        $read = static fn(string $url): array => json_decode($client->request($url), true, flags:JSON_THROW_ON_ERROR);
        $write = static fn(string $url, string $text, string $revision): array => json_decode(
            $client->request($url, ['text'=>$text,'revision'=>$revision]), true, flags:JSON_THROW_ON_ERROR);
        $site = $base . '&site=' . $id;
        $other = $base . '&site=' . $keep;
        $saved = $write($site, '{"name":"Delete this draft"}', $read($site)['revision']);
        $survivor = $write($other, '{"name":"Keep this draft"}', $read($other)['revision']);
        $entry = ['id'=>$keep,'name'=>'Keep'];
        $write($projects, json_encode([['id'=>$id,'name'=>'Delete'], $entry], JSON_THROW_ON_ERROR), $read($projects)['revision']);
        $client->request($base, ['action'=>'delete','revision'=>$saved['revision']], 400);
        $client->request($site, ['action'=>'delete','revision'=>str_repeat('0', 64)], 409);
        self::assertSame($saved, $read($site));
        $client->request($site, ['action'=>'delete','revision'=>$saved['revision']]);
        $client->request($site, status:410);
        $client->request($site, ['text'=>'{}','revision'=>$saved['revision']], 410);
        self::assertSame([$entry], json_decode($read($projects)['text'], true));
        self::assertSame($survivor, $read($other));
        $client->request($site, ['action'=>'delete','revision'=>$saved['revision']]);
    }

    public function testNotesArePrivateProjectScopedAndRevisionChecked(): void
    {
        $app = $this->unpack();
        foreach (['alpha', 'beta'] as $folder) mkdir($this->workspace . '/' . $folder);
        $site = $this->signedIn();
        $site->request('?route=notes', status:403);
        foreach (['alpha'=>'Alpha', 'beta'=>'Beta'] as $folder => $name) {
            $site->request('?route=projects', ['action'=>'add', 'name'=>$name, 'folder'=>$folder], 303);
        }
        preg_match_all('/href="\/\?project=([a-z0-9-]+)"/', $site->request('?route=projects'), $links);
        self::assertCount(2, $links[1]);
        [$alpha, $beta] = $links[1];
        $tokenFor = static function (string $id) use ($site): string {
            self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $site->request('?project=' . $id), $token));
            return $token[1];
        };
        $alphaUrl = '?route=notes&project=' . $alpha;
        $betaUrl = '?route=notes&project=' . $beta;
        $alphaToken = $tokenFor($alpha);
        $betaToken = $tokenFor($beta);
        $empty = json_decode($site->request($alphaUrl), true, flags:JSON_THROW_ON_ERROR);
        self::assertSame('', $empty['text']);
        $fields = ['text'=>"Private café notes\n<strong>plain text</strong>", 'revision'=>$empty['revision']];
        $site->csrf = $betaToken;
        $site->request($alphaUrl, $fields, 403);
        $site->csrf = $alphaToken;
        $site->request($alphaUrl, ['text'=>str_repeat('x', FileMagician\Modules\Notes\Repositories\ProjectNotes::MAX_BYTES + 1)] + $fields, 400);
        $site->request($alphaUrl, $fields);
        $site->request($alphaUrl, ['text'=>'stale draft'] + $fields, 409);
        self::assertSame($fields['text'], json_decode($site->request($alphaUrl), true)['text']);
        self::assertSame($empty, json_decode($site->request($betaUrl), true));
        $site->request($alphaUrl . '&scope=broken', status:400);
        $accountUrl = '?route=notes&scope=account';
        $site->request($accountUrl, ['text'=>'Shared notebook', 'revision'=>$empty['revision']], 403);
        self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $site->request('?route=projects'), $token));
        $site->csrf = $token[1];
        $site->request($accountUrl, ['text'=>'Shared notebook', 'revision'=>$empty['revision']]);
        foreach ([$alphaUrl, $betaUrl] as $projectUrl) {
            self::assertSame('Shared notebook', json_decode($site->request($projectUrl . '&scope=account'), true)['text']);
        }
        $projects = json_decode((new PDO('sqlite:' . $this->home . '/state/system.sqlite'))
            ->query("SELECT value FROM settings WHERE name='config.projects'")->fetchColumn(), true, flags:JSON_THROW_ON_ERROR);
        $alphaId = array_search($alpha, array_map(static fn(array $project): string => $project['slug'], $projects), true);
        self::assertIsString($alphaId);
        $filename = 'notes-' . $alphaId . '.txt';
        self::assertSame($fields['text'], file_get_contents($this->home . '/state/' . $filename));
        self::assertFileDoesNotExist($this->workspace . '/alpha/' . $filename);
        self::assertFileDoesNotExist($app . $filename);
        $site->cookie = '';
        $site->request($alphaUrl, status:302);
    }
}
