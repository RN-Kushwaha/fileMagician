<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use RuntimeException;

/** Parse the SQL editor's single-table statements into identifiers and bound values. */
final class SelectQuery
{
    private int $index = 0;

    private function __construct(private readonly array $tokens, private readonly bool $mutation) {}

    public static function parse(mixed $sql, bool $mutation = false): array
    {
        if (!is_string($sql) || strlen($sql) > 8192 || trim($sql) === '' || preg_match('//u', $sql) !== 1 || str_contains($sql, "\0")) {
            throw new RuntimeException('Enter a SQL statement of up to 8 KiB.', 400);
        }
        $pattern = <<<'REGEX'
~\G(?:\s+|(?:`(?:``|[^`])*`)|'(?:''|[^'])*'|(?:[+-]?\d+(?:\.\d+)?)(?![a-zA-Z_0-9$])|[a-zA-Z_][a-zA-Z_0-9$]*|<=|>=|<>|!=|[().*;,=<>])~
REGEX;
        $tokens = [];
        $offset = 0;
        while ($offset < strlen($sql)) {
            if (!preg_match($pattern, $sql, $match, offset:$offset)) throw self::syntaxError($mutation);
            $offset += strlen($match[0]);
            if (trim($match[0]) !== '') $tokens[] = $match[0];
            if (count($tokens) > 2048) throw self::syntaxError($mutation);
        }
        $parser = new self($tokens, $mutation);
        $statement = $mutation ? $parser->mutation() : $parser->statement();
        $parser->take(';');
        if (isset($tokens[$parser->index])) $parser->invalid();
        return $statement;
    }

    private function statement(): array
    {
        $this->requireToken('SELECT');
        $columns = [];
        if (!$this->take('*')) {
            do { $columns[] = $this->identifier(); } while ($this->take(','));
            if (count(array_unique($columns)) !== count($columns)) $this->invalid();
        }
        $this->requireToken('FROM');
        [$schema, $table] = $this->table();
        $conditions = $this->take('WHERE') ? $this->conditions() : [];
        $order = [];
        if ($this->take('ORDER')) {
            $this->requireToken('BY');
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
        return compact('schema', 'table', 'columns', 'conditions', 'order', 'limit');
    }

    private function mutation(): array
    {
        $action = strtoupper($this->tokens[$this->index++] ?? '');
        if (!in_array($action, ['INSERT', 'UPDATE', 'DELETE'], true)) $this->invalid();
        if ($action === 'INSERT') $this->requireToken('INTO');
        if ($action === 'DELETE') $this->requireToken('FROM');
        [$schema, $table] = $this->table();
        if ($action === 'INSERT') {
            $this->requireToken('(');
            $columns = [];
            do { $columns[] = $this->identifier(); } while ($this->take(','));
            if (count(array_unique($columns)) !== count($columns)) $this->invalid();
            $this->requireToken(')');
            $this->requireToken('VALUES');
            $rows = [];
            do {
                $this->requireToken('(');
                $row = [];
                foreach ($columns as $index => $column) {
                    if ($index) $this->requireToken(',');
                    $row[] = $this->writeValue();
                }
                $this->requireToken(')');
                $rows[] = $row;
            } while ($this->take(','));
            return compact('action', 'schema', 'table', 'columns', 'rows');
        }
        $assignments = [];
        if ($action === 'UPDATE') {
            $this->requireToken('SET');
            do {
                $name = $this->identifier();
                if (isset($assignments[$name])) $this->invalid();
                $this->requireToken('=');
                $assignments[$name] = $this->writeValue();
            } while ($this->take(','));
        }
        $this->requireToken('WHERE');
        $conditions = $this->conditions();
        return compact('action', 'schema', 'table', 'assignments', 'conditions');
    }

    private function table(): array
    {
        $name = $this->identifier();
        return $this->take('.') ? [$name, $this->identifier()] : [null, $name];
    }

    private function conditions(): array
    {
        $conditions = [];
        do { $conditions[] = $this->condition(); } while ($this->take('AND'));
        return $conditions;
    }

    private function writeValue(): array
    {
        if ($this->take('DEFAULT')) return ['default', null];
        if ($this->take('NULL')) return ['null', null];
        [$value] = $this->literal();
        return ['value', $value];
    }

    private function condition(): array
    {
        $name = $this->identifier();
        if ($this->take('IS')) {
            $operator = $this->take('NOT') ? 'IS NOT NULL' : 'IS NULL';
            $this->requireToken('NULL');
            return [$name, $operator, null, null];
        }
        $operator = strtoupper($this->tokens[$this->index++] ?? '');
        if (!in_array($operator, ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE'], true)) $this->invalid();
        return [$name, $operator, ...$this->literal()];
    }

    private function literal(): array
    {
        $value = $this->tokens[$this->index++] ?? '';
        if (str_starts_with($value, "'")) return [str_replace("''", "'", substr($value, 1, -1)), null];
        if (preg_match('/^[+-]?(\d+)(?:\.(\d+))?$/D', $value, $number)) {
            $scale = strlen($number[2] ?? '');
            if ($scale <= 30 && strlen(ltrim($number[1], '0')) + $scale <= 65) return [$value, $scale];
            throw new RuntimeException('The numeric value exceeds the supported precision.', 400);
        }
        $this->invalid();
    }

    private function identifier(): string
    {
        $value = $this->tokens[$this->index++] ?? '';
        if (str_starts_with($value, '`')) return str_replace('``', '`', substr($value, 1, -1));
        if (preg_match('/^[a-zA-Z_][a-zA-Z_0-9$]*$/D', $value)) return $value;
        $this->invalid();
    }

    private function take(string $token): bool
    {
        if (strtoupper($this->tokens[$this->index] ?? '') !== $token) return false;
        $this->index++;
        return true;
    }

    private function requireToken(string $token): void
    {
        if (!$this->take($token)) $this->invalid();
    }

    private function invalid(): never
    {
        throw self::syntaxError($this->mutation);
    }

    private static function syntaxError(bool $mutation): RuntimeException
    {
        return new RuntimeException($mutation
            ? 'Use INSERT INTO table (columns) VALUES (...), UPDATE table SET column = value WHERE …, or DELETE FROM table WHERE ….'
            : 'Use one SELECT from a base table, with optional WHERE, ORDER BY and LIMIT.', 400);
    }
}
