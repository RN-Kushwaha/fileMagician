<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);

use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Forms\Repositories\FormStorage;

require __DIR__ . '/../src/autoload.php';

try {
    $site = realpath($argv[1] ?? '');
    $root = realpath($argv[2] ?? '');
    if (!$site || !$root || !is_dir($site) || !is_dir($root)) throw new RuntimeException('Choose the site and public document root.');
    $_SERVER['DOCUMENT_ROOT'] = $root;
    define('FM_MAIL_FORCE_CAPTURE', true);
    $directory = FormStorage::directory($site);
    $message = json_decode(stream_get_contents(STDIN, 1000000),true,16,JSON_THROW_ON_ERROR);

    $short = static function (mixed $input, int $limit): string {
        if (!is_string($input)) return '';
        $text = substr(str_replace("\0", '', $input),0,$limit);
        while (!preg_match('//u',$text)) $text = substr($text,0,-1);
        return $text;
    };
    $subject = trim($short(preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)($message['subject'] ?? '')),256)) ?: 'Local SMTP message';
    $text = $short($message['text'] ?? '', 65536);
    $html = $short($message['html'] ?? '', 65536);
    if (trim($text . $html) === '') $text = 'Open the original EML to inspect this message.';
    $to = $message['to'] ?? '';
    if (!is_string($to) || !Connections::address($to)) $to = 'mailbox@example.invalid';
    $mime = $message['raw'] ?? '';
    if (!is_string($mime) || strlen($mime) > 349528 || !base64_decode($mime,true)) throw new RuntimeException('Invalid local MIME message.');
    $queue = new DeliveryQueue($directory);
    $id = $queue->enqueue($to,$subject,$text,$html,'',false,action:'local-smtp',
        attachment:is_array($message['attachment'] ?? null) ? $message['attachment'] : [],
        captureOnly:true, rawMime:$mime);
    if (($queue->run('local SMTP',$id)['state'] ?? '') !== 'captured') throw new RuntimeException('Could not store the local message.');
} catch (Throwable) {
    fwrite(STDERR, "The local message could not be stored. Check private storage and queue capacity.\n");
    exit(1);
}
