<?php
declare(strict_types=1);

namespace FileMagician\Storage;

use RuntimeException;

/** Store notebooks and page drafts in private state, scoped to an account or project. */
final class ProjectNotes
{
    public const MAX_BYTES = 2097152;
    public const NOTES_BYTES = 2097152;

    private const DELETED = 'null';

    public static function read(string $id, bool $layout = false, bool $named = false): array
    {
        $record = self::record(self::path($id, $layout), $layout ? self::MAX_BYTES : self::NOTES_BYTES);
        if ($named) self::requireActive($record);
        return $record;
    }

    public static function save(string $id, mixed $text, mixed $revision, bool $layout = false, bool $named = false): array
    {
        $label = $layout ? 'Layout' : 'Notes';
        $limit = $layout ? self::MAX_BYTES : self::NOTES_BYTES;
        if (!is_string($text) || strlen($text) > $limit || !preg_match('//u', $text)
            || str_contains($text, "\0")) {
            throw new RuntimeException($label . ' must be UTF-8 text of up to 2 MiB.', 400);
        }
        if (!is_string($revision) || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
            throw new RuntimeException('Open the saved document before saving.', 428);
        }
        $path = self::path($id, $layout);
        $lock = State::lock(basename($path) . '.lock');
        try {
            $current = self::record($path, $limit);
            if ($named) self::requireActive($current);
            if ($current['text'] === $text) return $current;
            if (!hash_equals($current['revision'], $revision)) {
                throw new RuntimeException($label . ' changed in another tab. Download your draft or load the saved copy.', 409);
            }
            self::write($path, $text);
            return ['text'=>$text, 'revision'=>hash('sha256', $text)];
        } finally {
            fclose($lock);
        }
    }

    public static function builderDraftId(string $scope, string $site): string
    {
        return 'account-' . hash('sha256', 'site' . "\0" . $scope . "\0" . $site);
    }

    public static function manageBuilderProject(string $scope, string $site, string $action, mixed $revision, mixed $name): array
    {
        $collection = self::path('account-' . hash('sha256', 'projects' . "\0" . $scope), true);
        $draft = self::path(self::builderDraftId($scope, $site), true);
        $collectionLock = State::lock(basename($collection) . '.lock');
        try {
            $draftLock = State::lock(basename($draft) . '.lock');
            try {
                $current = self::record($draft, self::MAX_BYTES);
                $text = self::record($collection, self::MAX_BYTES)['text'];
                $projects = $text === '' ? [] : json_decode($text, true, 16, JSON_THROW_ON_ERROR);
                $projects = array_values(array_filter($projects, static fn($project) => isset($project['id'])));
                $index = array_search($site, array_column($projects, 'id'), true);
                if ($index === false) {
                    if ($action === 'delete' && $current['text'] === self::DELETED) return ['deleted'=>true,'projects'=>$projects];
                    throw new RuntimeException('Builder project not found.', 404);
                }
                if ($action !== 'delete') self::requireActive($current);
                if (($action === 'delete' || $revision !== null) && $current['text'] !== self::DELETED
                    && (!is_string($revision) || !hash_equals($current['revision'], $revision))) {
                    throw new RuntimeException('The project changed in another tab. Reload the saved draft and try again.', 409);
                }
                if ($action === 'delete') {
                    array_splice($projects, $index, 1);
                    self::commitBuilderProject($draft, $current['text'], self::DELETED, $collection, $projects);
                    return ['deleted'=>true,'projects'=>$projects];
                }

                $document = $current['text'] === '' ? null : json_decode($current['text'], false, 16, JSON_THROW_ON_ERROR);
                if (!is_object($document)) throw new RuntimeException('The saved project draft is unavailable.', 409);
                if ($action === 'duplicate') {
                    if (count($projects) >= 50) throw new RuntimeException('This workspace already has 50 builder projects.', 409);
                    $label = trim(preg_replace('/^(.{0,110}).*$/usD', '$1', $projects[$index]['name']));
                    $labels = array_column($projects, 'name');
                    $name = $label . ' copy';
                    for ($number = 2; in_array($name, $labels, true); ++$number) $name = $label . ' copy ' . $number;
                    $document->name = $name;
                    $copyId = bin2hex(random_bytes(16));
                    $copyPath = self::path(self::builderDraftId($scope, $copyId), true);
                    $copyLock = State::lock(basename($copyPath) . '.lock');
                    try {
                        if (self::record($copyPath, self::MAX_BYTES)['text'] !== '') {
                            throw new RuntimeException('Could not allocate the duplicated project. Try again.', 409);
                        }
                        $copy = ['id'=>$copyId,'name'=>$name];
                        array_splice($projects, $index + 1, 0, [$copy]);
                        self::commitBuilderProject($copyPath, null, self::encodeBuilderProject($document), $collection, $projects);
                        return ['project'=>$copy,'projects'=>$projects];
                    } finally {
                        fclose($copyLock);
                    }
                }

                $name = is_string($name) ? trim($name) : '';
                if (!preg_match('/^[^\p{Cc}]{1,120}$/uD', $name)) {
                    throw new RuntimeException('Enter a project name of up to 120 characters.', 400);
                }
                $document->name = $name;
                $projects[$index]['name'] = $name;
                $next = self::encodeBuilderProject($document);
                self::commitBuilderProject($draft, $current['text'], $next, $collection, $projects);
                return ['project'=>$projects[$index],'projects'=>$projects,'revision'=>hash('sha256', $next)];
            } finally {
                fclose($draftLock);
            }
        } finally {
            fclose($collectionLock);
        }
    }

    private static function encodeBuilderProject(object $document): string
    {
        $text = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($text) > self::MAX_BYTES) throw new RuntimeException('The updated draft would exceed 2 MiB.', 413);
        return $text;
    }

    private static function commitBuilderProject(string $draft, ?string $previous, string $text, string $collection, array $projects): void
    {
        $list = json_encode($projects, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::write($draft, $text);
        try {
            self::write($collection, $list);
        } catch (RuntimeException $error) {
            if ($previous === null) unlink($draft);
            else self::write($draft, $previous);
            throw $error;
        }
    }

    private static function requireActive(array $record): void
    {
        if ($record['text'] === self::DELETED) throw new RuntimeException('This builder project was deleted.', 410);
    }

    private static function write(string $path, string $text): void
    {
        $stage = $path . '.' . bin2hex(random_bytes(16));
        if (!Storage::replaceStagedFile($stage, $path, $text)) {
            throw new RuntimeException('Could not save the private project document.', 503);
        }
    }

    private static function path(string $id, bool $layout): string
    {
        if (!Projects::validId($id) && !preg_match('/^account-[a-f0-9]{64}$/D', $id)) {
            throw new RuntimeException('Choose an approved project first.', 403);
        }
        return State::directory() . ($layout ? '/layout-' . $id . '.json' : '/notes-' . $id . '.txt');
    }

    private static function record(string $path, int $limit): array
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Private project document storage is unavailable.', 503);
        }
        $text = file_exists($path) ? file_get_contents($path, false, null, 0, $limit + 1) : '';
        if ($text === false || strlen($text) > $limit || !preg_match('//u', $text)) {
            throw new RuntimeException('Private project document storage is unavailable.', 503);
        }
        return ['text'=>$text, 'revision'=>hash('sha256', $text)];
    }
}
