<?php
declare(strict_types=1);

namespace FileMagician\Database;

use RuntimeException;

/** Parse the supported SELECT grammar into identifiers and bound values. */
final class SelectQuery
{
    private int $index = 0;

    private function __construct(private readonly array $tokens) {}

    public static function parse(mixed $sql): array
    {
        if (!is_string($sql) || strlen($sql) > 8192 || trim($sql) === '') self::invalid();
        $pattern = <<<'REGEX'
~\G(?:\s+|(?:`(?:``|[^`])*`)|'(?:''|[^'])*'|(?:[+-]?\d+(?:\.\d+)?)(?![a-zA-Z_0-9$])|[a-zA-Z_][a-zA-Z_0-9$]*|<=|>=|<>|!=|[.*;,=<>])~
REGEX;
        $tokens = [];
        $offset = 0;
        while ($offset < strlen($sql)) {
            if (!preg_match($pattern, $sql, $match, offset:$offset)) self::invalid();
            $offset += strlen($match[0]);
            if (trim($match[0]) !== '') $tokens[] = $match[0];
            if (count($tokens) > 512) self::invalid();
        }
        return (new self($tokens))->statement();
    }

    private function statement(): array
    {
        if (!$this->take('SELECT')) self::invalid();
        $columns = [];
        if (!$this->take('*')) {
            do { $columns[] = $this->identifier(); } while ($this->take(','));
            if (count(array_unique($columns)) !== count($columns)) self::invalid();
        }
        if (!$this->take('FROM')) self::invalid();
        $table = $this->identifier();
        $schema = null;
        if ($this->take('.')) {
            $schema = $table;
            $table = $this->identifier();
        }
        $conditions = [];
        if ($this->take('WHERE')) {
            do { $conditions[] = $this->condition(); } while ($this->take('AND'));
        }
        $order = [];
        if ($this->take('ORDER')) {
            if (!$this->take('BY')) self::invalid();
            do {
                $name = $this->identifier();
                $direction = $this->take('DESC') ? 'DESC' : 'ASC';
                if ($direction === 'ASC') $this->take('ASC');
                $order[] = [$name, $direction];
            } while ($this->take(','));
        }
        $limit = 25;
        if ($this->take('LIMIT')) {
            $value = $this->tokens[$this->index++] ?? '';
            if (!preg_match('/^[0-9]{1,3}$/D', $value) || (int) $value < 1 || (int) $value > 100) {
                throw new RuntimeException('Use a LIMIT from 1 to 100.', 400);
            }
            $limit = (int) $value;
        }
        $this->take(';');
        if (isset($this->tokens[$this->index])) self::invalid();
        return compact('schema', 'table', 'columns', 'conditions', 'order', 'limit');
    }

    private function condition(): array
    {
        $name = $this->identifier();
        if ($this->take('IS')) {
            $operator = $this->take('NOT') ? 'IS NOT NULL' : 'IS NULL';
            if (!$this->take('NULL')) self::invalid();
            return [$name, $operator, null, null];
        }
        $operator = strtoupper($this->tokens[$this->index++] ?? '');
        if (!in_array($operator, ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE'], true)) self::invalid();
        $value = $this->tokens[$this->index++] ?? '';
        if (str_starts_with($value, "'")) return [$name, $operator, str_replace("''", "'", substr($value, 1, -1)), null];
        if (preg_match('/^[+-]?(\d+)(?:\.(\d+))?$/D', $value, $number)) {
            $scale = strlen($number[2] ?? '');
            if ($scale <= 30 && strlen(ltrim($number[1], '0')) + $scale <= 65) return [$name, $operator, $value, $scale];
            throw new RuntimeException('The numeric value exceeds the supported precision.', 400);
        }
        self::invalid();
    }

    private function identifier(): string
    {
        $value = $this->tokens[$this->index++] ?? '';
        if (str_starts_with($value, '`')) return str_replace('``', '`', substr($value, 1, -1));
        if (preg_match('/^[a-zA-Z_][a-zA-Z_0-9$]*$/D', $value)) return $value;
        self::invalid();
    }

    private function take(string $token): bool
    {
        if (strtoupper($this->tokens[$this->index] ?? '') !== $token) return false;
        $this->index++;
        return true;
    }

    private static function invalid(): never
    {
        throw new RuntimeException('Use one SELECT from a base table, with optional WHERE, ORDER BY and LIMIT.', 400);
    }
}
