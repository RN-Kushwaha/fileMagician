<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Providers;

// The real packaged controller, installation checks and filesystem transaction run over loopback.
function curl_init(string $url): object { return (object)['url'=>$url]; }
function curl_setopt_array(object $handle, array $options): bool { $handle->options = $options; return true; }
function curl_getinfo(object $handle, int $field): int|string
{
    return $field === CURLINFO_RESPONSE_CODE ? $handle->code : $handle->next;
}
function curl_exec(object $handle): bool
{
    $options = $handle->options;
    if ($options[CURLOPT_FOLLOWLOCATION] || !$options[CURLOPT_SSL_VERIFYPEER] || $options[CURLOPT_SSL_VERIFYHOST] !== 2
        || $options[CURLOPT_PROTOCOLS] !== CURLPROTO_HTTPS || $options[CURLOPT_TIMEOUT] > 25) return false;
    $dir = getenv('FM_TEST_UPDATE_DIR');
    $name = basename($handle->url);
    if (!in_array($name, ['fileMagician.zip', 'fileMagician.zip.sig'], true)) return false;
    file_put_contents($dir . '/requests', $handle->url . PHP_EOL, FILE_APPEND);
    if ($handle->url === 'https://github.com/RN-Kushwaha/fileMagician/releases/download/v0.2.0/' . $name) {
        $handle->code = 302;
        $handle->next = is_file($dir . '/bad-redirect') ? 'https://example.org/' . $name
            : 'https://release-assets.githubusercontent.com/objects/' . $name;
        return true;
    }
    if ($handle->url !== 'https://release-assets.githubusercontent.com/objects/' . $name) return false;
    $handle->code = 200;
    $bytes = file_get_contents($dir . '/' . $name);
    foreach (str_split($bytes, 16384) as $chunk) {
        if ($options[CURLOPT_WRITEFUNCTION]($handle, $chunk) !== strlen($chunk)) return false;
    }
    return true;
}

return false;
