<?php
declare(strict_types=1);

namespace FileMagician\Core\Jobs;

use FileMagician\Core\Storage\Storage;
use RuntimeException;

/** One resumable slice. Only the owning worker changes the cursor. */
final class JobBatch
{
    private int $start;
    private int $items = 0;
    private int $bytes = 0;

    public function __construct(public readonly string $dir, public array $state)
    {
        $this->start = hrtime(true);
    }

    public function cancelled(): bool
    {
        clearstatcache(true, $this->dir . '/cancel');
        return is_file($this->dir . '/cancel');
    }

    public function expired(): bool
    {
        return time() >= $this->state['expires'] || hrtime(true) - $this->start > 20000000000;
    }

    public function check(): void
    {
        $limit = ini_parse_quantity((string)ini_get('memory_limit'));
        if (memory_get_usage(true) > min(100663296, $limit > 0 ? $limit - 4194304 : PHP_INT_MAX)) {
            throw new RuntimeException('The job reached its memory limit.', 413);
        }
        if ($this->cancelled()) throw new RuntimeException('Operation cancelled.', 409);
        if ($this->expired()) throw new RuntimeException('Operation timed out.', 409);
    }

    /** Large files run alone. Individual transfer and workspace limits still apply. */
    public function take(int $size): bool
    {
        $this->check();
        if ($this->items && ($this->items >= 64 || $this->bytes + $size > 8388608
            || hrtime(true) - $this->start >= 350000000)) return false;
        ++$this->items;
        $this->bytes += $size;
        return true;
    }

    public function phase(string $phase, int $total = 0): void
    {
        $this->state['phase'] = $phase;
        $this->state['total'] = $total;
        $this->state['done'] = 0;
    }

    public function write(string $name, array $data): void
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 16777216 || !Storage::replaceStagedFile("$this->dir/.writing", "$this->dir/$name", $json, 0600)) {
            throw new RuntimeException('Cannot store job data. Check private storage.', 507);
        }
    }

    public function read(string $name): array
    {
        $path = "$this->dir/$name";
        if (!is_file($path) || realpath($path) !== $path || filesize($path) > 16777216) {
            throw new RuntimeException('The job data is unavailable.', 409);
        }
        return json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    }
}
