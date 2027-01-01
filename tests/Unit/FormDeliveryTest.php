<?php
declare(strict_types=1);

use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Repositories\TemplateStore;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Services\Threads;
use FileMagician\Modules\Mail\Services\EmailTemplate;
use FileMagician\Modules\Mail\Services\TemplateStarters;
use FileMagician\Modules\Mail\Providers\TemplateLink;
use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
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

    public function testConversationOrderIsAppliedBeforePagination(): void
    {
        mkdir($this->state, 0700, true);
        $entries = new FormEntries($this->state);
        foreach (range(1, 26) as $index) {
            $entry = $this->submission();
            $entry['answers'][] = ['name'=>'name','label'=>'Name','value'=>'Sender ' . $index];
            $entry['answers'][] = ['name'=>'subject','label'=>'Subject','value'=>'Topic ' . (27 - $index)];
            $entries->add((1700000000 + $index) . '-' . str_repeat('a', 24), $entry);
        }
        $threads = new Threads($this->state);
        $first = $threads->list('inbox', 'help', 0, 'sender', 'asc');
        $last = $threads->list('inbox', 'help', 25, 'sender', 'asc');
        self::assertTrue($first['more']);
        self::assertFalse($last['more']);
        self::assertSame('Sender 1', $first['items'][0]['sender']);
        self::assertSame('Sender 26', $last['items'][0]['sender']);
        self::assertSame('Topic 26', $threads->list('inbox', '', 0, 'subject', 'desc')['items'][0]['subject']);
        self::assertSame('Sender 1', $threads->list('inbox', '', 0, 'received', 'asc')['items'][0]['sender']);
        $id = $first['items'][0]['id'];
        $threads->mark([$id], true);
        $threads->save($id, ['starred'=>'1','labels'=>'priority']);
        self::assertSame([$id], array_column($threads->list('starred', 'priority', 0)['items'], 'id'));
        self::assertFalse($threads->list('unread', '', 0)['more']);
        self::assertSame([], $threads->list('unread', 'priority', 0)['items']);
    }

    public function testStarterLayoutsAreEditableAndSafeToRender(): void
    {
        self::assertSame('classic', EmailTemplate::normalize([])['layout']);
        self::assertSame('classic', EmailTemplate::normalize(['layout'=>['poster']])['layout']);
        $fields = TemplateStarters::examples() + [
            'site.name'=>'Sample', 'name'=>'Alex', 'submission.answers'=>'Answer', 'submission.id'=>'SAMPLE-001',
            'email'=>'alex@example.invalid', 'verification_url'=>'https://example.invalid/verify',
            'unsubscribe_url'=>'https://example.invalid/leave',
        ];
        $layouts = [];
        foreach (TemplateStarters::gallery($fields) as $starter) {
            $template = EmailTemplate::normalize($starter['template']);
            $layouts[$template['layout']] = true;
            $rendered = EmailTemplate::render($template, $fields);
            self::assertSame([], $rendered['warnings'], $template['name']);
            self::assertSame($starter['preview'], $rendered['html']);
            self::assertLessThan(64000, strlen($rendered['html']));
            self::assertStringContainsString('width=device-width', $rendered['html']);
            self::assertStringNotContainsString('<script', $rendered['html']);
            self::assertNotSame('', $rendered['text']);
            self::assertStringNotContainsString('SAMPLE-001', json_encode($template));
            self::assertStringNotContainsString('example.invalid', json_encode($template));
        }
        self::assertCount(9, $layouts);
        $unsafe = EmailTemplate::render(['layout'=>'banner','accent'=>'"><img>', 'preheader'=>'{{name}}',
            'blocks'=>[['type'=>'header','text'=>'Hello']]], ['name'=>'<img>']);
        self::assertSame('<img>', $unsafe['preheader']);
        self::assertStringNotContainsString('<img>', $unsafe['html']);
        self::assertStringContainsString('background:#244eaa', $unsafe['html']);
    }

    public function testHeadingAndHighlightSurviveStorageAndEscapeFields(): void
    {
        $template = ['subject'=>'Your bill','accent'=>'#fffcee','layout'=>'banner','blocks'=>[
            ['type'=>'header','text'=>'Invoice','second'=>'{{name}}','artwork'=>'tiles'],
            ['type'=>'highlight','text'=>'Amount due','second'=>'{{balance}}'],
            ['type'=>'button','text'=>'View invoice','url'=>'https://example.invalid/receipt'],
        ]];
        $store = new TemplateStore($this->state);
        $record = $store->save('',0,$template);
        $saved = $store->get($record['id'])['template'];
        self::assertSame('tiles',$saved['blocks'][0]['artwork']);
        self::assertStringStartsWith("{{name}}\nInvoice\n\nAmount due\n{{balance}}",EmailTemplate::editableText($saved));
        $rendered = EmailTemplate::render($saved, ['name'=>'<b>North</b>','balance'=>'<img>']);
        self::assertStringStartsWith("<b>North</b>\nInvoice\n\nAmount due\n<img>", $rendered['text']);
        self::assertStringContainsString('&lt;b&gt;North&lt;/b&gt;',$rendered['html']);
        self::assertStringContainsString('&lt;img&gt;',$rendered['html']);
        self::assertStringContainsString('background:#fffcee;color:#000000',$rendered['html']);
        $saved['blocks'][0]['artwork'] = 'url(https://example.invalid/untrusted)';
        self::assertStringNotContainsString('untrusted',EmailTemplate::render($saved,[])['html']);
    }

    public function testTemplateRichTextAndCustomSourceKeepTokensAndFilterUntrustedContent(): void
    {
        $store = new TemplateStore($this->state);
        $template = ['subject'=>'Hello {{name}}','blocks'=>[
            ['type'=>'text','text'=>'Hi {{name}}', 'rich'=>'<b onclick="bad()">Hi <i>{{name}}</i></b><br><u>Welcome</u><script>bad()</script>'],
            ['type'=>'button','text'=>'Details','url'=>'{{details_url}}','when'=>'member','equals'=>'yes'],
        ]];
        $first = $store->save('',0,$template);
        $input = $first['template'];
        $fields = ['name'=>'A & <B>','details_url'=>'https://example.org/details'];
        $message = EmailTemplate::render($input,$fields);
        self::assertSame("Hi A & <B>\nWelcome",$message['text']);
        self::assertStringContainsString('<b>Hi <i>A &amp; &lt;B&gt;</i></b><br><u>Welcome</u>', $message['html']);
        self::assertStringNotContainsString('bad()', $message['html']);
        self::assertSame("Hi {{name}}\nWelcome",EmailTemplate::editableText($input));
        $source = EmailTemplate::authoring($input,'source');
        self::assertStringContainsString('{{name}}',$source);
        self::assertStringContainsString('href="{{details_url}}"',$source);
        self::assertStringNotContainsString('data-field', $source);
        $input['customHtml'] = str_replace('Welcome','Cheers',$source)
            . '<tr><td style="color:#145522;background:url(https://example.org/img);position:fixed" onclick="bad()">'
            . '<a href="javascript:bad()">Click</a><script>bad()</script></td></tr>';
        $saved = $store->save($first['id'],1,$input);
        $custom = $store->get($saved['id'])['template'];
        self::assertSame($input['customHtml'],EmailTemplate::authoring($custom,'source'));
        $message = EmailTemplate::render($custom,$fields);
        self::assertStringContainsString('Cheers',$message['text']);
        self::assertStringContainsString('color:#145522',$message['html']);
        foreach (['Details','javascript:', 'bad()', 'onclick', 'url(', 'position:fixed', 'data-if'] as $unsafe) {
            self::assertStringNotContainsString($unsafe,$message['html']);
        }
        $member = EmailTemplate::render($custom,$fields + ['member'=>'yes']);
        self::assertStringContainsString('href="https://example.org/details"', $member['html']);
        self::assertStringContainsString('Details (https://example.org/details)',$member['text']);
        self::assertStringNotContainsString('data-if', $member['html']);
        $restored = $store->save($first['id'],2,[],1);
        self::assertSame($first['template'],$restored['template']);
    }

    public function testCustomSourceRetainsMultilineFieldsAndDynamicLinks(): void
    {
        $template = ['subject'=>'Message','blocks'=>[
            ['type'=>'text','text'=>'{{submission.answers}}'],
            ['type'=>'html','text'=>'<a href="{{destination}}">Details</a>'],
        ]];
        $template['customHtml'] = EmailTemplate::authoring($template,'source');
        self::assertStringContainsString('Details ({{destination}})',EmailTemplate::editableText($template));
        $message = EmailTemplate::render($template, [
            'submission.answers'=>"One\nTwo & three", 'destination'=>'https://example.org/a?x=1&y=2',
        ]);
        self::assertStringContainsString('One<br>Two &amp; three',$message['html']);
        self::assertStringContainsString('href="https://example.org/a?x=1&amp;y=2"',$message['html']);
        self::assertStringContainsString("One\nTwo & three",$message['text']);
        $message = EmailTemplate::render($template,['destination'=>'javascript:invalid()']);
        self::assertStringNotContainsString('javascript:', $message['html']);
    }

    public function testDocumentSourceProtectsHeadAndPreservesConditionalBodyAndPlainText(): void
    {
        $template = ['subject'=>'Test','preheader'=>'Reference {{id}}','blocks'=>[
            ['type'=>'header','text'=>'Hi {{name}}'],
            ['type'=>'text','text'=>'Secret {{detail}}','when'=>'member','equals'=>'yes'],
        ]];
        $source = EmailTemplate::authoring($template,'document');
        self::assertStringStartsWith('<!doctype html>', $source);
        self::assertStringContainsString('Hi {{name}}', $source);
        self::assertStringContainsString('{{email.preheader}}', $source);
        $template['customHtml'] = str_replace(['</head>','Hi {{name}}'], [
            '<title>Studio</title><style>h1{color:#012345} @media (max-width:480px){.cell{padding:6px!important}}'
            . 'p{background:url(https://example.invalid/x)}</style><base href="https://example.invalid/">'
            . '<meta http-equiv="refresh" content="0;url=https://example.invalid"><script>bad()</script></head>',
            '<i onclick="bad()">Welcome {{name}}</i>',
        ], $source);
        $template['fullDocument'] = true;
        $store = new TemplateStore($this->state);
        $saved = $store->save('',0,$template)['template'];
        self::assertSame($template['customHtml'],EmailTemplate::authoring($saved,'document'));
        $fields = ['name'=>'A & <B>', 'member'=>'no', 'id'=>'123'];
        $message = EmailTemplate::render($saved,$fields);
        self::assertStringContainsString('<title>Studio</title>', $message['html']);
        self::assertStringContainsString('h1{color:#012345}', $message['html']);
        self::assertStringContainsString('@media (max-width:480px){.cell{padding:6px!important}}', $message['html']);
        self::assertStringContainsString('Reference 123', $message['html']);
        self::assertStringContainsString('<i>Welcome A &amp; &lt;B&gt;</i>', $message['html']);
        self::assertSame('Welcome A & <B>', $message['text']);
        self::assertSame('Welcome {{name}}', EmailTemplate::editableText($saved));
        foreach (['Secret', 'bad()', '<script', '<base', '<meta http-equiv', 'https://example.invalid', 'data-if'] as $unsafe) {
            self::assertStringNotContainsString($unsafe,$message['html']);
        }
        self::assertNotEmpty($message['warnings']);
        $fields['member'] = 'yes';
        $fields['detail'] = 'example';
        self::assertStringContainsString('Secret example',EmailTemplate::render($saved,$fields)['html']);
        unset($template['customHtml'], $template['fullDocument']);
        $template['customHead'] = '<style>h1{font-size:35px}</style><script>bad()</script>';
        $template['blocks'][0]['text'] = 'Changed in Design';
        $message = EmailTemplate::render($template,$fields);
        self::assertStringContainsString('Changed in Design', $message['html']);
        self::assertStringContainsString('h1{font-size:35px}', $message['html']);
        self::assertStringNotContainsString('bad()', $message['html']);
    }

    public function testGeneratedSourcesPreserveAllStarterLayouts(): void
    {
        $fields = TemplateStarters::examples() + ['name'=>'Alex', 'email'=>'alex@example.org','site.name'=>'Studio','form.name'=>'Contact',
            'submission.id'=>'REF-1','submission.answers'=>'Hello','verification_url'=>'https://example.org/verify',
            'unsubscribe_url'=>'https://example.org/leave'];
        foreach (TemplateStarters::gallery($fields) as $starter) {
            $template = $starter['template'];
            $template['customHtml'] = EmailTemplate::authoring($template,'source');
            $message = EmailTemplate::render($template,$fields);
            self::assertSame([], $message['warnings'], $template['name']);
            self::assertStringContainsString('<h1 class="headline"', $message['html']);
            self::assertStringNotContainsString('{{',$message['html']);
            self::assertNotEmpty($message['text']);
            $template['customHtml'] = EmailTemplate::authoring($template,'document');
            $template['fullDocument'] = true;
            $document = EmailTemplate::render($template,$fields);
            self::assertSame([], $document['warnings'], $template['name']);
            self::assertSame(1, substr_count($document['html'], '<html'));
            self::assertStringContainsString('<!--[if mso]>', $document['html']);
            self::assertStringContainsString('@media only screen and (max-width:520px)', $document['html']);
            self::assertStringNotContainsString('{{', $document['html']);
            self::assertStringNotContainsString('font-size:', $document['text']);
        }
    }

    public function testTemplateGalleryAndVersionCheckedDeletion(): void
    {
        $store = new TemplateStore($this->state);
        $draft = ['name'=>'Saved design', 'blocks'=>[['type'=>'header','text'=>'Hi {{name}}']]];
        $first = $store->save('',0,$draft);
        $id = $first['id'];
        $store->save($id,1,$draft + ['subject'=>'Update']);
        $other = $store->save('',0,$draft);
        self::assertArrayNotHasKey('preview',$store->list()[0]);
        $gallery = $store->list(static fn($item) => EmailTemplate::render($item,['name'=>'<Alex>'])['html']);
        self::assertStringContainsString('Hi &lt;Alex&gt;', $gallery[0]['preview']);
        foreach ([['../invalid',2,400],[$id,1,409],[str_repeat('0',32),2,404]] as [$key,$version,$status]) {
            try {
                $store->delete($key,$version);
                self::fail('An invalid delete request succeeded.');
            } catch (RuntimeException $error) {
                self::assertSame($status,$error->getCode());
            }
        }
        self::assertCount(2,$store->get($id)['versions']);
        $store->delete($id,2);
        self::assertSame(0, SiteDatabase::open($this->state)->run(
            'SELECT count(*) FROM template_versions WHERE template_id=?', [$id])->fetchColumn());
        self::assertSame([$other['id']],array_column($store->list(),'id'));
        $this->expectExceptionCode(404);
        $store->get($id);
    }

    public function testTemplateVersionsAndRenderingHaveOneEscapingBoundary(): void
    {
        $store = new \FileMagician\Modules\Mail\Repositories\TemplateStore($this->state);
        $draft = [
            'name'=>'Welcome','subject'=>'Hi {{name | there}}','preheader'=>'Your update',
            'blocks'=>[
                ['type'=>'text','text'=>'{{message}}'],
                ['type'=>'button','text'=>'View','url'=>'{{destination}}'],
                ['type'=>'html','text'=>'<p onclick="alert(1)">Hello {{name}}</p><script>alert(1)</script>'],
                ['type'=>'footer','text'=>'Hidden unless approved','when'=>'status','equals'=>'approved'],
            ],
        ];
        $first = $store->save('',0,$draft);
        $fields = ['name'=>"Alex\r\nBcc: x@example.invalid", 'message'=>'<img src=x>', 'destination'=>'javascript:alert(1)'];
        $rendered = \FileMagician\Modules\Mail\Services\EmailTemplate::render($first['template'],$fields);
        self::assertStringNotContainsString("\n",$rendered['subject']);
        self::assertStringContainsString('&lt;img src=x&gt;',$rendered['html']);
        self::assertStringNotContainsString('javascript:', $rendered['html']);
        self::assertStringNotContainsString('onclick=', $rendered['html']);
        self::assertStringNotContainsString('<script', $rendered['html']);
        self::assertStringNotContainsString('Hidden unless approved', $rendered['html']);
        self::assertContains('Add a button destination.', $rendered['warnings']);
        self::assertStringContainsString('Hi there', \FileMagician\Modules\Mail\Services\EmailTemplate::render($draft,[])['subject']);

        $second = $store->save($first['id'],1,array_replace($draft,['subject'=>'Changed']));
        self::assertSame(2,$second['version']);
        $third = $store->save($first['id'],2,[],1);
        self::assertSame($first['template'],$third['template']);
        self::assertSame(3,$third['version']);
        $this->expectExceptionCode(409);
        $store->save($first['id'],1,$draft);
    }

    public function testFormActionsQueueSeparatelyAndRateLimitVisitorReplies(): void
    {
        $entry = $this->submission();
        $entry['answers'][] = ['name'=>'email','label'=>'Email','value'=>'alex@example.invalid'];
        $entry['answers'][] = ['name'=>'department','label'=>'Department','value'=>'sales'];
        $base = ['enabled'=>true,'when'=>'department','equals'=>'sales','otherwise'=>false,'connection'=>'',
            'template'=>null,'field'=>'email','value'=>'','to'=>'owner@example.invalid'];
        $form = ['fields'=>['email'=>['type'=>'email']], 'actions'=>[
            array_replace($base,['id'=>'tag','type'=>'tag','value'=>'Sales lead']),
            array_replace($base,['id'=>'receipt','type'=>'receipt']),
            array_replace($base,['id'=>'notify','type'=>'notify']),
            array_replace($base,['id'=>'reply','type'=>'reply']),
            array_replace($base,['id'=>'other','type'=>'notify','otherwise'=>true]),
        ]];
        putenv('FM_MAIL_MODE=capture');
        try {
            $intent = \FileMagician\Modules\Forms\Services\FormActions::prepare($this->state,$form,$entry);
            self::assertSame(['Sales lead'],$entry['tags']);
            self::assertTrue($entry['downloadReceipt']);
            self::assertCount(2,$intent['actions']);
            $id = FormStorage::receive($this->site,$entry,$intent);
            $queue = new DeliveryQueue($this->state);
            $owner = $queue->materializeIntake($id);
            $reply = $queue->materializeIntake($id);
            self::assertNull($queue->materializeIntake($id));
            self::assertStringContainsString('Reply-To: alex@example.invalid',$queue->run('immediate',$owner)['mime']);
            $receipt = $queue->run('immediate',$reply);
            self::assertSame('captured',$receipt['state']);
            self::assertStringNotContainsString('Need help',$receipt['mime']);
            $second = FormStorage::receive($this->site,$entry,['actions'=>[$intent['actions'][1]]]);
            self::assertNull($queue->materializeIntake($second));
            self::assertCount(2,$queue->summary()['jobs']);
        } finally {
            putenv('FM_MAIL_MODE');
        }
    }

    public function testVisitorReplySkipsSiteIdentitiesAndSurvivesDisabledNotification(): void
    {
        putenv('FM_MAIL_MODE=capture');
        try {
            Connections::update($this->state,['action'=>'saveConnection','reference'=>'site','name'=>'Studio',
                'from'=>'site@example.invalid','replyTo'=>'team@example.invalid','mode'=>'capture']);
            $base = ['enabled'=>true,'when'=>'','field'=>'email','to'=>'owner@example.invalid'];
            $form = ['fields'=>['email'=>['type'=>'email']], 'actions'=>[
                $base + ['id'=>'notify','type'=>'notify','connection'=>'missing'],
                $base + ['id'=>'reply','type'=>'reply','connection'=>'site'],
            ]];
            $queue = new DeliveryQueue($this->state);
            foreach (['SITE@example.invalid','team@example.invalid','visitor@example.invalid'] as $address) {
                $entry = $this->submission();
                $entry['answers'][] = ['name'=>'email','label'=>'Email','value'=>$address];
                $intent = \FileMagician\Modules\Forms\Services\FormActions::prepare($this->state,$form,$entry);
                $id = FormStorage::receive($this->site,$entry,$intent);
                self::assertSame('disabled',$queue->run('immediate',$queue->materializeIntake($id))['state']);
                $reply = $queue->materializeIntake($id);
                if ($address === 'visitor@example.invalid') {
                    self::assertNotNull($reply);
                    $result = $queue->run('immediate',$reply);
                    self::assertSame('captured',$result['state']);
                    self::assertStringContainsString('Auto-Submitted: auto-generated',$result['mime']);
                } else {
                    self::assertNull($reply);
                }
            }
        } finally {
            putenv('FM_MAIL_MODE');
        }
    }

    public function testTemplateLinkChecksRejectDynamicAndPrivateTargetsAndReportBrokenImages(): void
    {
        foreach (['https://example.invalid/{{name}}','https://example.invalid/reset?token=private',
            'http://example.invalid','https://127.0.0.1','https://example.invalid:8443/','https://user:secret@example.invalid'] as $url) {
            try {
                TemplateLink::check(['type'=>'button','url'=>$url]);
                self::fail('Unsafe template link accepted.');
            } catch (RuntimeException $error) {
                self::assertSame(400,$error->getCode());
            }
        }
        self::assertStringContainsString('Broken link',TemplateLink::result(404,'',false));
        self::assertStringContainsString('Expected an image',TemplateLink::result(200,'text/html',true));
        self::assertStringContainsString('Reachable',TemplateLink::result(200,'image/png',true));
        self::assertStringContainsString('Redirect',TemplateLink::result(302,'',false));
        self::assertStringContainsString('Could not verify',TemplateLink::result(405,'',false));
    }

    public function testWebhookAndAppointmentStayInCaptureAndEndpointStaysPrivate(): void
    {
        foreach (['http://example.org/hook','https://127.0.0.1/hook','https://user:secret@example.org/hook','https://example.org:8080/'] as $url) {
            self::assertFalse(\FileMagician\Modules\Mail\Providers\PublicHttps::valid($url));
        }
        putenv('FM_MAIL_MODE=capture');
        try {
            $settings = Connections::update($this->state,['webhook'=>'https://example.invalid/private-hook','formActions'=>'live']);
            self::assertTrue($settings['hasWebhook']);
            self::assertStringNotContainsString('private-hook',json_encode($settings,JSON_THROW_ON_ERROR));
            $entry = $this->submission();
            $entry['answers'][] = ['name'=>'email','label'=>'Email','value'=>'visitor@example.invalid'];
            $base = ['enabled'=>true,'when'=>'','connection'=>'','field'=>'email'];
            $form = ['fields'=>['email'=>['type'=>'email']],'actions'=>[
                $base + ['id'=>'web','type'=>'webhook'],
                $base + ['id'=>'time','type'=>'appointment'],
            ]];
            $intent = \FileMagician\Modules\Forms\Services\FormActions::prepare($this->state,$form,$entry);
            $id = FormStorage::receive($this->site,$entry,$intent);
            $queue = new DeliveryQueue($this->state);
            $hook = $queue->materializeIntake($id);
            self::assertSame('captured',$queue->run('immediate',$hook)['state']);
            $payload = json_decode($queue->get($hook,true)['text'],true,flags:JSON_THROW_ON_ERROR);
            self::assertSame($entry['answers'],$payload['answers']);
            self::assertSame($id,$payload['submission']);
            $reply = $queue->run('immediate',$queue->materializeIntake($id));
            self::assertSame('captured',$reply['state']);
            self::assertStringContainsString('appointment request',$reply['subject']);
            self::assertStringNotContainsString('Need help',$reply['mime']);
        } finally {
            putenv('FM_MAIL_MODE');
        }
    }

    public function testNewsletterConsentConfirmationAndSuppression(): void
    {
        putenv('FM_MAIL_MODE=capture');
        try {
            Connections::update($this->state,['publicUrl'=>'http://localhost:8000','formActions'=>'capture']);
            $list = new \FileMagician\Modules\Mail\Services\Subscribers($this->state);
            $entry = $this->submission();
            $submission = FormStorage::receive($this->site,$entry);
            $policy = ['list'=>'news','consent'=>'Send me the newsletter','optIn'=>'double','expiry'=>48,'connection'=>'',
                'siteName'=>'Studio', 'confirmedPage'=>'confirmed.html', 'unsubscribedPage'=>'bye.html',
                'verification'=>['subject'=>'Join {{site.name}}','blocks'=>[
                    ['type'=>'button','text'=>'Confirm','url'=>'{{verification_url}}'],
                    ['type'=>'image','url'=>'https://example.invalid/?token={{verification_url}}'],
                ]],
                'welcome'=>['subject'=>'Hello','text'=>'Welcome to {{site.name}}']];
            $list->register($policy,$entry,$submission,'alex@example.invalid');
            $members = $list->list('pending');
            self::assertCount(1,$members);
            self::assertSame('Send me the newsletter',$members[0]['consent'][0]['wording']);
            $queue = new DeliveryQueue($this->state);
            $jobs = $queue->summary()['jobs'];
            self::assertCount(1,$jobs);
            preg_match('/subscription=([a-f0-9]{64})/',$queue->get($jobs[0]['id'],true)['text'],$verify);
            $html = $queue->get($jobs[0]['id'],true)['html'];
            self::assertSame('Join Studio',$jobs[0]['subject']);
            self::assertSame(1,substr_count($html,$verify[1]));
            self::assertStringContainsString('href="http://localhost:8000/forms.php?subscription=', $html);
            self::assertSame('verify',$list->visit($verify[1],false));
            self::assertCount(1,$list->list('pending'));
            $redirect = '';
            self::assertSame('verify',$list->visit($verify[1],true,$redirect));
            self::assertSame('confirmed.html',$redirect);
            self::assertNull($list->visit($verify[1],true));
            self::assertCount(1,$list->list('active'));
            $welcome = array_values(array_filter($queue->summary()['jobs'], static fn($job) => str_contains($job['action'],'welcome')));
            self::assertCount(1,$welcome);
            preg_match('/subscription=([a-f0-9]{64})/',$queue->get($welcome[0]['id'],true)['text'],$unsubscribe);
            self::assertStringContainsString('Welcome to Studio',$queue->get($welcome[0]['id'],true)['text']);
            self::assertStringContainsString($unsubscribe[1],$queue->get($welcome[0]['id'],true)['html']);
            self::assertSame('unsubscribe',$list->visit($unsubscribe[1],true,$redirect));
            self::assertSame('bye.html',$redirect);
            self::assertFalse($list->allows($members[0]['id'],$welcome[0]['action']));
            self::assertSame(['added'=>1,'skipped'=>1], $list->import('news',['alex@example.invalid','new@example.invalid']));
            $list->update($members[0]['id'],'blocked',[]);
            $other = array_replace($policy,['list'=>'other']);
            $list->register($other,$entry,$submission,'alex@example.invalid');
            self::assertCount(2,$list->list());
        } finally {
            putenv('FM_MAIL_MODE');
        }
    }

    public function testExpiredVerificationIsNotDispatchedAndResendsInvalidateOldLinks(): void
    {
        putenv('FM_MAIL_MODE=capture');
        try {
            Connections::update($this->state,['publicUrl'=>'http://localhost:8000','formActions'=>'capture']);
            $subscribers = new \FileMagician\Modules\Mail\Services\Subscribers($this->state);
            $entry = $this->submission();
            $policy = ['list'=>'news','consent'=>'Newsletter','optIn'=>'double','expiry'=>1,'connection'=>''];
            $signup = function () use ($subscribers,$entry,$policy) {
                $subscribers->register($policy,$entry,FormStorage::receive($this->site,$entry),'alex@example.invalid');
            };
            $signup();
            $signup();
            $queue = new DeliveryQueue($this->state);
            $jobs = $queue->summary()['jobs'];
            self::assertCount(1,$jobs);
            $job = $jobs[0];
            preg_match('/subscription=([a-f0-9]{64})/',$queue->get($job['id'],true)['text'],$token);
            $db = SiteDatabase::open($this->state);
            $digest = hash('sha256',$token[1]);
            $db->put('subscription_links', $digest, ['expires'=>time()-1] + $db->get('subscription_links', $digest));
            self::assertNull($subscribers->visit($token[1],true));
            self::assertFalse($subscribers->allows($job['subscriber'],$job['action']));
            $member = $job['subscriber'];
            $db->put('subscribers', $member, ['lastVerification'=>time()-901] + $db->get('subscribers', $member));
            $signup();
            self::assertCount(2,$queue->summary()['jobs']);
            self::assertFalse($db->has('subscription_links', $digest));
            self::assertCount(1,$subscribers->list('pending'));
        } finally {
            putenv('FM_MAIL_MODE');
        }
    }

    public function testExactListFilterAndCrossListSuppressionKeepConsentVisible(): void
    {
        $subscribers = new \FileMagician\Modules\Mail\Services\Subscribers($this->state);
        $entry = $this->submission();
        foreach (['news','news-extra'] as $name) {
            $policy = ['list'=>$name,'consent'=>'Newsletter','optIn'=>'single','expiry'=>48,'connection'=>''];
            $subscribers->register($policy,$entry,FormStorage::receive($this->site,$entry),'alex@example.invalid');
        }
        $items = $subscribers->list('active','','news');
        self::assertCount(1,$items);
        $subscribers->update($items[0]['id'],'blocked',['VIP']);
        self::assertCount(0,$subscribers->list('active'));
        self::assertCount(2,$subscribers->list('blocked'));
        self::assertSame(['added'=>0,'skipped'=>1],$subscribers->import('new-list',['Alex@example.invalid']));
        $emails = array_map(static fn($i) => 'member' . $i . '@example.invalid',range(1,500));
        self::assertSame(['added'=>500,'skipped'=>0],$subscribers->import('news',$emails));
        self::assertSame(['added'=>0,'skipped'=>500],$subscribers->import('news',$emails));
        self::assertSame($items[0]['consent'][0],$subscribers->list('blocked','VIP','news')[0]['consent'][0]);
    }

    public function testOtherwiseBranchAndCustomNotificationKeepOwnerReference(): void
    {
        putenv('FM_MAIL_MODE=capture');
        try {
            $entry = $this->submission();
            $entry['answers'][] = ['name'=>'department','label'=>'Department','value'=>'support'];
            $base = ['enabled'=>true,'when'=>'department','equals'=>'sales','connection'=>'','field'=>'',
                'template'=>['subject'=>'New inquiry','blocks'=>[['type'=>'text','text'=>'Contact us']]]];
            $form = ['actions'=>[
                $base + ['type'=>'notify','id'=>'sales','to'=>'sales@example.invalid','otherwise'=>false],
                $base + ['type'=>'assign','id'=>'team','value'=>'Support','otherwise'=>true],
                $base + ['type'=>'notify','id'=>'support','to'=>'support@example.invalid','otherwise'=>true],
            ]];
            $intent = \FileMagician\Modules\Forms\Services\FormActions::prepare($this->state,$form,$entry);
            self::assertCount(1,$intent['actions']);
            self::assertSame('Support',$entry['department']);
            $id = FormStorage::receive($this->site,$entry,$intent);
            $queue = new DeliveryQueue($this->state);
            $message = $queue->get($queue->materializeIntake($id),true);
            self::assertSame('support@example.invalid',$message['to']);
            self::assertStringContainsString($id,$message['text']);
            self::assertStringContainsString($id,$message['html']);
        } finally {
            putenv('FM_MAIL_MODE');
        }
    }

    public function testCampaignsRequirePreviewConfirmationAndRespectPauseAndUnsubscribe(): void
    {
        putenv('FM_MAIL_MODE=capture');
        try {
            Connections::update($this->state,['action'=>'saveConnection','reference'=>'local','name'=>'Local',
                'from'=>'sender@example.invalid','mode'=>'capture']);
            Connections::update($this->state,['publicUrl'=>'http://localhost:8000','execution'=>'cron','local'=>'local']);
            $list = new \FileMagician\Modules\Mail\Services\Subscribers($this->state);
            $entry = $this->submission();
            $policy = ['list'=>'news','consent'=>'Newsletter','optIn'=>'single','expiry'=>48,'connection'=>''];
            foreach (['alex','sam'] as $name) {
                $id = FormStorage::receive($this->site,$entry);
                $list->register($policy,$entry,$id,$name . '@example.invalid');
            }
            $list->import('news',['pending@example.invalid']);
            $campaigns = new \FileMagician\Modules\Mail\Services\Campaigns($this->state);
            $template = (new \FileMagician\Modules\Mail\Repositories\TemplateStore($this->state))->save('',0,[
                'subject'=>'Weekly','blocks'=>[['type'=>'text','text'=>'This week in review.']],
            ]);
            $preview = $campaigns->preview('news','',$template['id'],'local');
            self::assertCount(2,$preview['members']);
            $queue = new DeliveryQueue($this->state);
            $start = time() + 3600;
            foreach ([['stale',true],[$preview['revision'],false],[$preview['revision'],true]] as [$revision,$confirmed]) {
                try {
                    $campaigns->schedule($preview,$revision,$start,60,$confirmed);
                    self::fail('Stale previews, unconfirmed campaigns and missing schedulers must be rejected.');
                } catch (RuntimeException $error) {
                    self::assertSame(409,$error->getCode());
                }
            }
            $queue->run('cron');
            $db = SiteDatabase::open($this->state);
            $links = $db->count('subscription_links');
            $jobsBefore = $db->count('mail_jobs');
            $db->run("CREATE TEMP TRIGGER fail_second BEFORE INSERT ON mail_jobs
                WHEN (SELECT count(*) FROM mail_jobs) > $jobsBefore BEGIN SELECT RAISE(ABORT, 'full'); END");
            try {
                $campaigns->schedule($preview,$preview['revision'],$start - 60,60,true);
                self::fail('A partial campaign must roll back.');
            } catch (RuntimeException $error) {
                self::assertSame(503, $error->getCode());
            }
            $db->run('DROP TRIGGER fail_second');
            self::assertSame($jobsBefore, $db->count('mail_jobs'));
            self::assertSame($links, $db->count('subscription_links'));
            self::assertSame([], $campaigns->list());
            $first = $campaigns->schedule($preview,$preview['revision'],$start - 60,60,true);
            $trial = array_values(array_filter($queue->summary()['jobs'],static fn($job) => ($job['campaign'] ?? '') === $first));
            self::assertCount(2,$trial);
            foreach ($trial as $job) {
                $job['next'] = time() - 1;
                SiteDatabase::open($this->state)->put('mail_jobs', $job['id'], $job);
            }
            self::assertSame('captured',$queue->run('cron',$trial[0]['id'])['state']);
            self::assertSame('queued',$queue->run('cron',$trial[1]['id'])['state']);
            $campaigns->change($first,'cancelled');
            self::assertSame('cancelled',$queue->run('cron',$trial[1]['id'])['state']);
            self::assertSame('captured',$queue->get($trial[0]['id'])['state']);
            $campaign = $campaigns->schedule($preview,$preview['revision'],$start,60,true);
            self::assertSame(2,$campaigns->list()[0]['pending']);
            $campaigns->change($campaign,'paused');
            $jobs = array_values(array_filter($queue->summary()['jobs'],static fn($job) => ($job['campaign'] ?? '') === $campaign));
            foreach ($jobs as $job) {
                $job['next'] = time() - 1;
                SiteDatabase::open($this->state)->put('mail_jobs', $job['id'], $job);
            }
            self::assertNull($queue->run('cron'));
            $campaigns->change($campaign,'scheduled');
            self::assertNull($queue->run('manual'));
            $list->update($jobs[0]['subscriber'],'unsubscribed',[]);
            self::assertSame('cancelled',$queue->run('cron',$jobs[0]['id'])['state']);
            self::assertSame('captured',$queue->run('cron',$jobs[1]['id'])['state']);
            $sent = $queue->get($jobs[1]['id'],true);
            preg_match('/subscription=([a-f0-9]{64})/',$sent['text'],$unsubscribe);
            self::assertSame('unsubscribe',$list->visit($unsubscribe[1],true));
            self::assertCount(0,$campaigns->preview('news','',$template['id'],'local')['members']);
            self::assertSame('finished',$campaigns->list()[0]['state']);
        } finally {
            putenv('FM_MAIL_MODE');
        }
    }

    public function testReadableMailboxBodiesExcludeAttachmentsAndMarkup(): void
    {
        $mail = \FileMagician\Modules\Mail\Providers\ImapMailbox::class;
        $message = "Content-Type: multipart/mixed;\r\n boundary=\"msg\"\r\n\r\n--msg\r\n"
            . "Content-Type: text/plain\r\nContent-Disposition: attachment\r\n\r\nPrivate attachment\r\n--msg\r\n"
            . "Content-Type: text/plain\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nHello=21\r\n--msg--\r\n";
        self::assertSame('Hello!', $mail::bodyText($message));
        self::assertSame('Hi & bye',$mail::bodyText("Content-Type: text/html\n\n<style>p{}</style><p>Hi &amp; bye</p><img src=x>"));
        self::assertSame('Hello',$mail::bodyText("Content-Transfer-Encoding: base64\n\nSGVsbG8="));
        self::assertSame('',$mail::bodyText("Content-Type: application/octet-stream\n\nData"));
    }

    public function testInboxSummaryAndReadStateShareSubmissionStorage(): void
    {
        $entry = $this->submission() + ['replyAddress'=>'alex@example.invalid'];
        $entry['answers'][] = ['name'=>'name','label'=>'Name','value'=>'Alex'];
        $id = FormStorage::receive($this->site,$entry);
        $threads = new \FileMagician\Modules\Mail\Services\Threads($this->state);
        $threads->save($id,['notes'=>'For staff only']);
        $item = $threads->list('inbox','alex@example',0)['items'][0];
        self::assertSame('Alex',$item['sender']);
        self::assertSame('Need help',$item['preview']);
        self::assertArrayNotHasKey('notes',$item);
        $threads->mark([$id],true);
        self::assertSame([], $threads->list('unread','',0)['items']);
        self::assertTrue($threads->list('inbox','',0)['items'][0]['read']);
        self::assertSame('For staff only',$threads->find($id)['metadata']['notes']);
        $threads->mark([$id],false);
        self::assertSame([$id], (new FormEntries($this->state))->ids(true));
        try {
            $threads->mark([$id,'compose'],true);
            self::fail('Invalid batch accepted.');
        } catch (RuntimeException $error) {
            self::assertSame(409,$error->getCode());
            self::assertSame([$id], (new FormEntries($this->state))->ids(true));
        }
    }

    public function testAConversationDraftAndScheduledReplyStaySeparate(): void
    {
        $id = FormStorage::receive($this->site,$this->submission());
        $threads = new \FileMagician\Modules\Mail\Services\Threads($this->state);
        $threads->save($id,['notes'=>'Private note','draft'=>'Customer reply','starred'=>'1']);
        self::assertCount(1,$threads->list('starred','Need help',0)['items']);
        $queue = new DeliveryQueue($this->state);
        $at = time() + 600;
        Connections::update($this->state,['execution'=>'cron']);
        try {
            $queue->enqueue('alex@example.invalid','Too early','Text','','',false,submission:$id,
                action:'reply-no-scheduler',captureOnly:true,notBefore:$at);
            self::fail('Scheduling requires a recent scheduler run.');
        } catch (RuntimeException $error) {
            self::assertSame(409,$error->getCode());
        }
        $queue->run('cron');
        $job = $queue->enqueue('alex@example.invalid','Scheduled reply','Customer reply','','',false,
            submission:$id,action:'reply-test',captureOnly:true,notBefore:$at);
        $thread = $threads->find($id);
        self::assertSame('Private note',$thread['metadata']['notes']);
        self::assertSame($at,$thread['jobs'][0]['next']);
        self::assertSame('queued',$queue->run('manual',$job)['state']);
    }

    public function testConversationRetentionIsOptInAndSkipsActiveWork(): void
    {
        $threads = new \FileMagician\Modules\Mail\Services\Threads($this->state);
        $queue = new DeliveryQueue($this->state);
        $old = FormStorage::receive($this->site,$this->submission());
        $busy = FormStorage::receive($this->site,$this->submission());
        $new = FormStorage::receive($this->site,$this->submission());
        $restored = FormStorage::receive($this->site,$this->submission());
        $threads->move([$old,$busy,$new,$restored],'trash');
        foreach ([$old,$busy,$restored] as $id) {
            $db = SiteDatabase::open($this->state);
            $db->put('mail_threads', $id, ['trashedAt'=>time()-40*86400]+$db->get('mail_threads', $id));
        }
        $threads->save($restored,['folder'=>'archive']);
        $queue->enqueue('user@example.invalid','Future','Body','','',false,submission:$busy,action:'reply',
            captureOnly:true,notBefore:time()+600);
        self::assertSame(0,$threads->purgeTrash());
        Connections::update($this->state,['trashDays'=>'30']);
        self::assertSame(1,$threads->purgeTrash());
        self::assertSame(0,$threads->purgeTrash());
        self::assertNull((new FormEntries($this->state))->read($old));
        self::assertFalse($db->has('mail_threads', $old));
        self::assertCount(2,$threads->list('trash','',0)['items']);
        self::assertCount(1,$threads->list('archive','',0)['items']);
        $draft = $threads->save('compose',['draft'=>'Draft','subject'=>'Example','format'=>'html',
            'to'=>'owner@example.invalid','signature'=>'Site','confirmLive'=>'1']);
        self::assertSame('Draft',$threads->find('compose')['metadata']['draft']);
        self::assertSame('html',$draft['envelope']['format']);
        self::assertArrayNotHasKey('confirmLive',$draft['envelope']);
    }

    public function testTemplateDynamicFieldsAndEditablePlainTextPreservePlaceholders(): void
    {
        $entry = $this->submission();
        $entry['answers'][] = ['name'=>'choice','label'=>'Custom','value'=>'Sales'];
        $entry['answers'][] = ['name'=>'email','label'=>'Email','value'=>'visitor@example.invalid'];
        $fields = \FileMagician\Modules\Mail\Services\EmailTemplate::fields($entry,'REF-123',['name'=>'Studio','logo'=>'https://example.invalid/site/logo.png']);
        $template = ['subject'=>'{{form.name}} {{site.name}}','preheader'=>'{{submission.date}}',
            'blocks'=>[
                ['type'=>'logo','url'=>'{{site.logo}}','text'=>'Studio logo'],
                ['type'=>'text','text'=>'{{name | Visitor}} {{email}} {{fields.choice}} {{message}} {{submission.id}}'],
                ['type'=>'text','when'=>'choice','equals'=>'Sales','text'=>'Sales team'],
            ]];
        $rendered = \FileMagician\Modules\Mail\Services\EmailTemplate::render($template,$fields);
        self::assertSame([],$rendered['warnings']);
        self::assertSame('Support Studio',$rendered['subject']);
        self::assertStringContainsString('Visitor visitor@example.invalid Sales Need help REF-123',$rendered['text']);
        self::assertStringContainsString('Sales team',$rendered['html']);
        self::assertStringContainsString('src="https://example.invalid/site/logo.png"',$rendered['html']);
        self::assertStringContainsString($entry['received'],$rendered['html']);
        $text = \FileMagician\Modules\Mail\Services\EmailTemplate::editableText($template);
        self::assertStringContainsString('{{name | Visitor}}',$text);
        self::assertStringNotContainsString('Sales team',$text);
        self::assertStringNotContainsString('visitor@example.invalid',$text);
        $eml = \FileMagician\Modules\Mail\Providers\Transport::templateEml($rendered,'owner@example.invalid');
        self::assertStringContainsString('multipart/alternative',$eml);
        self::assertStringContainsString('text/plain',$eml);
        self::assertStringContainsString('text/html',$eml);
    }

    public function testOutgoingMailKeepsUtf8ForMultilingualHeaders(): void
    {
        $subject = 'お問い合わせ 감사합니다';
        $eml = \FileMagician\Modules\Mail\Providers\Transport::templateEml([
            'subject'=>$subject, 'text'=>'こんにちは', 'html'=>'', 'charset'=>'ISO-2022-JP',
        ], 'owner@example.invalid');
        self::assertStringContainsString('Subject: =?UTF-8?B?' . base64_encode($subject) . '?=', $eml);
        self::assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $eml);
    }

    public function testOnlyUnambiguousRepliesAreAssociatedAndBulkMovesKeepNotes(): void
    {
        $id = FormStorage::receive($this->site,$this->submission());
        $second = FormStorage::receive($this->site,$this->submission());
        $threads = new \FileMagician\Modules\Mail\Services\Threads($this->state);
        $threads->save($id,['notes'=>'Private','priority'=>'high','status'=>'waiting','labels'=>'Sales','assignee'=>'Alex']);
        $queue = new DeliveryQueue($this->state);
        $job = $queue->enqueue('alex@example.invalid','Subject','Body','','',false,
            submission:$id, action:'reply-test', captureOnly:true);
        $sent = $queue->run('manual',$job);
        self::assertStringContainsString('Message-ID: ' . $sent['messageId'],$sent['mime']);
        $item = ['from'=>'Alex <alex@example.invalid>','message-id'=>'<unique@example.invalid>',
            'date'=>'Today','subject'=>'Reply','in-reply-to'=>$sent['messageId']];
        self::assertArrayNotHasKey('submission',$threads->associate([$item],'support')[0]);
        // Simulate a prior SMTP acceptance without contacting a provider.
        unset($sent['mime']);
        $sent['state'] = 'accepted';
        SiteDatabase::open($this->state)->put('mail_jobs', $job, $sent);
        self::assertArrayNotHasKey('submission',$threads->associate([['from'=>'other@example.invalid'] + $item],'support')[0]);
        self::assertSame($id,$threads->associate([$item],'support')[0]['submission']);
        $threads->associate([$item],'support');
        $inbound = ['RecordType'=>'Inbound','MessageID'=>'incoming-event','FromFull'=>['Email'=>'alex@example.invalid'],
            'Headers'=>[['Name'=>'In-Reply-To','Value'=>$sent['messageId']],['Name'=>'Message-ID','Value'=>$item['message-id']]],
            'TextBody'=>'Matched inbound response'];
        (new \FileMagician\Modules\Mail\Services\ProviderEvents($this->state,'postmark'))->receive($inbound);
        $threads->move([$id,$second],'archive');
        self::assertCount(2,$threads->list('archive','',0)['items']);
        self::assertCount(1,$threads->list('archive','sales',0)['items']);
        $saved = $threads->find($id)['metadata'];
        self::assertSame('Private',$saved['notes']);
        self::assertCount(1,$saved['incoming']);
        self::assertSame('Matched inbound response',array_values($saved['incoming'])[0]['text']);
        self::assertSame('high',$saved['priority']);
        $this->expectExceptionCode(409);
        $threads->move([$id,'bogus'],'inbox');
    }

    public function testProviderEventsRequirePrivateCredentialsAndDeduplicatePerRecipient(): void
    {
        $password = bin2hex(random_bytes(24));
        $settings = Connections::update($this->state,['postmarkSecret'=>$password]);
        self::assertTrue($settings['hasPostmarkSecret']);
        self::assertStringNotContainsString($password,json_encode($settings,JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('postmarkSecretHash',$settings);
        $events = new \FileMagician\Modules\Mail\Services\ProviderEvents($this->state,'postmark');
        $server = ['REQUEST_METHOD'=>'POST','PHP_AUTH_USER'=>'postmark','PHP_AUTH_PW'=>$password,'HTTPS'=>'on'];
        self::assertTrue($events->authorized($server));
        self::assertFalse($events->authorized(['HTTPS'=>'off']+$server));
        self::assertFalse($events->authorized(['PHP_AUTH_PW'=>'wrong']+$server));
        $queue = new DeliveryQueue($this->state);
        $id = FormStorage::receive($this->site,$this->submission());
        $email = 'alex@example.invalid';
        $list = new \FileMagician\Modules\Mail\Services\Subscribers($this->state);
        $list->import('news',[$email]);
        $job = $queue->enqueue($email,'Subject','Body','','',false,submission:$id,action:'reply',captureOnly:true);
        $db = SiteDatabase::open($this->state);
        $db->put('mail_jobs', $job, ['provider'=>'postmark','providerId'=>'provider-id','state'=>'accepted'] + $queue->get($job));
        $delivery = ['RecordType'=>'Delivery','MessageID'=>'provider-id','Recipient'=>$email];
        $events->receive(['Recipient'=>'other@example.invalid']+$delivery);
        self::assertEmpty($queue->get($job)['history']);
        $events->receive($delivery);
        $events->receive($delivery);
        self::assertCount(1,$queue->get($job)['history']);
        $events->receive(['RecordType'=>'Bounce','MessageID'=>'provider-id','Email'=>$email,'TypeCode'=>1]);
        self::assertCount(1,$list->list('bounced'));
        self::assertSame(['delivered','bounced'],array_keys($queue->get($job)['events']));
        $brevoPassword = bin2hex(random_bytes(24));
        $settings = Connections::update($this->state,['brevoSecret'=>$brevoPassword]);
        self::assertArrayNotHasKey('brevoSecretHash',$settings);
        $brevo = new \FileMagician\Modules\Mail\Services\ProviderEvents($this->state,'brevo');
        self::assertFalse($brevo->authorized($server));
        self::assertTrue($brevo->authorized(['PHP_AUTH_USER'=>'brevo','PHP_AUTH_PW'=>$brevoPassword]+$server));
        $event = ['event'=>'delivered','email'=>$email,'message-id'=>'provider-id'];
        $brevo->receive($event);
        self::assertCount(2,$queue->get($job)['history']);
        $db->put('mail_jobs', $job, ['provider'=>'brevo','providerId'=>'<ref@example.invalid>','events'=>[],'history'=>[]]+$queue->get($job));
        $event['message-id'] = 'ref@example.invalid';
        $brevo->receive($event);
        $brevo->receive($event);
        $brevo->receive(['event'=>'soft_bounce']+$event);
        $brevo->receive(['event'=>'spam']+$event);
        self::assertSame(['delivered','soft-bounce','complained'],array_keys($queue->get($job)['events']));
        Connections::update($this->state,['clearPostmarkSecret'=>'1']);
        self::assertFalse($events->authorized($server));
    }

    public function testGroupCaptureAndProviderRecipients(): void
    {
        $queue = new DeliveryQueue($this->state);
        $id = $queue->enqueue('a@example.org, b@example.org,A@example.org,','Group','Text','','',false,
            action:'compose-test',captureOnly:true,cc:'c@example.org, d@example.org',bcc:'e@example.org,f@example.org');
        self::assertSame('captured',$queue->run('immediate',$id)['state']);
        $job = $queue->get($id,true);
        self::assertSame(6,$job['recipientCount']);
        self::assertStringContainsString('To: a@example.org, b@example.org',$job['mime']);
        self::assertStringContainsString('Cc: c@example.org, d@example.org',$job['mime']);
        self::assertStringNotContainsString('Bcc:',$job['mime']);
        foreach (['e@example.org','f@example.org'] as $private) {
            self::assertStringNotContainsString($private,$job['mime']);
            self::assertStringNotContainsString($private,json_encode($queue->summary(),JSON_THROW_ON_ERROR));
        }
        $connection = ['sender'=>'Team','from'=>'sender@example.org','replyTo'=>''];
        $postmark = \FileMagician\Modules\Mail\Providers\ProviderTransport::payload($job,['mode'=>'postmark'] + $connection);
        $brevo = \FileMagician\Modules\Mail\Providers\ProviderTransport::payload($job,['mode'=>'brevo'] + $connection);
        foreach (['To'=>'a,b','Cc'=>'c,d','Bcc'=>'e,f'] as $key=>$names) {
            $addresses = array_map(static fn($name) => $name . '@example.org',explode(',',$names));
            self::assertSame(implode(', ',$addresses),$postmark[$key]);
            self::assertSame($addresses,array_column($brevo[strtolower($key)],'email'));
        }
    }

    public function testInvalidCopyListsCannotQueuePartialMessages(): void
    {
        $queue = new DeliveryQueue($this->state);
        $tooMany = implode(',',array_map(static fn($i) => $i . '@example.org',range(1,50)));
        foreach ([
            ['','copy@example.org',''],['a@example.org,broken','',''],['a@example.org','b@example.org','B@example.org'],
            ['a@example.org',"b@example.org\r\nBcc: injected@example.org",''],['a@example.org','','broken'],
            ['a@example.org','',$tooMany],['a@example.org','',"\nother@example.org"],
        ] as [$to,$cc,$bcc]) {
            try {
                $queue->enqueue($to,'Test','Body','','',false,action:'compose-test',cc:$cc,bcc:$bcc);
                self::fail('Invalid recipients accepted.');
            } catch (RuntimeException $error) {
                self::assertSame(400,$error->getCode());
            }
        }
        self::assertSame([],$queue->summary()['jobs']);
    }

    public function testProviderPayloadsAndMailboxCredentialsStayPrivate(): void
    {
        $saved = Connections::update($this->state, ['action'=>'saveConnection','reference'=>'postmark','name'=>'Provider',
            'mode'=>'postmark','from'=>'sender@example.invalid','apiToken'=>'private-api-key']);
        self::assertTrue($saved['connections']['postmark']['hasApiToken']);
        self::assertStringNotContainsString('private-api-key',json_encode($saved,JSON_THROW_ON_ERROR));
        $resolved = Connections::load($this->state)['connections']['postmark'];
        $job = ['to'=>'owner@example.invalid','subject'=>'Receipt','text'=>'Text','html'=>'<p>Text</p>',
            'replyTo'=>'visitor@example.invalid','attachment'=>['name'=>'receipt.txt','bytes'=>'dGVzdA==']];
        $postmark = \FileMagician\Modules\Mail\Providers\ProviderTransport::payload($job,$resolved);
        self::assertSame('visitor@example.invalid',$postmark['ReplyTo']);
        self::assertSame('dGVzdA==',$postmark['Attachments'][0]['Content']);
        $brevo = \FileMagician\Modules\Mail\Providers\ProviderTransport::payload($job,array_replace($resolved,['mode'=>'brevo']));
        self::assertSame('visitor@example.invalid',$brevo['replyTo']['email']);
        self::assertSame('<p>Text</p>',$brevo['htmlContent']);

        $mailboxes = new \FileMagician\Modules\Mail\Providers\ImapMailbox($this->state);
        $mailboxes->save(['reference'=>'support','name'=>'Support','host'=>'imap.example.invalid',
            'username'=>'private-user','password'=>'private-password']);
        $view = json_encode($mailboxes->list(),JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('private-user',$view);
        self::assertStringNotContainsString('private-password',$view);
        $folders = <<<'IMAP'
            * LIST (\HasNoChildren) "/" "Inbox"
            * LIST (\HasNoChildren) "/" "[Gmail]/Sent Mail"
            * LIST (\Noselect) "/" "Container"
            * LIST () "/" Team
            * LIST () "/" "Team/../Inbox"
            IMAP;
        self::assertSame(['Inbox','[Gmail]/Sent Mail','Team'],\FileMagician\Modules\Mail\Providers\ImapMailbox::folderNames($folders));
        $ambiguous = \FileMagician\Modules\Mail\Providers\ImapMailbox::mailHeaders("In-Reply-To: <one>\r\nIn-Reply-To: <two>\r\n");
        self::assertSame('',$ambiguous['in-reply-to']);
        self::assertSame(['12','6','2'], \FileMagician\Modules\Mail\Providers\ImapMailbox::uids("* SEARCH 6 12 2\r\n"));
        self::assertSame('Hello world', \FileMagician\Modules\Mail\Providers\ImapMailbox::mailHeaders("Subject: Hello\r\n world\r\nFrom: visitor@example.invalid\r\n\r\nBody")['subject']);
    }

    public function testRichMessagesKeepFormattingAndEscapeSignature(): void
    {
        $message = EmailTemplate::richMessage('<b>Hello</b><br><u>{{name}}</u><ul><li>First</li><li>Second</li></ul>'
            . '<script>bad()</script><a href="javascript:void(0)" onclick="bad()">Unsafe</a>'
            . '<a href="https://example.org" style="position:absolute">Open</a>', '<img src=x>');
        self::assertStringContainsString('<b>Hello</b><br><u>{{name}}</u>', $message['html']);
        self::assertStringContainsString('&lt;img src=x&gt;', $message['html']);
        self::assertStringNotContainsString('bad()', $message['html']);
        self::assertStringNotContainsString('javascript:', $message['html']);
        self::assertStringNotContainsString('position:absolute', $message['html']);
        self::assertStringContainsString("First\nSecond", $message['text']);
        self::assertStringContainsString('Open (https://example.org)', $message['text']);
        $this->expectException(RuntimeException::class);
        EmailTemplate::richMessage(str_repeat('x',32001),'');
    }

    public function testNewSqliteInboxReceivesAndRestoresSubmissions(): void
    {
        $id = FormStorage::receive($this->site, $this->submission());
        self::assertSame(['mail.sqlite'], array_values(array_diff(scandir($this->state), ['.', '..'])));
        self::assertSame(0600, fileperms($this->state . '/mail.sqlite') & 0777);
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
    }

    public function testLegacyDataIsNeitherImportedNorModified(): void
    {
        mkdir($this->state, 0700);
        $id = '1700000000-' . str_repeat('a',24);
        $template = str_repeat('a',32);
        $legacy = [
            "$id.json"=>json_encode($this->submission(), JSON_THROW_ON_ERROR),
            "email-template-$template.state"=>json_encode(['id'=>$template,'version'=>1,'template'=>['name'=>'Legacy']], JSON_THROW_ON_ERROR),
            'inbox.sqlite'=>'legacy database',
            'mail-settings.state'=>'{"connections":{"legacy":true}}',
        ];
        foreach ($legacy as $file=>$data) file_put_contents($this->state . '/' . $file, $data);
        $entries = new FormEntries($this->state);
        self::assertSame([], $entries->ids());
        self::assertSame([], (new TemplateStore($this->state))->list());
        self::assertNull(SiteDatabase::open($this->state)->get('settings','settings'));
        $new = FormStorage::receive($this->site, $this->submission());
        self::assertSame([$new], $entries->ids());
        foreach ($legacy as $file=>$data) self::assertSame($data, file_get_contents($this->state . '/' . $file));
    }

    public function testSubmissionAndMailIntentShareOneTransaction(): void
    {
        $db = SiteDatabase::open($this->state);
        try {
            FormStorage::receive($this->site, $this->submission(), ['invalid'=>"\xff"]);
            self::fail('Invalid mail data should abort the transaction.');
        } catch (JsonException) {
            self::assertSame([], (new FormEntries($this->state))->ids());
            self::assertSame(0, $db->run('SELECT count(*) FROM submission_limits')->fetchColumn());
        }
        $id = FormStorage::receive($this->site, $this->submission(), ['actions'=>[]]);
        self::assertTrue($db->has('intake', $id));
        (new FormEntries($this->state))->change($id, 'delete');
        self::assertFalse($db->has('intake', $id));
    }

    public function testDatabaseRefusesLinkedJournal(): void
    {
        mkdir($this->state, 0700);
        symlink($this->site . '/other', $this->state . '/mail.sqlite-journal');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(503);
        SiteDatabase::open($this->state);
    }

    public function testDatabaseFailureNeverFallsBackToFiles(): void
    {
        mkdir($this->state, 0700);
        $path = $this->state . '/mail.sqlite';
        file_put_contents($path, 'invalid database');
        chmod($path, 0600);
        try {
            FormStorage::receive($this->site, $this->submission());
            self::fail('The receiver must report a storage error.');
        } catch (RuntimeException $error) {
            self::assertSame(503, $error->getCode());
        }
        self::assertSame('invalid database', file_get_contents($path));
        self::assertSame(['mail.sqlite'], array_values(array_diff(scandir($this->state), ['.', '..'])));
    }

    public function testInboxPaginationAndFailedRestoreKeepReadState(): void
    {
        $entries = new FormEntries($this->state);
        $first = '1700000000-' . str_repeat('a',24);
        $next = '1700000001-' . str_repeat('b',24);
        $entries->add($first . '-read', $this->submission());
        $entries->add($next, $this->submission());
        self::assertSame(1, $entries->total(true));
        self::assertSame([$next], array_column(iterator_to_array($entries->records(true)), 'id'));
        self::assertSame([$first . '-read'], array_column(iterator_to_array($entries->records(false, 1, 1)), 'id'));
        try {
            $entries->restore([['id'=>'1700000002-' . str_repeat('c',24), 'entry'=>$this->submission()], []]);
            self::fail('A partial backup should be rolled back.');
        } catch (RuntimeException $error) {
            self::assertSame(400, $error->getCode());
        }
        self::assertSame([$next, $first . '-read'], $entries->ids());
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
        SiteDatabase::open($this->state)->put('mail_jobs', $interrupted, array_replace($saved, [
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
        $db = SiteDatabase::open($this->state);
        $copy = $db->get('intake', $id);
        $job = $queue->materializeIntake();
        self::assertNotNull($job);
        self::assertFalse($db->has('intake', $id));
        $db->put('intake', $id, $copy);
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
            self::assertSame([], SiteDatabase::open($dir)->get('settings', 'settings')['connections']);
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
