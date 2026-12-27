<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Providers;

final class OpenAI implements ModelProvider
{
    public function request(string $model, #[\SensitiveParameter] string $key, string $instructions, string $input): array
    {
        return ['https://api.openai.com/v1/responses', "Authorization: Bearer $key",
            compact('model','instructions','input') + ['store'=>false,'max_output_tokens'=>8192]];
    }

    public function result(array $response): array
    {
        $text = '';
        $output = $response['output'] ?? null;
        if (($response['status'] ?? '') === 'completed' && is_array($output) && array_is_list($output)) {
            foreach ($output as $item) {
                if (($item['type'] ?? '') === 'reasoning') continue;
                $content = $item['content'] ?? null;
                if (($item['type'] ?? '') !== 'message' || ($item['status'] ?? 'completed') !== 'completed'
                    || !is_array($content) || !array_is_list($content)) return [null,null,null];
                foreach ($content as $part) {
                    if (($part['type'] ?? '') !== 'output_text' || !is_string($part['text'] ?? null)) return [null,null,null];
                    $text .= $part['text'];
                }
            }
        }
        return [$text, $response['usage']['input_tokens'] ?? null, $response['usage']['output_tokens'] ?? null];
    }
}
