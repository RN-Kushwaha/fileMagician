<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Services;

use RuntimeException;
use ZipArchive;

/** Format shared by the release builder, offline signer and the installed verifier. */
final class UpdatePackage
{
    public const MAX_SIGNATURE = 1024;
    public const MAX_ZIP = 33554432;
    public const MAX_ENTRY = 4194304;
    private const STATIC_FILES = ['.htaccess','assets/.htaccess','library/.htaccess','favicon.ico','LICENSE.txt','THIRD-PARTY-LICENSES.txt'];

    public static function message(string $tag, string $archive): string
    {
        $digest = hash_file('sha256', $archive);
        if (!$digest) throw new RuntimeException('Cannot read the release package.', 503);
        return "fileMagician update v2\n$tag\n$digest\n";
    }

    public static function inventory(array $hashes): string
    {
        ksort($hashes, SORT_STRING);
        return hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR));
    }

    /** Hash the program with just its own digest zeroed. Detect local edits before replacing it. */
    public static function seal(string $program): string
    {
        $marker = "const FM_ENTRY_HASH='";
        $offset = strpos($program, $marker);
        if ($offset === false || $offset > 512) throw new RuntimeException('Missing package identity.', 409);
        $offset += strlen($marker);
        $canonical = substr_replace($program, str_repeat('0', 64), $offset, 64);
        return substr_replace($canonical, hash('sha256', $canonical), $offset, 64);
    }

    public static function identity(string $program, string $tag, array $keys): string
    {
        $prefix = "<?php declare(strict_types=1);namespace {const FM_PACKAGED=true;const FM_VERSION='"
            . ltrim($tag, 'v') . "';const FM_BUILD_KIND='tag';const FM_BUILD_ID=";
        if (!str_starts_with($program, $prefix)
            || !preg_match("~^'[a-f0-9]{12}';const FM_RELEASE_TAG='" . preg_quote($tag,'~') . "';const FM_UPDATE_KEY='"
                . preg_quote($keys['release'],'~') . "';const FM_RECOVERY_KEY='" . preg_quote($keys['recovery'],'~')
                . "';const FM_KEY_GENERATION=" . $keys['generation'] . ";const FM_ENTRY_HASH='[a-f0-9]{64}';const FM_UPDATE_INVENTORY='([a-f0-9]{64})';~D",
                substr($program, strlen($prefix), 768), $match)
            || !hash_equals(self::seal($program), $program)) {
            throw new RuntimeException('Unexpected or locally modified application code. Use the manual upgrade guide.', 409);
        }
        return $match[1];
    }

    public static function verify(string $archive, string $tag, array $trusted, string $envelope): array
    {
        $keys = strlen($envelope) <= self::MAX_SIGNATURE ? json_decode($envelope, true, 3) : null;
        if (!is_array($keys)) throw new RuntimeException('Invalid release signature file.', 409);
        $signature = UpdateKeys::decode($keys['signature'] ?? null, SODIUM_CRYPTO_SIGN_BYTES);
        unset($keys['signature']);
        UpdateKeys::validate($keys, $trusted);
        if (filesize($archive) > self::MAX_ZIP
            || !sodium_crypto_sign_verify_detached($signature, self::message($tag, $archive), base64_decode($keys['release']))) {
            throw new RuntimeException('Invalid release signature. Nothing was installed.', 409);
        }
        return $keys;
    }

    /** Verify before parsing ZIP data. Never extract arbitrary member names into the site. */
    public static function stage(string $directory, string $tag, array $trusted, string $signature): array
    {
        $archive = $directory . '/release.zip';
        $keys = self::verify($archive, $tag, $trusted, $signature);

        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Cannot open the signed release.', 409);
        }
        try {
            return self::unpack($zip, $directory, $tag, $keys);
        } finally {
            $zip->close();
        }
    }

    private static function unpack(ZipArchive $zip, string $directory, string $tag, array $keys): array
    {
        $seen = $assets = [];
        $total = 0;
        $inventory = null;
        if ($zip->numFiles > 2048) throw new RuntimeException('Too many release files.', 409);
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            $name = $stat['name'] ?? '';
            if (!$name || strlen($name) > 512 || isset($seen[strtolower($name)])
                || preg_match('~(?:^|/)\.{0,2}(?:/|$)|[\\\\:\x00-\x1f]~', $name)
                || !$zip->getExternalAttributesIndex($i, $os, $attrs)
                || ($os === ZipArchive::OPSYS_UNIX && (($attrs >> 16) & 0170000) !== 0100000)
                || $stat['size'] > 16777216 || ($total += $stat['size']) > 67108864) {
                throw new RuntimeException('Unsafe or oversized release entry.', 409);
            }
            $seen[strtolower($name)] = true;
            // All media, even original starter files, belongs to the installation after setup.
            $fixed = in_array($name, self::STATIC_FILES, true);
            if (!$fixed && str_starts_with($name, 'library/')) continue;
            if (!$fixed && $name !== 'index.php' && !preg_match('~^assets/(js|img|css)/fm-[a-z0-9_-]+\.[a-f0-9]{16}\.(js|png|css)$~iD', $name)) {
                throw new RuntimeException('This release requires a manual upgrade.', 409);
            }
            $bytes = $zip->getFromIndex($i, $stat['size'] + 1);
            if (!is_string($bytes) || strlen($bytes) !== $stat['size'] || !$stat['size']) {
                throw new RuntimeException('Incomplete release file.', 409);
            }
            $hash = hash('sha256', $bytes);
            if ($fixed) {
                if (!self::matches(FM_PUBLIC . '/' . $name, $hash)) {
                    throw new RuntimeException('Server rules, notices or site icon differ. Upgrade manually to preserve local files.', 409);
                }
                continue;
            }
            if ($name === 'index.php') {
                if (strlen($bytes) > self::MAX_ENTRY) throw new RuntimeException('Application entry is too large.', 409);
                $inventory = self::identity($bytes, $tag, $keys);
                $entryHash = $hash;
            } else {
                $assets[$name] = $hash;
            }
            // Only flat, allowlisted filenames ever enter this fresh private directory.
            $target = $directory . '/' . basename($name);
            $file = @fopen($target, 'xb');
            if (!$file) throw new RuntimeException('Cannot stage release file.', 503);
            try {
                if (fwrite($file, $bytes) !== strlen($bytes) || !fsync($file) || !self::matches($target, $hash)) {
                    throw new RuntimeException('Cannot verify staged release file.', 503);
                }
            } finally { fclose($file); }
        }
        if (!$assets || $inventory !== self::inventory($assets) || array_diff(array_map("strtolower", self::STATIC_FILES), array_keys($seen))) {
            throw new RuntimeException('The release inventory is incomplete.', 409);
        }
        return ['entry'=>$entryHash, 'assets'=>$assets];
    }

    public static function matches(string $file, string $hash): bool
    {
        clearstatcache(true);
        $stat = @lstat($file);
        return $stat && ($stat['mode'] & 0170000) === 0100000 && $stat['nlink'] === 1
            && realpath($file) === $file && $stat['size'] <= 16777216 && @hash_file('sha256', $file) === $hash;
    }
}
