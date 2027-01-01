<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\SiteTest;

require_once __DIR__ . '/../Support/SignedUpdate.php';

final class SignedUpdateTest extends SiteTest
{
    use Tests\SignedUpdate;

    private const INSTALL = ['action'=>'install','tag'=>'v0.2.0'];

    public function testInstallRequiresCsrfRecentLoginAndTheExactNewerSignedTarget(): void
    {
        $client = $this->signedSite();
        $client->request('?route=updates', self::INSTALL, 302);
        $client->login($this->password);
        $csrf = $client->csrf;
        $client->csrf = 'incorrect';
        $client->request('?route=updates', self::INSTALL, 403);
        $client->csrf = $csrf;
        foreach (['v0.1.9','v0.3.0','../outside',[]] as $tag) {
            $client->request('?route=updates', ['tag'=>$tag] + self::INSTALL, 409);
        }
        $file = $this->env['FM_STATE'].'/update-check.json';
        $cache = json_decode(file_get_contents($file), true);
        foreach ([['hasSignature'=>false], ['checkedAt'=>time()-86401,'attemptedAt'=>time()-86401]] as $override) {
            file_put_contents($file, json_encode($override + $cache));
            $client->request('?route=updates', self::INSTALL, 409);
        }
        file_put_contents($file, json_encode($cache));
        $session = $this->home . '/sess_' . explode('=', $client->cookie, 2)[1];
        $started = time() - 301;
        file_put_contents($session,preg_replace('/started\|i:\d+;/',"started|i:$started;",file_get_contents($session)));
        $client->request('?route=updates', self::INSTALL, 428);
        self::assertFileDoesNotExist($this->home.'/requests');
        self::assertSame($this->initial, file_get_contents($this->root.'/index.php'));
    }

    public function testInterruptedSwapRecoversOnNextRequestWithoutOverwritingLaterEdits(): void
    {
        $client = $this->signedSite();
        $client->login($this->password);
        $state = $this->env['FM_STATE'];
        $journal = $state . '/filemagician-' . substr(hash('sha256', realpath($this->root)),0,12) . '-pending-update.json';
        $backup = 'app-backup-' . bin2hex(random_bytes(16));
        $entry = $this->root.'/index.php';
        $before = hash('sha256',$this->initial);
        $after = hash('sha256',$this->candidate);
        foreach ([true,false] as $customized) {
            file_put_contents($state.'/'.$backup.'.restore', $this->initial);
            file_put_contents($journal,json_encode(compact('before','after','backup')));
            $program = $this->candidate . ($customized ? ' ' : '');
            file_put_contents($entry,$program);
            $message = $client->request('',null,503);
            self::assertStringContainsString($customized ? 'recovery stopped' : 'Reload this page', $message);
            self::assertSame($customized ? $program : $this->initial,file_get_contents($entry));
        }
        self::assertFileDoesNotExist($journal);
        self::assertStringContainsString('v0.1.9</a>', $client->request());
    }

    public function testSignedUpgradePreservesCustomFilesAndBacksUpPreviousCode(): void
    {
        $client = $this->signedSite();
        $client->login($this->password);
        $dir = $this->env['FM_STATE'];
        $db = new PDO('sqlite:' . $dir . '/system.sqlite');
        $db->exec("CREATE TABLE client_data(value TEXT); INSERT INTO client_data VALUES('preserved')");
        $db->exec("INSERT INTO settings(name,value) VALUES('config.settings','{\"timezone\":\"Europe/Paris\"}')");
        $files = [$this->root.'/library/custom.png', glob($this->root.'/library/*/*')[0],
            $this->root.'/assets/js/client.js', $this->root.'/client.sqlite', $this->workspace.'/upload.jpg',
            $dir.'/custom-settings.json', $dir.'/custom.db'];
        foreach ($files as $file) file_put_contents($file, 'client data');
        $result = json_decode($client->request('?route=updates', self::INSTALL),true);
        self::assertSame('v0.2.0', $result['installed']);
        self::assertSame($this->initial, file_get_contents($dir . '/' . $result['backup']));
        self::assertSame($this->candidate, file_get_contents($this->root . '/index.php'));
        self::assertSame('new script', file_get_contents($this->root . '/' . self::EXTRA));
        foreach ($files as $file) self::assertSame('client data', file_get_contents($file));
        self::assertSame('preserved', $db->query('SELECT value FROM client_data')->fetchColumn());
        self::assertSame('{"timezone":"Europe/Paris"}', $db->query("SELECT value FROM settings WHERE name='config.settings'")->fetchColumn());
        self::assertStringContainsString('v0.2.0</a>', $client->request());
        $client->request('?route=updates', self::INSTALL, 409);
        self::assertSame([], glob($dir.'/*pending-update*'));
        self::assertSame([], glob($dir.'/.update-*'));
    }

