<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Providers;

interface ModelProvider
{
    public function request(string $model, #[\SensitiveParameter] string $key, string $instructions, string $input): array;
    /** Return plain text and provider-reported input/output token counts. */
    public function result(array $response): array;
}
