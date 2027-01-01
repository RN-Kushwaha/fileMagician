<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Providers;

use FileMagician\Modules\Mail\Services\Recipients;
use RuntimeException;

final class ProviderTransport
{
    public static function supports(string $mode): bool
    {
        return in_array($mode, ['brevo','postmark'], true);
    }

    public static function payload(array $job, array $connection): array
    {
        $reply = ($job['replyTo'] ?? '') ?: $connection['replyTo'];
        $hasHtml = $job['html'] !== '';
        $file = $job['attachment'] ?? [];
        if ($connection['mode'] === 'brevo') {
            $body = ['sender'=>['name'=>$connection['sender'],'email'=>$connection['from']],
                'subject'=>$job['subject']];
            foreach (Recipients::lists($job) as $field => $addresses) {
                $body[$field] = array_map(static fn($address) => ['email'=>$address], $addresses);
            }
            if (str_starts_with($job['action'] ?? '', 'form-')) $body['headers'] = ['Auto-Submitted'=>'auto-generated'];
            if ($job['text'] !== '') $body['textContent'] = $job['text'];
            if ($hasHtml) $body['htmlContent'] = $job['html'];
            if ($reply !== '') $body['replyTo'] = ['email'=>$reply];
            if ($file) $body['attachment'] = [['name'=>$file['name'],'content'=>$file['bytes']]];
            return $body;
        }
        $name = trim(str_replace(['<','>','"',"\\"], '', $connection['sender']));
        $from = $name === '' ? $connection['from'] : '"' . $name . '" <' . $connection['from'] . '>';
        $body = ['From'=>$from,'To'=>$job['to'],'Subject'=>$job['subject'],'MessageStream'=>'outbound'];
        if (!empty($job['cc'])) $body['Cc'] = $job['cc'];
        if (!empty($job['bcc'])) $body['Bcc'] = $job['bcc'];
        if (str_starts_with($job['action'] ?? '', 'form-')) $body['Headers'] = [['Name'=>'Auto-Submitted','Value'=>'auto-generated']];
        if (!empty($job['messageId'])) $body['Headers'][] = ['Name'=>'Message-ID','Value'=>$job['messageId']];
        if ($job['text'] !== '') $body['TextBody'] = $job['text'];
        if ($hasHtml) $body['HtmlBody'] = $job['html'];
        if ($reply !== '') $body['ReplyTo'] = $reply;
        if ($file) $body['Attachments'] = [['Name'=>$file['name'],'Content'=>$file['bytes'],'ContentType'=>'application/octet-stream']];
        return $body;
    }

    private static function request(array $connection, ?array $payload): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('Enable PHP cURL for provider APIs.', 503);
        $brevo = $connection['mode'] === 'brevo';
        $url = $brevo
            ? 'https://api.brevo.com/v3/' . ($payload === null ? 'account' : 'smtp/email')
            : 'https://api.postmarkapp.com/' . ($payload === null ? 'server' : 'email');
        $key = $brevo ? 'api-key' : 'X-Postmark-Server-Token';
        $curl = curl_init($url);
        $response = '';
        try {
            curl_setopt_array($curl, [
                CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json',$key . ': ' . $connection['apiToken']],
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_TIMEOUT=>$connection['timeout'],
                CURLOPT_CONNECTTIMEOUT=>$connection['timeout'],
                CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$response): int {
                    if (strlen($response) + strlen($chunk) > 32768) return 0;
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($payload !== null) {
                curl_setopt($curl, CURLOPT_POST, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
            }
            $complete = curl_exec($curl);
            $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            return [$complete !== false, $status, json_decode($response,true,16)];
        } finally {
            unset($curl);
        }
    }

    public static function check(array $connection): string
    {
        [$complete,$status] = self::request($connection, null);
        if ($complete && $status === 200) return 'The provider accepted the API credentials.';
        if (in_array($status,[401,403],true)) throw new RuntimeException('The provider rejected the API credentials or permissions.', 503);
        throw new RuntimeException('Could not verify the provider API. Check credentials and HTTPS access.', 503);
    }

    public static function send(array $job, array $connection): array
    {
        try {
            [$complete,$status,$body] = self::request($connection, self::payload($job,$connection));
        } catch (RuntimeException $error) {
            return ['state'=>'failed','detail'=>$error->getMessage()];
        }
        $reference = $body[$connection['mode'] === 'brevo' ? 'messageId' : 'MessageID'] ?? null;
        if ($complete && $status >= 200 && $status < 300 && is_string($reference) && $reference !== '') {
            return ['state'=>'accepted','detail'=>'The provider accepted the message.','providerId'=>substr($reference,0,200)];
        }
        if ($complete && $status === 429) return ['state'=>'temporary','detail'=>'The provider rate limit was reached.'];
        if ($complete && in_array($status,[400,401,403,404,413,422],true)) {
            return ['state'=>'failed','detail'=>'The provider rejected the message (HTTP ' . $status . '). Check sender, credentials and content.'];
        }
        return ['state'=>'uncertain','detail'=>'The provider did not confirm the handoff. Review its dashboard before sending again.'];
    }
}
