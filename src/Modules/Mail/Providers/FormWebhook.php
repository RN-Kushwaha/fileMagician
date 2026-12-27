<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Providers;

final class FormWebhook
{
    public static function send(array $job, string $url): array
    {
        $failed = ['state'=>'failed','detail'=>'Check the private webhook endpoint, PHP cURL and public DNS.'];
        $curl = PublicHttps::open($url);
        if (!$curl || !curl_setopt_array($curl, [
            CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$job['text'],
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Idempotency-Key: ' . $job['id']],
            CURLOPT_WRITEFUNCTION=>static fn($handle, $chunk) => strlen($chunk),
        ])) return $failed;
        $ok = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($ok && $status >= 200 && $status < 300) return ['state'=>'accepted','detail'=>'Webhook accepted (HTTP ' . $status . ').'];
        if ($ok && $status === 429) return ['state'=>'temporary','detail'=>'Webhook rate limited.'];
        if ($ok && $status >= 300 && $status < 500) return ['state'=>'failed','detail'=>'Webhook rejected (HTTP ' . $status . ').'];
        return ['state'=>'uncertain','detail'=>'Webhook did not confirm receipt. Check the endpoint before resending.'];
    }
}
