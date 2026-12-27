<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Services;

/** Describe the embedded package identity consistently across the application. */
final class BuildInfo
{
    public static function current(): array
    {
        return self::describe(
            defined('FM_VERSION') ? FM_VERSION : '',
            defined('FM_BUILD_KIND') ? FM_BUILD_KIND : '',
            defined('FM_BUILD_ID') ? FM_BUILD_ID : '',
            defined('FM_RELEASE_TAG') ? FM_RELEASE_TAG : ''
        );
    }

    public static function describe(string $version, string $kind, string $id, string $releaseTag = ''): array
    {
        if (!in_array($kind, ['tag', 'override', 'development'], true)) {
            $kind = $version === '' || str_starts_with($version, 'dev-') ? 'development' : 'override';
        }
        if ($id === '' && preg_match('/^dev-([a-f0-9]{12})$/D', $version, $matches)) $id = $matches[1];
        $status = match ($kind) {
            'tag' => 'Git tag matched a clean checkout (signature not checked)',
            'override' => 'Unverified: version supplied manually',
            default => 'Development build: not a verified tagged release',
        };
        $displayVersion = $kind === 'development'
            ? ($version === '' ? 'Development (source checkout)' : 'Development build')
            : 'v' . $version;
        $displayId = $id !== '' ? $id : 'Unavailable';
        $label = $kind === 'development' ? ($id !== '' ? 'Dev ' . $id : 'Dev source')
            : ($kind === 'override' ? 'Unverified v' : 'v') . $version;
        $hint = $status . ($id !== '' ? '. Build ID: ' . $id : '') . '.';
        $releaseUrl = $kind === 'tag' && $releaseTag !== ''
            ? 'https://github.com/RN-Kushwaha/fileMagician/releases/tag/' . rawurlencode($releaseTag)
            : null;
        return ['version'=>$displayVersion, 'buildId'=>$displayId, 'status'=>$status,
            'kind'=>$kind, 'label'=>$label, 'hint'=>$hint, 'releaseUrl'=>$releaseUrl];
    }
}
