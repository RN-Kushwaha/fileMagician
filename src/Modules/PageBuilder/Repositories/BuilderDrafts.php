<?php
declare(strict_types=1);

namespace FileMagician\Modules\PageBuilder\Repositories;

use FileMagician\Core\Storage\ProjectDocument;
use FileMagician\Core\Storage\State;
use RuntimeException;

final class BuilderDrafts extends ProjectDocument
{
    protected const LABEL = 'Layout';
    protected const FILENAME = '/layout-%s.json';
    private const DELETED = 'null';

    public static function builderDraftId(string $scope, string $site): string
    {
        return 'account-' . hash('sha256', 'site' . "\0" . $scope . "\0" . $site);
    }

    public static function manageBuilderProject(string $scope, string $site, string $action, mixed $revision, mixed $name): array
    {
        $collection = self::path('account-' . hash('sha256', 'projects' . "\0" . $scope));
        $draft = self::path(self::builderDraftId($scope, $site));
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
                    for ($number = 2; in_array($name, $labels); ++$number) $name = $label . ' copy ' . $number;
                    $document->name = $name;
                    $copyId = bin2hex(random_bytes(16));
                    $copyPath = self::path(self::builderDraftId($scope, $copyId));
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

    protected static function requireActive(array $record): void
    {
        if ($record['text'] === self::DELETED) throw new RuntimeException('This builder project was deleted.', 410);
    }
}
