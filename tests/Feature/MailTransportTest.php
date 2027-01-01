<?php
declare(strict_types=1);

use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Providers\ImapMailbox;
use FileMagician\Modules\Mail\Providers\TemplateLink;
use FileMagician\Modules\Mail\Providers\Transport;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailTransportTest extends Tests\SiteTest
{
    private $fixture;
    private array $pipes = [];
    private string $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = realpath($this->home);
        $_SERVER['DOCUMENT_ROOT'] = $this->workspace;
        $this->state = FormStorage::directory(realpath($this->workspace));
        putenv('FM_MAIL_MODE');
        file_put_contents($this->home . '/fixture.cnf',"[req]\ndistinguished_name=subject\nx509_extensions=test\n[subject]\n[test]\nsubjectAltName=DNS:mail.example.invalid,DNS:api.brevo.com,DNS:api.postmarkapp.com\nbasicConstraints=CA:TRUE\n");
        $cert = proc_open(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-config','fixture.cnf',
            '-subj','/CN=mail.example.invalid','-keyout','key.pem','-out','cert.pem'],[2=>['pipe','w']],$pipes,$this->home);
        $log = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        self::assertSame(0,proc_close($cert),$log);
        $this->fixture = proc_open(['node',__DIR__ . '/../Support/mail-services.mjs'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['file',$this->home . '/fixture.log','a']],$this->pipes,$this->home);
        stream_set_timeout($this->pipes[1],10);
        $ports = fgets($this->pipes[1]);
        self::assertNotFalse($ports,file_get_contents($this->home . '/fixture.log'));
        define('FIXTURE_PORTS',json_decode($ports,true,flags:JSON_THROW_ON_ERROR));
        define('FIXTURE_CA',$this->home . '/cert.pem');
        require __DIR__ . '/../Support/mail-loopback.php';
        $from = 'sender@example.invalid';
        $base = ['action'=>'saveConnection','name'=>'Fixture','from'=>$from,'username'=>'fixture','password'=>'fixture-password',
            'host'=>'mail.example.invalid','tls'=>'smtps','port'=>FIXTURE_PORTS['smtp'],'apiToken'=>'test-api-key'];
        foreach (['smtp','brevo','postmark'] as $mode) {
            Connections::update($this->state,['mode'=>$mode,'reference'=>$mode]+$base);
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->fixture)) {
            foreach ($this->pipes as $pipe) fclose($pipe);
            proc_terminate($this->fixture);
            proc_close($this->fixture);
        }
        parent::tearDown();
    }

    public function testInterruptedDeliveryReleasesQueueAndCannotBeSentTwice(): void
    {
        $site = $this->signedIn();
        $queue = new DeliveryQueue($this->state);
        $id = $queue->enqueue('fixture@example.invalid','Hold provider acknowledgement','Test','','postmark',true);
        $script = <<<'PHP'
            require 'vendor/php/autoload.php';
            define('FIXTURE_PORTS',json_decode($argv[1],true));
            define('FIXTURE_CA',$argv[2]);
            require 'tests/Support/mail-loopback.php';
            (new FileMagician\Modules\Mail\Services\DeliveryQueue($argv[3]))->run('manual',$argv[4]);
            PHP;
        $worker = proc_open([PHP_BINARY,'-r',$script,json_encode(FIXTURE_PORTS),FIXTURE_CA,$this->state,$id],
            [1=>['pipe','w'],2=>['redirect',1]],$pipes,self::PROJECT);
        self::assertIsResource($worker);
        $accepted = $this->home.'/accepted-pending';
        try {
            $until = microtime(true)+5;
            while (!is_file($accepted) && microtime(true)<$until && proc_get_status($worker)['running']) usleep(10000);
            self::assertFileExists($accepted);
            // The first sender is still awaiting a reply. Neither a second queue
            // writer nor an authenticated folder read should need that reply.
            $next = $queue->enqueue('second@example.invalid','Other work','Test','','',false,captureOnly:true);
            self::assertSame('captured',$queue->run('manual',$next)['state']);
            $site->files('get_node',['id'=>'#']);
            self::assertSame('attempting',$queue->run('manual',$id)['state']);
            self::assertTrue(proc_get_status($worker)['running']);
        } finally {
            proc_terminate($worker);
            fclose($pipes[1]);
            proc_close($worker);
        }
        $job = $queue->get($id);
        $job['lease'] = time()-1;
        SiteDatabase::open($this->state)->put('mail_jobs',$id,$job);
        self::assertSame('uncertain',$queue->run('worker',$id)['state']);
        self::assertSame('uncertain',$queue->run('manual',$id)['state']);
        try {
            $queue->change($id,'retry');
            self::fail('An unacknowledged delivery must not be retried.');
        } catch (RuntimeException $error) {
            self::assertSame(409,$error->getCode());
        }
        self::assertSame(1,$queue->get($id)['attempts']);
        self::assertSame("accepted\n",file_get_contents($accepted));
    }

    public function testAuthenticatedTransportsAndHttpsLinkChecks(): void
    {
        $queue = new DeliveryQueue($this->state);
        foreach (['smtp','brevo','postmark'] as $mode) {
            $connection = Connections::load($this->state)['connections'][$mode];
            self::assertStringContainsString($mode === 'smtp' ? 'authenticated' : 'accepted',Transport::check($connection));
            $id = $queue->enqueue('alex@example.invalid','Test','Fixture text','',$mode,true);
            self::assertSame('accepted',$queue->run('immediate',$id)['state']);
        }
        self::assertStringContainsString('Fixture text',file_get_contents($this->home . '/accepted.eml'));
        self::assertStringContainsString('Broken link',TemplateLink::check(['type'=>'button','url'=>'https://mail.example.invalid/missing']));
        self::assertStringContainsString('Reachable',TemplateLink::check(['type'=>'image','url'=>'https://mail.example.invalid/logo']));
    }

    public function testGroupEnvelopeKeepsBlindCopiesPrivateAndRejectsPartialSmtpDelivery(): void
    {
        $queue = new DeliveryQueue($this->state);
        $to = 'a@example.invalid, b@example.invalid';
        $cc = 'copy@example.invalid';
        $bcc = 'blind@example.invalid';
        $id = $queue->enqueue($to,'Group','Text','','smtp',true,action:'compose-test',cc:$cc,bcc:$bcc);
        self::assertSame('accepted',$queue->run('immediate',$id)['state']);
        $source = file_get_contents($this->home . '/accepted.eml');
        self::assertStringContainsString('To: ' . $to,$source);
        self::assertStringContainsString('Cc: ' . $cc,$source);
        self::assertStringNotContainsString($bcc,$source);
        self::assertSame(['a@example.invalid','b@example.invalid',$cc,$bcc],
            json_decode(file_get_contents($this->home . '/recipients.jsonl'),true,flags:JSON_THROW_ON_ERROR));
        self::assertSame(4,SiteDatabase::open($this->state)->get('settings', 'quota')['counts']['smtp']);

        $id = $queue->enqueue($to,'Rejected','Text','','smtp',true,action:'reply-test',bcc:'rejected@example.invalid');
        self::assertSame('failed',$queue->run('immediate',$id)['state']);
        self::assertSame($source,file_get_contents($this->home . '/accepted.eml'));
    }

    public function testAuthenticationLimitsFallbackAndConfirmedReplay(): void
    {
        $queue = new DeliveryQueue($this->state);
        $address = 'alex@example.invalid';
        $settings = Connections::load($this->state);
        $connection = $settings['connections']['smtp'];
        try {
            Transport::check(['password'=>'wrong-secret'] + $connection);
            self::fail('Invalid SMTP password accepted.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('authentication',$error->getMessage());
            self::assertStringNotContainsString('wrong-secret',$error->getMessage());
        }
        $capture = $queue->enqueue($address,'Reset','https://mail.example.invalid/reset','','',false,captureOnly:true);
        self::assertSame('captured',$queue->run('immediate',$capture)['state']);
        try {
            $queue->replay($capture,$address,'smtp',false);
            self::fail('Replay without confirmation accepted.');
        } catch (RuntimeException $error) {
            self::assertSame(400,$error->getCode());
        }
        $copy = $queue->replay($capture,$address,'smtp',true);
        self::assertSame('accepted',$queue->run('immediate',$copy)['state']);
        self::assertSame('captured',$queue->get($capture)['state']);
        self::assertStringContainsString('https://mail.example.invalid/reset',file_get_contents($this->home . '/accepted.eml'));

        Connections::update($this->state,['action'=>'saveConnection','reference'=>'limited','daily'=>'1','fallback'=>'postmark']+$connection);
        $id = $queue->enqueue('rejected@example.invalid','Rejected','Test','','limited',true);
        $first = $queue->run('immediate',$id);
        self::assertSame('retry',$first['state']);
        self::assertSame('postmark',$first['target']);
        self::assertSame('failed',$first['history'][1]['state']);
        $queue->change($id,'retry');
        self::assertSame('accepted',$queue->run('manual',$id)['state']);
        $id = $queue->enqueue($address,'Limit','Test','','limited',true);
        $limited = $queue->run('request',$id);
        self::assertSame('retry',$limited['state']);
        self::assertSame('limited',$limited['target']);
        self::assertSame(0,$limited['attempts']);
        self::assertStringContainsString('Daily sending limit',$limited['detail']);

        // Exercise PHP mail() with a local stdin sink. Never use the host's sendmail.
        $script = <<<'CODE'
            require 'vendor/php/autoload.php';
            if (ini_get('sendmail_path') !== '/bin/cat') exit(2);
            $connection = ['mode'=>'mail','sender'=>'Fixture','from'=>'sender@example.invalid','replyTo'=>''];
            $job = ['id'=>'local','to'=>'local@example.invalid','subject'=>'Mail fixture','text'=>'Local message','html'=>'','attachment'=>[]];
            if (!str_contains(FileMagician\Modules\Mail\Providers\Transport::check($connection),'is available')) exit(3);
            exit(FileMagician\Modules\Mail\Providers\Transport::send($job,$connection,'mail')['state'] === 'accepted' ? 0 : 4);
            CODE;
        $proc = proc_open([PHP_BINARY,'-d','sendmail_path=/bin/cat','-r',$script],[1=>['pipe','w']],$pipes,self::PROJECT);
        $mail = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0,proc_close($proc));
        self::assertStringContainsString('Local message',$mail);
    }

    public function testWebhookRetryAndScheduledInboundReplyAssociation(): void
    {
        Connections::update($this->state,['formActions'=>'live','webhook'=>'https://mail.example.invalid/hook','execution'=>'cron']);
        $queue = new DeliveryQueue($this->state);
        $entry = ['form'=>'Enquiry','page'=>'index.html','kind'=>'form','received'=>gmdate('c'),
            'answers'=>[['name'=>'message','label'=>'Message','value'=>'Test']]];
        $submission = FormStorage::receive(realpath($this->workspace),$entry);
        $id = $queue->enqueue('webhook@example.invalid','Hook',json_encode(compact('submission'),JSON_THROW_ON_ERROR),
            '','',true,submission:$submission,action:'form-hook-test');
        self::assertSame('retry',$queue->run('immediate',$id)['state']);
        $queue->change($id,'retry');
        self::assertSame('accepted',$queue->run('cron',$id)['state']);
        self::assertSame([$id,$id],file($this->home . '/hooks',FILE_IGNORE_NEW_LINES));
        $id = $queue->enqueue('alex@example.invalid','A scheduled reply','Body','','postmark',true,
            submission:$submission,action:'reply-fixture',notBefore:time()+60);
        self::assertSame('queued',$queue->run('cron',$id)['state']);
        SiteDatabase::open($this->state)->put('mail_jobs', $id, ['next'=>time()-1]+$queue->get($id));
        $sent = $queue->run('cron',$id);
        self::assertSame('accepted',$sent['state']);
        self::assertSame($sent['messageId'],trim(file_get_contents($this->home . '/message-id')));
        $event = ['RecordType'=>'Inbound','MessageID'=>'inbound-id','FromFull'=>['Email'=>'alex@example.invalid'],
            'Headers'=>[['Name'=>'In-Reply-To','Value'=>$sent['messageId']]],'TextBody'=>'Received your reply'];
        $events = new \FileMagician\Modules\Mail\Services\ProviderEvents($this->state,'postmark');
        $events->receive($event);
        $events->receive($event);
        $threads = new \FileMagician\Modules\Mail\Services\Threads($this->state);
        $replies = $threads->find($submission)['metadata']['incoming'];
        self::assertCount(1,$replies);
        self::assertSame('Received your reply',array_values($replies)[0]['text']);
    }

    public function testScheduledCampaignViaAuthenticatedSmtp(): void
    {
        Connections::update($this->state,['publicUrl'=>'https://mail.example.invalid','execution'=>'cron','formActions'=>'capture']);
        $entry = ['form'=>'Signup','page'=>'index.html','kind'=>'newsletter','received'=>gmdate('c'),
            'answers'=>[['name'=>'email','label'=>'Email','value'=>'member@example.invalid']]];
        $id = FormStorage::receive(realpath($this->workspace),$entry);
        $subscribers = new \FileMagician\Modules\Mail\Services\Subscribers($this->state);
        $subscribers->register(['list'=>'news','consent'=>'News','optIn'=>'single','expiry'=>48,'connection'=>''],
            $entry,$id,'member@example.invalid');
        $campaigns = new \FileMagician\Modules\Mail\Services\Campaigns($this->state);
        $design = (new \FileMagician\Modules\Mail\Repositories\TemplateStore($this->state))->save('',0,[
            'subject'=>'Fixture news','blocks'=>[['type'=>'text','text'=>'Local newsletter']],
        ]);
        $preview = $campaigns->preview('news','',$design['id'],'smtp');
        $queue = new DeliveryQueue($this->state);
        $queue->run('cron');
        $campaign = $campaigns->schedule($preview,$preview['revision'],time()+60,10,true);
        $jobs = array_values(array_filter($queue->summary()['jobs'],static fn($job) => $job['campaign'] === $campaign));
        self::assertCount(1,$jobs);
        $job = $jobs[0];
        self::assertSame('queued',$queue->run('cron',$job['id'])['state']);
        SiteDatabase::open($this->state)->put('mail_jobs', $job['id'], ['next'=>time()-1]+$job);
        self::assertSame('queued',$queue->run('manual',$job['id'])['state']);
        self::assertSame('accepted',$queue->run('cron',$job['id'])['state']);
        self::assertSame('finished',$campaigns->list()[0]['state']);
        self::assertStringContainsString('Local newsletter',file_get_contents($this->home . '/accepted.eml'));
    }

    public function testServerFoldersReadStateAndInterruptedSyncRecovery(): void
    {
        $mail = new ImapMailbox($this->state);
        $mail->save(['name'=>'Test','reference'=>'team','host'=>'mail.example.invalid','port'=>FIXTURE_PORTS['imap'],
            'username'=>'fixture','password'=>'fixture-password','keyword'=>'Service','label'=>'Help','scheduled'=>'1']);
        self::assertSame(['INBOX'],$mail->folders('team'));
        $revision = $mail->list()['team']['revision'];
        $mail->editFolder('team',$revision,'Support');
        $mail->editFolder('team',$revision,'Help desk','Support');
        self::assertSame(['INBOX','Help desk'],$mail->folders('team'));
        $mail->syncDue();
        $snapshot = $mail->list()['team']['snapshot'];
        $items = $snapshot['items'];
        self::assertSame('Service request',$items[0]['subject']);
        self::assertSame('Help',$items[0]['label']);
        self::assertTrue($items[0]['unread']);
        self::assertTrue($mail->refresh('team','INBOX',$revision)['items'][0]['unread']);
        $open = fn(?bool $read = null) => $mail->message('team','INBOX','42',$revision,$snapshot['validity'],$read);
        self::assertFalse($open(true)['unread']);
        self::assertFalse($mail->refresh('team','INBOX',$revision)['items'][0]['unread']);
        self::assertTrue($open(false)['unread']);
        self::assertTrue($mail->refresh('team','INBOX',$revision)['items'][0]['unread']);
        self::assertStringContainsString('Test body',base64_decode($open()['eml']));
        $before = $mail->list()['team']['snapshot'];
        touch($this->home . '/interrupt');
        try {
            $mail->refresh('team','INBOX',$revision);
            self::fail('Expected an interrupted refresh.');
        } catch (RuntimeException $error) {
            self::assertSame(503,$error->getCode());
        }
        self::assertSame($before,$mail->list()['team']['snapshot']);
        unlink($this->home . '/interrupt');
        self::assertFalse($mail->refresh('team','INBOX',$revision)['items'][0]['unread']);
        touch($this->home . '/reset');
        foreach ([
            [fn() => $open(false),409],
            [fn() => $mail->editFolder('team',$revision,'Archive','INBOX'),400],
            [fn() => $mail->editFolder('team',$revision,"X\r\nLOGOUT"),400],
            [fn() => $mail->refresh('team','INBOX','stale'),409],
        ] as [$operation,$status]) {
            try {
                $operation();
                self::fail('Invalid or stale mailbox change accepted.');
            } catch (RuntimeException $error) {
                self::assertSame($status,$error->getCode());
            }
        }
        self::assertSame('2',$mail->refresh('team','INBOX',$revision)['validity']);
        try {
            $mail->trash('team','INBOX','42',$revision,'2');
            self::fail('Ambiguous Trash destination accepted.');
        } catch (RuntimeException $error) { self::assertSame(409,$error->getCode()); }
        $mail->editFolder('team',$revision,'Trash');
        $mail->trash('team','INBOX','42',$revision,'2');
        self::assertSame([],$mail->list()['team']['snapshot']['items']);
        self::assertSame([],$mail->refresh('team','INBOX',$revision)['items']);
        $mail->remove('team');
        self::assertSame([],$mail->list());
    }
}
