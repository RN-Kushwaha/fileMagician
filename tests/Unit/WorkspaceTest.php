<?php
declare(strict_types=1);

/**
 * Check the workspace name and parent rules without starting a web server.
 */
use FileMagician\Core\Storage\WorkspacePaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WorkspaceTest extends TestCase
{
    public static function invalidNames(): iterable
    {
        foreach (['', '.', '..', 'path/name', 'path\\name', '.GIT', '.gitkeep', "line\nbreak", str_repeat('a', 256)] as $name) {
            yield [$name];
        }
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNameRejected(string $name): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionCode(400);
        WorkspacePaths::checkName($name);
    }

    public function testParentIsRelativeToWorkspace(): void
    {
        self::assertSame('/', WorkspacePaths::parent('file.txt'));
        self::assertSame('folder', WorkspacePaths::parent('folder/file.txt'));
    }
}
