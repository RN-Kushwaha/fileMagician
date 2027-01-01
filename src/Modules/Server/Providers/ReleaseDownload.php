<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Providers;

use FileMagician\Modules\Server\Services\UpdatePackage;
use RuntimeException;

/** Download only fileMagician release assets. No credentials or caller-supplied URLs. */
final class ReleaseDownload
{
    public static function fetch(string $tag, string $stage): string
    {
        $base = 'https://github.com/RN-Kushwaha/fileMagician/releases/download/' . rawurlencode($tag) . '/fileMagician.zip';
        self::download($base . '.sig', $stage . '/release.sig', SODIUM_CRYPTO_SIGN_BYTES);
        $signature = file_get_contents($stage . '/release.sig');
        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) throw new RuntimeException('Invalid release signature.', 409);
        self::download($base, $stage . '/release.zip', UpdatePackage::MAX_ZIP);
        return $signature;
    }

    private static function download(string $url, string $path, int $limit): void
    {
        $file = @fopen($path, 'xb');
        if (!$file) throw new RuntimeException('Cannot stage the release download.', 503);
        try {
            for ($hop = 0; $hop < 2; ++$hop) {
                $curl = curl_init($url);
                $received = 0;
                if (!$curl || !curl_setopt_array($curl, [
                    CURLOPT_USERAGENT=>'fileMagician-update', CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                    CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false,
                    CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
                    CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>20,
                    CURLOPT_WRITEFUNCTION=>static function ($handle, string $data) use ($file, $limit, &$received): int {
                        $received += strlen($data);
                        if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) return $received <= 16384 ? strlen($data) : 0;
                        return $received <= $limit ? (int)fwrite($file, $data) : 0;
                    },
                ]) || !curl_exec($curl)) break;
                $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                if ($status === 200 && $received > 0 && fsync($file)) return;
                $next = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
                if ($hop || !in_array($status, [301,302,303,307,308], true) || !is_string($next)
                    || !preg_match('~^https://(?:release-assets|objects)\.githubusercontent\.com/[!-\x7e]{1,8192}$~D', $next)) break;
                $url = $next;
            }
            throw new RuntimeException('Cannot download the signed release from GitHub. Try again later.', 503);
        } finally { fclose($file); }
    }
}
