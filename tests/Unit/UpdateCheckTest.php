<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\BuildInfo;
use FileMagician\Modules\Server\Services\UpdateCheck;
use PHPUnit\Framework\TestCase;

final class UpdateCheckTest extends TestCase
{
    public function testPublishedBetaPatchesAreComparedNumerically(): void
    {
        $release = ['draft'=>false, 'prerelease'=>true, 'tag_name'=>'v0.1.10'];
        self::assertSame(['tag'=>'v0.1.10','hasZip'=>false,'hasSignature'=>false], UpdateCheck::latest([
            ['draft'=>true, 'tag_name'=>'v0.1.11'] + $release,
            ['tag_name'=>'v1.0.0'] + $release,
            ['tag_name'=>'v0.1.9'] + $release,
            $release,
            ['tag_name'=>'v0.1.8'] + $release,
        ]));
        self::assertSame(['tag'=>'1.0.0','hasZip'=>false,'hasSignature'=>false], UpdateCheck::latest([$release, ['tag_name'=>'1.0.0','prerelease'=>false] + $release]));
    }

    public function testDownloadIsOfferedOnlyForTheSelectedReleasesUploadedPackage(): void
    {
        $release = ['draft'=>false,'prerelease'=>true,'tag_name'=>'v0.1.9'];
        $asset = ['name'=>'fileMagician.zip','state'=>'uploaded','browser_download_url'=>'https://example.org/other.zip'];
        $complete = $release + ['assets'=>[$asset]];
        self::assertSame(['tag'=>'v0.1.9','hasZip'=>true,'hasSignature'=>false], UpdateCheck::latest([$complete]));
        $signed = $complete;
        $signed['assets'][] = ['name'=>'fileMagician.zip.sig'] + $asset;
        self::assertSame(['tag'=>'v0.1.9','hasZip'=>true,'hasSignature'=>true], UpdateCheck::latest([$signed]));
        foreach ([null, 'bad', [['name'=>'other.zip'] + $asset], [['state'=>'starter'] + $asset]] as $assets) {
            $newer = ['tag_name'=>'v0.1.10','assets'=>$assets] + $release;
            self::assertSame(['tag'=>'v0.1.10','hasZip'=>false,'hasSignature'=>false], UpdateCheck::latest([$complete, $newer]));
        }
    }

    public function testInvalidResponsesDoNotBecomeUpToDateResults(): void
    {
        $items = [null, 'invalid', ['tag_name'=>'v1.2.3']];
        foreach (['v1.2', 'v1.2.03', 'v1.2.3-rc.1', 'v1.2.3/../../', "v1.2.3\n", [], null] as $tag) {
            $items[] = ['draft'=>false, 'prerelease'=>false, 'tag_name'=>$tag];
        }
        self::assertNull(UpdateCheck::latest($items));
        self::assertNull(UpdateCheck::latest([]));
    }

    public function testOnlyTaggedBuildsGetAnUpdateVerdict(): void
    {
        $tag = BuildInfo::describe('0.1.9','tag','abc','v0.1.9');
        self::assertTrue(UpdateCheck::available($tag, 'v0.1.10'));
        self::assertFalse(UpdateCheck::available($tag, '0.1.9'));
        self::assertFalse(UpdateCheck::available($tag, 'v0.1.8'));
        self::assertFalse(UpdateCheck::available(BuildInfo::describe('1.0.0+build.2', 'tag', ''), 'v1.0.0'));
        self::assertTrue(UpdateCheck::available(BuildInfo::describe('1.0.0-rc.1', 'tag', ''), 'v1.0.0'));
        self::assertNull(UpdateCheck::available(BuildInfo::describe('', 'development', ''), 'v0.1.10'));
        self::assertNull(UpdateCheck::available(BuildInfo::describe('0.1.9', 'override', ''), 'v0.1.10'));
    }
}
