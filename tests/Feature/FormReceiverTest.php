<?php
declare(strict_types=1);

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Repositories\FormEntries;
use Tests\SiteTest;

require_once __DIR__ . '/../../tools/bundle.php';

final class FormReceiverTest extends SiteTest
{
    public function testSourceAndStandaloneWorkerRejectMissingArguments(): void
    {
        $standalone = $this->home . '/forms.php';
        file_put_contents($standalone, (new Bundle())->receiver());
        foreach ([self::PROJECT . '/src/Modules/Forms/Receiver/index.php', $standalone] as $entry) {
            $process = proc_open([PHP_BINARY, $entry], [1=>['pipe','w'], 2=>['pipe','w']], $pipes, $this->home);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(1, proc_close($process), $entry);
            self::assertSame('', $output);
            self::assertSame("Usage: php forms.php cron|worker /absolute/document/root\n", $error);
        }
    }

    /** The exported PHP must run on its own, including in nested deployment folders. */
    public function testStandaloneReceiverValidationAndStorageScope(): void
    {
        $this->root = $this->home . '/public_html';
        $directory = $this->root . '/nested/site';
        mkdir($directory, 0700, true);
        $schema = ['contact'=>[
            'title'=>'Contact', 'page'=>'home', 'kind'=>'form', 'email'=>null,
            'success'=>'Sent', 'thanks'=>'pages/thanks.html',
            'fields'=>['email'=>[
                'type'=>'email', 'label'=>'Email', 'required'=>true, 'choices'=>[],
                'min'=>'', 'max'=>'', 'when'=>'', 'equals'=>'',
            ]],
        ]];
        $encoded = base64_encode(json_encode($schema, JSON_THROW_ON_ERROR));
        $receiver = str_replace('__FORM_SCHEMA__', $encoded, (new Bundle())->receiver());
        file_put_contents($directory . '/forms.php', $receiver);
        $client = $this->server(prefix:'nested/site/');
        $path = 'forms.php?form=contact';
        $client->request($path, null, 405);
        self::assertSame('POST', $client->headers['allow']);
        self::assertSame('no-store', $client->headers['cache-control']);
        $client->request('forms.php?form=unknown', [], 404);
        $client->request('forms.php?subscription=invalid', null, 410);
        $client->request('forms.php?postmark=1', [], 403);
        $client->request('forms.php?brevo=1', [], 403);
        $values = ['_fm_check'=>'', 'email'=>'visitor@example.invalid'];
        $client->request($path, ['_fm_check'=>'spam'] + $values, 400);
        $client->request($path, ['unexpected'=>'1'] + $values, 400);
        $client->request($path, ['email'=>'invalid'] + $values, 422);
        $client->request($path, $values, 303);
        self::assertSame('./pages/thanks.html', $client->headers['location']);
        $id = $client->headers['x-submission-reference'];
        $storage = FormStorage::directory(realpath($directory), realpath($this->root));
        self::assertFileExists($storage . '/mail.sqlite');
        self::assertFileDoesNotExist($storage . '/' . $id . '.json');
        self::assertSame($values['email'], (new FormEntries($storage))->read($id)['answers'][0]['value']);

        $handle = $client->prepare($path, $values);
        curl_setopt($handle, CURLOPT_HTTPHEADER, ['Accept: application/json']);
        $result = curl_exec($handle);
        self::assertSame(200, curl_getinfo($handle, CURLINFO_RESPONSE_CODE));
        self::assertSame(['message'=>'Sent','thanks'=>'pages/thanks.html','receipt'=>''],
            json_decode($result, true, flags:JSON_THROW_ON_ERROR));
        self::assertNotSame($id, $client->headers['x-submission-reference']);
    }
}
