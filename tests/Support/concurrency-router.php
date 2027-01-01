<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

// Test-only interception of the checkout's unqualified flock calls. Never linked into the ZIP.
function flock($stream, int $operation, ?int &$blocked = null): bool
{
    $name = basename(stream_get_meta_data($stream)['uri']);
    if (!in_array($name, ['workspace.lock','workspace-config.lock'], true)) {
        return \flock($stream, $operation, $blocked);
    }
    $trace = getenv('FM_TRACE');
    $start = hrtime(true);
    $acquired = \flock($stream, $operation, $blocked);
    file_put_contents($trace, json_encode(['lock'=>$name,'mode'=>$operation,'waitMs'=>(hrtime(true)-$start)/1e6],
        JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
    return $acquired;
}

return false;
