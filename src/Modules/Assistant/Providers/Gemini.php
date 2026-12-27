<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Providers;

final class Gemini implements ModelProvider
{
    public function request(string $model, #[\SensitiveParameter] string $key, string $instructions, string $input): array
    {
        return ['https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent',
            "x-goog-api-key: $key", ['systemInstruction'=>['parts'=>[['text'=>$instructions]]],
                'contents'=>[['role'=>'user','parts'=>[['text'=>$input]]]], 'generationConfig'=>['maxOutputTokens'=>8192]]];
    }

    public function result(array $response): array
    {
        $candidate = $response['candidates'][0] ?? [];
        $text = '';
        $parts = $candidate['content']['parts'] ?? null;
        if (($candidate['finishReason'] ?? '') === 'STOP' && is_array($parts) && array_is_list($parts)) {
            foreach ($parts as $part) {
                if (!is_string($part['text'] ?? null) || isset($part['functionCall']) || isset($part['executableCode'])) {
                    return [null,null,null];
                }
                if (empty($part['thought'])) $text .= $part['text'];
            }
        }
        return [$text, $response['usageMetadata']['promptTokenCount'] ?? null, $response['usageMetadata']['candidatesTokenCount'] ?? null];
    }
}
