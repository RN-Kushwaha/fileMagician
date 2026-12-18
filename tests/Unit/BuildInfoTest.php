<?php
declare(strict_types=1);

use FileMagician\Server\BuildInfo;
use PHPUnit\Framework\TestCase;

final class BuildInfoTest extends TestCase
{
    public function testDescriptionsForReleaseOverrideDevelopmentAndSource(): void
    {
        $tag = BuildInfo::describe('1.2.3', 'tag', '123456abcdef');
        self::assertSame('v1.2.3', $tag['version']);
        self::assertSame('Git tag matched a clean checkout (signature not checked)', $tag['status']);
        self::assertSame('123456abcdef', $tag['buildId']);
        self::assertSame('v1.2.3', $tag['label']);
        $override = BuildInfo::describe('1.2.3', 'override', '123456abcdef');
        self::assertStringContainsString('Unverified', $override['status']);
        self::assertSame('Unverified v1.2.3', $override['label']);
        $dev = BuildInfo::describe('dev-123456abcdef', 'development', '123456abcdef');
        self::assertSame('Development build', $dev['version']);
        self::assertSame('Dev 123456abcdef', $dev['label']);
        self::assertStringContainsString('not a verified', $dev['status']);
        $source = BuildInfo::describe('', '', '');
        self::assertSame('Development (source checkout)', $source['version']);
        self::assertSame('Unavailable', $source['buildId']);
        self::assertSame('Dev source', $source['label']);
        $legacy = BuildInfo::describe('dev-123456abcdef', '', '');
        self::assertSame('123456abcdef', $legacy['buildId']);
        self::assertSame('override', BuildInfo::describe('1.2.3', '', '')['kind']);
    }
}
