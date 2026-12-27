<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Providers;

use RuntimeException;

final class ModelClient
{
    public static function provider(string $name): ModelProvider
    {
        return match ($name) {
            'openai'=>new OpenAI(),
            'openrouter'=>new OpenRouter(),
            'gemini'=>new Gemini(),
            default=>throw new RuntimeException('Select a supported provider.', 400),
        };
    }

    public function generate(#[\SensitiveParameter] array $profile, string $instructions, string $input): array
    {
        if (!function_exists('curl_init')) throw new RuntimeException('Enable PHP cURL to use AI providers.', 503);
        $provider = self::provider($profile['provider']);
        [$url,$auth,$payload] = $provider->request($profile['model'],$profile['key'],$instructions,$input);
        $body = '';
        $handle = curl_init($url);
        if (!$handle || !curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER=>['Content-Type: application/json', $auth],
            CURLOPT_POSTFIELDS=>json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>40,
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $data) use (&$body): int {
                if (strlen($body)+strlen($data) > 524288) return 0;
                $body .= $data;
                return strlen($data);
            },
        ])) throw new RuntimeException('Unable to configure the provider connection.',503);
        $success = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if (!$success || $status !== 200) {
            throw new RuntimeException(match ($status) {
                400,404=>'Check the model ID and its support for text generation.',
                401,403=>'The provider denied access. Check the API key and model permissions.',
                402,429=>'Check the provider balance or rate limit before retrying.',
                default=>'The provider did not complete the request. Check connectivity and retry.',
            }, 503);
        }
        $response = json_decode($body,true,32);
        if (!is_array($response) || !empty($response['error'])) throw new RuntimeException('Invalid provider response.', 503);
        [$text,$sent,$received] = $provider->result($response);
        if (!is_string($text) || trim($text) === '' || strlen($text) > 131072) {
            throw new RuntimeException('No complete text response. Narrow the request or choose another model.', 503);
        }
        return [$text, ['input'=>is_int($sent) ? $sent : null, 'output'=>is_int($received) ? $received : null]];
    }
}
