<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Services;

use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\StorageManager;
use RuntimeException;

final class UpdateCheck
{
    private const FEED = 'https://api.github.com/repos/RN-Kushwaha/fileMagician/releases?per_page=30';
    private const CACHE = 'update-check.json';
    private const TAG = '/^v?(?:0|[1-9]\d{0,8})\.(?:0|[1-9]\d{0,8})\.(?:0|[1-9]\d{0,8})$/D';

    /** The release workflow marks numeric v0.x.y patches as GitHub prereleases. */
    public static function latest(array $releases): ?array
    {
        $latest = null;
        foreach ($releases as $release) {
            $tag = $release['tag_name'] ?? null;
            if (($release['draft'] ?? null) !== false || !is_bool($release['prerelease'] ?? null)
                || !is_string($tag) || !preg_match(self::TAG, $tag)) continue;
            $version = ltrim($tag, 'v');
            if ($release['prerelease'] && !str_starts_with($version, '0.')) continue;
            if ($latest === null || version_compare($version, ltrim($latest['tag_name'], 'v'), '>')) $latest = $release;
        }
        if ($latest === null) return null;
        // Only retain the known asset name's presence, never a URL supplied by the feed.
        $assets = $latest['assets'] ?? [];
        $uploaded = [];
        foreach (is_array($assets) ? $assets : [] as $asset) {
            if (is_string($asset['name'] ?? null) && ($asset['state'] ?? null) === 'uploaded') {
                $uploaded[$asset['name']] = true;
            }
        }
        return ['tag'=>$latest['tag_name'], 'hasZip'=>isset($uploaded['fileMagician.zip']),
            'hasSignature'=>isset($uploaded['fileMagician.zip.sig'])];
    }

    public static function available(array $build, string $tag): ?bool
    {
        if ($build['kind'] !== 'tag') return null;
        $installed = explode('+', ltrim($build['version'], 'v'), 2)[0];
        [$base, $suffix] = array_pad(explode('-', $installed, 2), 2, null);
        if (!preg_match(self::TAG, $base)) return null;
        return version_compare(ltrim($tag, 'v'), $base, $suffix === null ? '>' : '>=');
    }

    private static function read(): array
    {
        $cache = json_decode(StorageManager::readPrivate(self::CACHE, 512) ?? '', true);
        $tag = $cache['tag'] ?? null;
        if (!is_string($tag) || !preg_match(self::TAG, $tag) || !is_int($cache['checkedAt'] ?? null)) {
            $tag = null;
        }
        return ['tag'=>$tag, 'hasZip'=>$tag !== null && ($cache['hasZip'] ?? null) === true,
            'hasSignature'=>($cache['hasSignature'] ?? null) === true,
            'checkedAt'=>$tag ? $cache['checkedAt'] : 0,
            'attemptedAt'=>is_int($cache['attemptedAt'] ?? null) ? $cache['attemptedAt'] : 0];
    }

    /** Rendering a workspace never waits on GitHub or the update lock. */
    public static function cached(): array
    {
        try {
            $cache = self::read();
        } catch (RuntimeException) {
            return [];
        }
        return self::status($cache);
    }

    private static function status(array $cache): array
    {
        $available = $cache['tag'] ? self::available(BuildInfo::current(), $cache['tag']) : null;
        // Only the local development router loads Git helpers. Never inspect a client workspace.
        $included = $cache['tag'] && $available === null && defined('FM_LOCAL_DEV') && !defined('FM_PACKAGED')
            && function_exists('releaseIncludesTag') && \releaseIncludesTag(dirname(FM_PUBLIC), $cache['tag']);
        if ($included) $available = false;
        $failed = $cache['attemptedAt'] > $cache['checkedAt'];
        $age = time() - $cache['checkedAt'];
        return [
            'tag'=>$cache['tag'], 'hasZip'=>$cache['hasZip'], 'checkedAt'=>$cache['checkedAt'],
            'available'=>$available, 'included'=>$included, 'failed'=>$failed,
            'installable'=>$available && !$failed && $age >= 0 && $age < 86400 && $cache['hasZip']
                && $cache['hasSignature'] && UpdateInstaller::supported(),
            'due'=>time() - $cache['attemptedAt'] >= 86400,
        ];
    }

    /** Optional cron pass. Never download or install a release from the scheduler. */
    public static function scheduled(): int
    {
        if (PHP_SAPI !== 'cli' || !getenv('FM_STATE') || !getenv('FM_ROOT')) {
            fwrite(STDERR, "Set FM_STATE and FM_ROOT for this installation.\n");
            return 1;
        }
        try {
            $status = self::check(scheduled:true);
            if ($status === null) echo "Update check already running.\n";
            elseif ($status['cached']) echo "Update check not due.\n";
            elseif (!$status['failed']) echo "Update cache refreshed.\n";
            else throw new RuntimeException();
            return 0;
        } catch (\Throwable) {
            fwrite(STDERR, "Update check failed. Check private storage and HTTPS access.\n");
            return 1;
        }
    }

    public static function check(bool $scheduled = false): ?array
    {
        $lock = State::lock('update-check.lock', wait:!$scheduled);
        if (!$lock) return null;
        $cache = self::read();
        $now = time();
        // Coalesce concurrent checks and rate-limit failures as well as successes.
        if ($now - $cache['attemptedAt'] < ($scheduled ? 86400 : 120)) return self::status($cache) + ['cached'=>true];
        $cache['attemptedAt'] = $now;
        $release = self::fetch();
        if ($release !== null) {
            $cache['tag'] = $release['tag'];
            $cache['hasZip'] = $release['hasZip'];
            $cache['hasSignature'] = $release['hasSignature'];
            $cache['checkedAt'] = $now;
        }
        StorageManager::writePrivate(self::CACHE, json_encode($cache, JSON_THROW_ON_ERROR));
        return self::status($cache) + ['cached'=>false];
    }

    private static function fetch(): ?array
    {
        if (!function_exists('curl_init')) return null;
        $body = '';
        $curl = curl_init(self::FEED);
        if (!$curl || !curl_setopt_array($curl, [
            CURLOPT_USERAGENT=>'fileMagician-update-check', CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json'],
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>6,
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $data) use (&$body): int {
                if (strlen($body) + strlen($data) > 1048576) return 0;
                $body .= $data;
                return strlen($data);
            },
        ]) || !curl_exec($curl) || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) return null;
        $releases = json_decode($body, true, 16);
        return is_array($releases) && array_is_list($releases) ? self::latest($releases) : null;
    }
}