    public function testRecoveryAuthorizesNewSignerAcrossSkippedGenerations(): void
    {
        $client = $this->signedSite('rotate');
        $client->login($this->password);
        $result = json_decode($client->request('?route=updates', self::INSTALL), true);
        self::assertSame('v0.2.0', $result['installed']);
        self::assertStringContainsString('const FM_KEY_GENERATION=4;', $this->candidate);
        self::assertSame($this->candidate, file_get_contents($this->root . '/index.php'));
        self::assertStringContainsString('v0.2.0</a>', $client->request());
    }

    public function testFailedLiveProbeRollsBackImmediately(): void
    {
        $client = $this->signedSite('fail-live');
        $client->login($this->password);
        $media = $this->root . '/library/custom.png';
        file_put_contents($media, 'client artwork');
        self::assertStringContainsString('previous version is active', $client->request('?route=updates', self::INSTALL, 503));
        self::assertSame($this->initial, file_get_contents($this->root . '/index.php'));
        self::assertSame('client artwork', file_get_contents($media));
        self::assertStringContainsString('v0.1.9</a>', $client->request());
        self::assertCount(1,glob($this->env['FM_STATE'].'/app-backup-*.bak'));
    }

    public static function failures(): iterable
    {
        foreach (['traversal','link','missing','tampered','signature','conflict','changed','redirect','symlink','custom-rules','extra-file',
            'wrong-root','rollback','substitution','wrong-header','proof','bad-zip-signature'] as $case) yield $case=>[$case];
    }

    #[DataProvider('failures')]
    public function testRejectsUnsafeInstallations(string $case): void
    {
        $client = $this->signedSite($case);
        $client->login($this->password);
        $entry = $this->root . '/index.php';
        $path = $this->root . '/' . self::EXTRA;
        if ($case === 'signature') file_put_contents($this->archive.'.sig',random_bytes(64));
        if ($case === 'proof' || $case === 'bad-zip-signature') {
            $data = json_decode(file_get_contents($this->archive.'.sig'), true);
            $data[$case === 'proof' ? 'authorization' : 'signature'] = base64_encode(random_bytes(64));
            file_put_contents($this->archive.'.sig', json_encode($data));
        }
        if ($case === 'tampered') file_put_contents($this->archive, 'changed', FILE_APPEND);
        if ($case === 'changed') file_put_contents($entry, ' ', FILE_APPEND);
        if ($case === 'custom-rules') file_put_contents($this->root . '/library/.htaccess', '# custom rules');
        if ($case === 'extra-file') file_put_contents($this->root . '/client.sqlite', 'client data');
        if ($case === 'conflict') file_put_contents($path, 'client');
        if ($case === 'symlink') symlink($this->workspace . '/client', $path);
        if ($case === 'redirect') touch($this->home . '/bad-redirect');
        $original = file_get_contents($entry);
        $client->request('?route=updates', self::INSTALL, $case === 'redirect' ? 503 : 409);
        self::assertSame($original, file_get_contents($entry));
        if ($case === 'custom-rules') self::assertSame('# custom rules', file_get_contents($this->root . '/library/.htaccess'));
        if ($case === 'extra-file') self::assertSame('client data', file_get_contents($this->root . '/client.sqlite'));
        if ($case === 'conflict') self::assertSame('client',file_get_contents($path));
        else self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($this->workspace . '/client');
        self::assertFileDoesNotExist($this->home . '/outside');
        self::assertSame([],glob($this->env['FM_STATE'].'/.update-*'));
    }
}
