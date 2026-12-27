<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Providers;

// Local transport fixture. Production code has no host override or test provider.
function curl_init(string $url): object { return (object)['url'=>$url]; }
function curl_setopt_array(object $handle, array $options): bool { $handle->options = $options; return true; }
function curl_getinfo(object $handle, int $field): int { return (int)(getenv('FM_AI_STATUS') ?: 200); }
function curl_exec(object $handle): bool
{
    $options = $handle->options;
    if ($options[CURLOPT_FOLLOWLOCATION] || !$options[CURLOPT_SSL_VERIFYPEER] || $options[CURLOPT_SSL_VERIFYHOST] !== 2
        || $options[CURLOPT_PROTOCOLS] !== CURLPROTO_HTTPS || $options[CURLOPT_TIMEOUT]>45) throw new \RuntimeException('Unsafe options');
    $body = $options[CURLOPT_POSTFIELDS];
    $gemini = str_contains($handle->url,'googleapis.com');
    $router = str_contains($handle->url,'openrouter.ai');
    if (!str_starts_with($options[CURLOPT_HTTPHEADER][1],$gemini ? 'x-goog-api-key: ' : 'Authorization: Bearer ')) return false;
    file_put_contents(getenv('FM_AI_DIR').'/sent.json',json_encode([$handle->url,json_decode($body,true)]));
    $answer = file_get_contents(getenv('FM_AI_DIR').'/answer.txt');
    $response = match (true) {
        $gemini=>['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>$answer]]]]],
            'usageMetadata'=>['promptTokenCount'=>12,'candidatesTokenCount'=>4]],
        $router=>['choices'=>[['finish_reason'=>'stop','message'=>['content'=>$answer]]],
            'usage'=>['prompt_tokens'=>12,'completion_tokens'=>4]],
        default=>['status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$answer]]]],
            'usage'=>['input_tokens'=>12,'output_tokens'=>4]],
    };
    $raw = getenv('FM_AI_DIR').'/response.json';
    $chunk = is_file($raw) ? file_get_contents($raw) : json_encode($response,JSON_THROW_ON_ERROR);
    return $options[CURLOPT_WRITEFUNCTION]($handle,$chunk) === strlen($chunk);
}

if (getenv('FM_TEST_ROOT')) return require __DIR__ . '/rewrite-router.php';
return false;
