<?php
declare(strict_types=1);

use FileMagician\Mail\Connections;
use FileMagician\Mail\DeliveryQueue;
use FileMagician\Pages\FormEntries;
use FileMagician\Pages\FormStorage;
use PHPUnit\Framework\TestCase;

final class FormDeliveryTest extends TestCase
{
    private string $base;
    private string $site;
    private string $state;
    private string $previousRoot;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/fm-form-' . bin2hex(random_bytes(8));
        $this->site = $this->base . '/site';
        mkdir($this->site, 0700, true);
        $this->previousRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $_SERVER['DOCUMENT_ROOT'] = $this->site;
        $this->state = FormStorage::directory($this->site);
    }

    protected function tearDown(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->previousRoot;
        if (is_dir($this->state)) {
            foreach (new FilesystemIterator($this->state) as $file) unlink($file->getPathname());
            rmdir($this->state);
        }
        rmdir($this->site);
        rmdir($this->base);
    }

    private function submission(): array
    {
        return ['form'=>'Support','page'=>'index.html','kind'=>'form','received'=>gmdate('c'),
            'answers'=>[['name'=>'message','label'=>'Message','value'=>'Need help']]];
    }

    public function testNewSqliteInboxReceivesAndRestoresSubmissions(): void
    {
        if (!FormEntries::sqliteAvailable()) self::markTestSkipped('PDO SQLite unavailable.');
        FormStorage::locked($this->state, 'limits', function () {
            $entries = new FormEntries($this->state);
            self::assertSame('files', $entries->backend());
            $entries->enableSqlite();
            self::assertSame('sqlite', $entries->backend());
        });

        $id = FormStorage::receive($this->site, $this->submission());
        FormStorage::locked($this->state, 'limits', function () use ($id) {
            $entries = new FormEntries($this->state);
            self::assertFileDoesNotExist($this->state . '/' . $id . '.json');
            self::assertSame($this->submission()['answers'], $entries->read($id)['answers']);
            $entries->change($id, 'read');
            self::assertSame([$id . '-read'], $entries->ids());
            self::assertSame([], $entries->ids(true));
            $records = iterator_to_array($entries->backup());
            self::assertSame(['added'=>0,'skipped'=>1,'total'=>1], $entries->restore($records));
            $entries->change($id . '-read', 'delete');
            self::assertSame(['added'=>1,'skipped'=>0,'total'=>1], $entries->restore($records));
            self::assertSame([$id . '-read'], $entries->ids());
        });
    }

    public function testActiveFileInboxCannotSwitchStorage(): void
    {
        $id = FormStorage::receive($this->site, $this->submission());
        try {
            FormStorage::locked($this->state, 'limits', fn() => (new FormEntries($this->state))->enableSqlite());
            self::fail('Expected a storage conflict for an active file inbox.');
        } catch (\RuntimeException $error) {
            self::assertSame(409, $error->getCode());
        }
        $entries = new FormEntries($this->state);
        self::assertSame('files', $entries->backend());
        self::assertSame([$id], $entries->ids());
    }

    public function testCaptureFailureRetryAndUncertainRecoveryAreIndependentOfSubmission(): void
    {
        Connections::update($this->state, [
            'action'=>'saveConnection','reference'=>'preview','name'=>'Preview','mode'=>'capture','from'=>'preview@example.org',
            'timeout'=>'2','interval'=>'10',
        ]);
        $id = FormStorage::receive($this->site, $this->submission());
        $queue = new DeliveryQueue($this->state);
        $enqueue = fn() => $queue->enqueue('owner@example.org','Test','Body','<p>Test</p>','preview',false,'temporary',$id,'test');
        $job = $enqueue();
        self::assertSame($job, $enqueue());
        self::assertSame('retry', $queue->run('immediate', $job)['state']);
        self::assertSame('retry', $queue->run('manual', $job)['state']);
        $queue->change($job,'retry');
        $captured = $queue->run('manual', $job);
        self::assertSame('captured', $captured['state']);
        self::assertStringContainsString('owner@example.org', $captured['mime']);
        self::assertSame(['attempting','temporary','retry','attempting','captured'], array_column($captured['history'],'state'));
        self::assertSame([$id], (new FormEntries($this->state))->ids());
        self::assertSame('captured', $queue->run('manual', $job)['state']);
        $permanent = $queue->enqueue('owner@example.org','Permanent failure','Body','','preview',false,'failed');
        self::assertSame('failed', $queue->run('immediate', $permanent)['state']);
        self::assertSame('failed', $queue->run('manual', $permanent)['state']);

        $interrupted = $queue->enqueue('owner@example.org','Other','Body','','preview',false);
        $saved = $queue->get($interrupted);
        FormStorage::save($this->state . '/mail-' . $interrupted . '.job', array_replace($saved, [
            'state'=>'attempting','lease'=>time() - 1,
        ]));
        self::assertSame('uncertain', $queue->run('manual', $interrupted)['state']);
        $this->expectExceptionMessage('This job cannot be changed in its current state.');
        $queue->change($interrupted, 'retry');
    }

    public function testPendingIntakeRecoversAndStaysInCaptureMode(): void
    {
        Connections::update($this->state, [
            'action'=>'saveConnection','reference'=>'live','name'=>'Hosted','mode'=>'smtp',
            'from'=>'sender@example.org','host'=>'smtp.example.org','username'=>'secret-user','password'=>'secret-password',
        ]);
        $id = FormStorage::receive($this->site, $this->submission(), ['to'=>'owner@example.org','reference'=>'live']);
        $queue = new DeliveryQueue($this->state);
        self::assertSame([], $queue->summary()['jobs']);
        $intent = $this->state . '/mail-intake-' . $id . '.intent';
        $copy = FormStorage::read($intent);
        $job = $queue->materializeIntake();
        self::assertNotNull($job);
        self::assertFileDoesNotExist($intent);
        FormStorage::save($intent, $copy);
        self::assertSame($job, $queue->materializeIntake());
        self::assertSame('captured', $queue->run('manual', $job)['state']);
        self::assertCount(1, $queue->summary()['jobs']);
    }

    public function testProjectDefaultsCanBeOverriddenWithoutCopyingCredentials(): void
    {
        $nested = $this->site . '/deployed';
        mkdir($nested, 0700);
        $dir = FormStorage::directory($nested);
        try {
            Connections::update($this->state, [
                'action'=>'saveConnection','reference'=>'smtp','name'=>'Project SMTP','mode'=>'smtp',
                'from'=>'sender@example.org','host'=>'smtp.example.org','username'=>'secret-user','password'=>'secret-password',
            ]);
            Connections::update($this->state, ['action'=>'saveDefaults','hosted'=>'smtp']);
            $site = Connections::update($dir, ['action'=>'saveDefaults','inheritProject'=>'1'], $this->state);
            self::assertSame(['smtp'], $site['inherited']);
            self::assertSame('smtp', $site['hosted']);
            self::assertSame([], FormStorage::read($dir . '/mail-settings.state')['connections']);
            self::assertStringNotContainsString('secret', json_encode($site, JSON_THROW_ON_ERROR));
            Connections::update($dir, ['action'=>'saveConnection','reference'=>'smtp',
                'name'=>'Capture override','mode'=>'capture','from'=>'local@example.org']);
            self::assertSame('capture', Connections::load($dir)['connections']['smtp']['mode']);
            self::assertSame('smtp', Connections::load($this->state)['connections']['smtp']['mode']);
        } finally {
            foreach (new FilesystemIterator($dir) as $file) unlink($file->getPathname());
            rmdir($dir);
            rmdir($nested);
        }
    }

    public function testReplacesSecretWithoutReturningItAndRejectsHeaderInjection(): void
    {
        $input = ['action'=>'saveConnection','reference'=>'sender','name'=>'Sender','mode'=>'smtp',
            'from'=>'sender@example.org','host'=>'smtp.example.org','username'=>'owner','password'=>'first-secret'];
        $view = Connections::update($this->state, $input);
        self::assertTrue($view['connections']['sender']['hasPassword']);
        self::assertArrayNotHasKey('password', $view['connections']['sender']);
        Connections::update($this->state, array_replace($input, ['password'=>'new-secret']));
        Connections::update($this->state, array_replace($input, ['password'=>'']));
        self::assertSame('new-secret', Connections::load($this->state)['connections']['sender']['password']);
        $this->expectExceptionMessage('Check the recipient, subject, message length and simulation.');
        (new DeliveryQueue($this->state))->enqueue("test@example.org\r\nBcc: other@example.org",'Test','Body','','sender',false);
    }
}
