<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\UpdateKeys;

if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../src/Modules/Server/Services/UpdateKeys.php';

function releaseKeys(): ?array
{
    $data = file_get_contents(__DIR__ . '/update-keys.json');
    if ($data === false) throw new RuntimeException('Missing tools/update-keys.json.');
    $keys = json_decode($data, true, 4, JSON_THROW_ON_ERROR);
    if ($keys !== null) UpdateKeys::validate($keys);
    return $keys;
}
