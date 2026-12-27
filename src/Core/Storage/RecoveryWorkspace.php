<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

/**
 * Recovery must use the same protected paths, quotas and cache invalidation as live edits.
 */
interface RecoveryWorkspace
{
    public function file(string $id): string;
    public function destination(string $parent, string $name, bool $addsEntry = true): string;
    public function child(string $parent, string $name): string;
    public function changed(string ...$ids): void;
}
