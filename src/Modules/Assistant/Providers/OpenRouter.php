<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Providers;

final class OpenRouter implements ModelProvider
{
    public function request(string $model, #[\SensitiveParameter] string $key, string $instructions, string $input): array
    {
        return ['https://openrouter.ai/api/v1/chat/completions', "Authorization: Bearer $key",
            ['model'=>$model,'max_tokens'=>8192,'messages'=>[
                ['role'=>'system','content'=>$instructions], ['role'=>'user','content'=>$input]
            ]]];
    }

    public function result(array $response): array
    {
        $choice = $response['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $complete = ($choice['finish_reason'] ?? '') === 'stop' && empty($choice['error'])
            && empty($message['tool_calls']) && empty($message['function_call']) && empty($message['refusal']);
        return [$complete ? ($message['content'] ?? '') : '',
            $response['usage']['prompt_tokens'] ?? null, $response['usage']['completion_tokens'] ?? null];
    }
}
