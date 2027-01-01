<?php
declare(strict_types=1);

namespace FileMagician\Modules\Files\Services;

use FileMagician\Core\Storage\MetadataIndex;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;

/**
 * Postings for repeated literal queries. Store only fingerprints and counts, never
 * terms, paths or text. The caller still walks the authorized workspace each time.
 */
final class SearchIndex
{
    private const LIMIT = 524288;
    private array $previous = [];
    private array $current = [];
    private string $file;
    private string $scope;
    private int $started;

    public function __construct(string $root, string $term)
    {
        $this->started = time();
        $this->scope = hash('sha256', "1\0$root\0$term");
        // Share at most 16 slots across projects. A collision evicts the previous query.
        $this->file = State::directory() . '/search-' . $this->scope[0];
        if (is_link($this->file) || !is_file($this->file)) return;
        $record = @file_get_contents($this->file, false, null, 0, self::LIMIT + 1);
        if (!$record || strlen($record) > self::LIMIT) return;
        $json = substr($record, 64);
        if (substr($record, 0, 64) !== hash('sha256', $this->scope . $json)) return;
        $entries = json_decode($json, true, 4);
        if (is_array($entries)) $this->previous = $entries;
    }

    public function lookup(string $id, array $stat, callable $scan): ?array
    {
        $key = MetadataIndex::fingerprint($id, $stat, $this->started);
        if ($key === null) return $scan();
        $result = $this->previous[$key] ?? $scan();
        if ($result !== null) $this->current[$key] = $result;
        return $result;
    }

    public function save(): void
    {
        if ($this->previous === $this->current || is_link($this->file)) return;
        $json = json_encode($this->current, JSON_THROW_ON_ERROR);
        $record = hash('sha256', $this->scope . $json) . $json;
        if (strlen($record) <= self::LIMIT) {
            @Storage::replaceStagedFile($this->file . '.' . bin2hex(random_bytes(8)), $this->file, $record, 0600);
        }
    }
}
