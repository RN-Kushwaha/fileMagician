<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Compare and apply a single replacement while holding the enclosing DDL transaction. */
final class CatalogEdit
{
    public static function check(array $input, string $revision): void
    {
        if (($input['revision'] ?? null) !== $revision) {
            throw new RuntimeException('This object changed. Reopen its details before continuing.', 409);
        }
    }

    public static function edit(PDO $pdo, array $input, string $revision, string $current, string $body,
        callable $render, ?string $drop = null, bool $canApply = true): array
    {
        $action = $input['action'] ?? '';
        $reason = $canApply ? '' : 'Use the owning account and review any shared trigger function before replacing it outside the workspace.';
        $source = compact('current','body','revision','canApply','reason');
        if ($action === 'editDefinition') return $source;
        self::check($input, $revision);
        $value = $input['definition'] ?? null;
        if (!is_string($value) || strlen($value) > 262144 || str_contains($value, "\0") || !preg_match('//u', $value)
            || trim($value) === '' || trim($value) === trim($body)) {
            throw new RuntimeException('Enter a changed SQL body of up to 256 KiB.', 400);
        }
        $proposed = $render(trim($value));
        $script = ($drop ? "$drop;\n" : '') . $proposed . ';';
        $preview = hash('sha256', serialize([$revision,$script]));
        if ($action === 'previewDefinition') return compact('proposed','preview','script') + $source;
        if (!$canApply || $action !== 'applyDefinition') throw new RuntimeException($reason ?: 'Unsupported object action.', 403);
        if (($input['preview'] ?? null) !== $preview) throw new RuntimeException('Review this SQL again before applying.', 409);
        if ($drop) {
            $pdo->exec($drop);
            // SQLite prepare compiles one statement. Reject an early END and any ignored suffix.
            $pdo->prepare($proposed)->execute();
            $check = $pdo->prepare("SELECT sql FROM main.sqlite_schema WHERE type='trigger' AND name=?");
            $check->execute([$input['name']]);
            if ($check->fetchColumn() !== $proposed) throw new RuntimeException('Only one complete trigger definition is allowed.', 400);
        } else {
            $pdo->exec($proposed);
        }
        return ['updated'=>true];
    }
}
