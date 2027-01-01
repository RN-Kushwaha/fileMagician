<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use RuntimeException;

/** Parse bounded SELECTs and single-table writes into identifiers and bound values. */
final class SelectQuery
{
    private int $index = 0;

    private function __construct(private readonly array $tokens, private readonly bool $mutation, private readonly string $driver) {}

    public static function parse(mixed $sql, bool $mutation = false, string $driver = 'mysql'): array
    {
        if (!is_string($sql) || strlen($sql) > 8192 || trim($sql) === '' || preg_match('//u', $sql) !== 1 || str_contains($sql, "\0")) {
            throw new RuntimeException('Enter a SQL statement of up to 8 KiB.', 400);
        }
        $pattern = <<<'REGEX'
~\G(?:\s+|(?:`(?:``|[^`])*`)|"(?:""|[^"])*"|'(?:''|[^'])*'|(?:[+-]?\d+(?:\.\d+)?)(?![a-zA-Z_0-9$])|[a-zA-Z_][a-zA-Z_0-9$]*|:[a-zA-Z_][a-zA-Z_0-9]*|<=|>=|<>|!=|[().*;,=<>+])~
REGEX;
        $tokens = [];
        $offset = 0;
        while ($offset < strlen($sql)) {
            if (!preg_match($pattern, $sql, $match, offset:$offset)) throw self::syntaxError($mutation);
            $offset += strlen($match[0]);
            if (trim($match[0]) !== '') $tokens[] = $match[0];
            if (count($tokens) > 2048) throw self::syntaxError($mutation);
        }
        $parser = new self($tokens, $mutation, $driver);
        $statement = $mutation ? $parser->mutation() : $parser->statement();
        $parser->take(';');
        if (isset($tokens[$parser->index])) $parser->invalid();
        if (!$mutation) {
            $names = $shape = [];
            foreach ($tokens as $token) {
                if ($token[0]===':') $names[substr($token,1)] = true;
                $shape[] = preg_match("/^[':0-9+\\-]/",$token) ? '?' : $token;
            }
            $statement['parameters'] = array_keys($names);
            $statement['fingerprint'] = substr(hash('sha256',serialize($shape)),0,16);
        }
        return $statement;
    }

    private int $blocks = 0;
    private ?string $schema = null;

    private function statement(): array
    {
        $cte = [];
        $recursive = false;
        if ($this->take('WITH')) {
            $recursive = $this->take('RECURSIVE');
            do {
                $name = $this->identifier();
                if (isset($cte[$name])) $this->invalid();
                $names = [];
                if ($this->take('(')) {
                    do { $names[] = $this->identifier(); } while ($this->take(','));
                    if (count(array_unique($names))!==count($names)) $this->invalid();
                    $this->requireToken(')');
                }
                $this->requireToken('AS');
                $this->requireToken('(');
                $cte[$name] = $this->block(seed:$recursive);
                $cte[$name]['names'] = $names;
                if ($recursive && $this->take('UNION')) {
                    // Set recursion over stored fields only. A cycle cannot grow a counter or path.
                    $all = $this->take('ALL');
                    $step = $this->block(advance:$all);
                    $relations = static fn($block)=>[$block['table'],...array_column($block['joins'],1)];
                    if ($step['group'] || $step['having'] || $step['distinct'] || !$step['fields']
                        || !$step['joins'] || array_diff(array_column($step['joins'],0),['INNER'])
                        || count(array_keys($relations($step),$name,true))!==1
                        || in_array($name,$relations($cte[$name]),true)) $this->invalid();
                    $this->checkStep($step['where']);
                    foreach ($step['fields'] as [$expr]) if (isset($expr['fn'])) $this->invalid();
                    if ($all) $this->boundedDepth($name,$cte[$name],$step);
                    $cte[$name]['all'] = $all;
                    $cte[$name]['step'] = $step;
                }
                $this->requireToken(')');
            } while ($this->take(','));
        }
        $query = $this->block();
        $union = [];
        while ($this->take('UNION')) $union[] = [$this->take('ALL'),$this->block()];
        $order = $this->order();
        $limit = $this->take('LIMIT') ? $this->integer(1,100) : 25;
        $offset = $this->take('OFFSET') ? $this->integer(0,100000) : 0;
        return compact('cte','recursive','query','union','order','limit','offset') + ['schema'=>$this->schema];
    }

    // UNION ALL must increment the same recursive column tested by a mandatory upper bound.
    private function boundedDepth(string $name,array $seed,array $step): void
    {
        $alias = $step['alias'];
        foreach ($step['joins'] as [,$table,$as]) if ($table===$name) $alias = $as;
        $last = count($seed['fields'])-1;
        $depth = $seed['names'][$last] ?? $seed['fields'][$last][1] ?? null;
        foreach ($step['fields'] as $i=>[$field]) {
            if ($i!==$last && !empty($field['increment'])) $this->invalid();
        }
        $expr = $step['fields'][$last][0] ?? [];
        $guard = $step['where'][0] ?? [];
        $value = $guard['values'][0] ?? [];
        if ($depth===null || !isset($seed['fields'][$last][0]['zero']) || count($step['fields'])!==$last+1
            || empty($expr['increment']) || $expr['ref']!==[$alias,$depth] || ($guard['expr']['ref'] ?? null)!==$expr['ref']
            || ($guard['op'] ?? null)!=='<' || ($value[1] ?? null)!==0 || $value[0]<1 || $value[0]>64
            || in_array('OR',$step['where'],true)) {
            throw new RuntimeException('Recursive UNION ALL needs a final zero depth, a depth increment and a first WHERE depth < 1–64 condition joined only by AND.',400);
        }
    }

    private function checkStep(array $parts): void
    {
        foreach ($parts as $part) {
            if (!empty($part['sub'])) $this->invalid();
            if (isset($part['nested'])) $this->checkStep($part['nested']);
        }
    }

    private function integer(int $min,int $max): int
    {
        $token = $this->tokens[$this->index++] ?? '';
        if (!preg_match('/^[0-9]{1,6}$/D',$token) || $token<$min || $token>$max) {
            throw new RuntimeException("Enter a value from $min to $max.",400);
        }
        return (int)$token;
    }

    private function alias(): ?string
    {
        $next = $this->tokens[$this->index] ?? '';
        if (!$this->take('AS') && (!preg_match('/^[a-zA-Z_]/',$next) || in_array(strtoupper($next),
            ['FROM','INNER','LEFT','RIGHT','FULL','CROSS','NATURAL','JOIN','ON','WHERE','GROUP','HAVING','ORDER','LIMIT','OFFSET','UNION','FOR','INTO'],true))) return null;
        $alias = $this->identifier();
        if (!DatabaseConnections::validIdentifier($alias) || strlen($alias)>60) $this->invalid();
        return $alias;
    }

    private function block(bool $seed=false,bool $advance=false): array
    {
        if (++$this->blocks>8) $this->invalid();
        $this->requireToken('SELECT');
        $distinct = $this->take('DISTINCT');
        $fields = [];
        if (!$this->take('*')) {
            do {
                $expr = $seed && $this->take('0') ? ['zero'=>true] : $this->expression();
                if ($advance && ($this->take('+1') || $this->take('+'))) {
                    if ($this->tokens[$this->index-1]==='+') $this->requireToken('1');
                    $expr['increment'] = true;
                }
                $fields[] = [$expr,$this->alias()];
            } while ($this->take(','));
        }
        $this->requireToken('FROM');
        [$schema,$table] = $this->table();
        if ($schema!==null) {
            if ($this->schema!==null && $schema!==$this->schema) $this->invalid();
            $this->schema = $schema;
        }
        $alias = $this->alias() ?? $table;
        $joins = [];
        $seen = [$alias=>true];
        while ($this->take('LEFT') || $this->take('INNER') || $this->take('JOIN')) {
            $kind = strtoupper($this->tokens[$this->index - 1]);
            if ($kind!=='JOIN') $this->requireToken('JOIN');
            $related = $this->identifier();
            $as = $this->alias() ?? $related;
            if (isset($seen[$as]) || count($joins)>=8) $this->invalid();
            $this->requireToken('ON');
            $pairs = [];
            do {
                $left = $this->reference();
                $this->requireToken('=');
                $right = $this->reference();
                if ($left[0]===$as) [$left,$right] = [$right,$left];
                if (!isset($seen[$left[0]]) || $right[0]!==$as || count($pairs)>=16) $this->invalid();
                $pairs[] = [$left,$right];
            } while ($this->take('AND'));
            $seen[$as] = true;
            $joins[] = [$kind==='LEFT'?'LEFT':'INNER',$related,$as,$pairs];
        }
        $where = $this->take('WHERE') ? $this->predicate(false) : [];
        $group = [];
        if ($this->take('GROUP')) {
            $this->requireToken('BY');
            do { $group[] = $this->reference(); } while ($this->take(','));
        }
        $having = $this->take('HAVING') ? $this->predicate(true) : [];
        return compact('distinct','fields','table','alias','joins','where','group','having');
    }

    private function order(): array
    {
        $order = [];
        if ($this->take('ORDER')) {
            $this->requireToken('BY');
            do {
                $ref = $this->reference();
                $direction = $this->take('DESC') ? 'DESC' : 'ASC';
                if ($direction==='ASC') $this->take('ASC');
                $order[] = [$ref,$direction];
            } while ($this->take(','));
        }
        return $order;
    }

    private function expression(): array
    {
        if (($this->tokens[$this->index+1] ?? '')!=='(') return ['ref'=>$this->reference()];
        $fn = strtoupper($this->tokens[$this->index]);
        $ranking = in_array($fn,['ROW_NUMBER','RANK','DENSE_RANK','PERCENT_RANK','CUME_DIST','NTILE'],true);
        $windowValue = in_array($fn,['LAG','LEAD','FIRST_VALUE','LAST_VALUE','NTH_VALUE'],true);
        if (!$ranking && !$windowValue && !in_array($fn,['COUNT','AVG','SUM','MIN','MAX'],true)) $this->invalid();
        $this->index += 2;
        $distinct = !$ranking && !$windowValue && $this->take('DISTINCT');
        $ref = $ranking || ($fn==='COUNT' && !$distinct && $this->take('*')) ? null : $this->reference();
        $argument = null;
        if ($fn==='NTILE') $argument = $this->integer(1,10000);
        if ($fn==='NTH_VALUE' || (in_array($fn,['LAG','LEAD'],true) && ($this->tokens[$this->index] ?? '')===',')) {
            $this->requireToken(',');
            $argument = $this->integer(1,10000);
        }
        $this->requireToken(')');
        $window = null;
        if ($this->take('OVER')) {
            $this->requireToken('(');
            $partition = [];
            if ($this->take('PARTITION')) {
                $this->requireToken('BY');
                do { $partition[] = $this->reference(); } while ($this->take(','));
            }
            $order = $this->order();
            $frame = '';
            if ($distinct) $this->invalid();
            if ($this->take('ROWS')) {
                if ($ranking || in_array($fn,['LEAD','LAG'],true) || !$order) $this->invalid();
                $this->requireToken('BETWEEN');
                $start = $this->take('UNBOUNDED') ? 'UNBOUNDED' : $this->integer(0,10000);
                $this->requireToken('PRECEDING');
                $this->requireToken('AND');
                if ($this->take('CURRENT')) {
                    $this->requireToken('ROW');
                    $end = 'CURRENT ROW';
                } else {
                    $end = ($this->take('UNBOUNDED') ? 'UNBOUNDED' : $this->integer(0,10000)).' FOLLOWING';
                    $this->requireToken('FOLLOWING');
                }
                $frame = " ROWS BETWEEN $start PRECEDING AND $end";
            }
            $window = [$partition,$order,$frame];
            $this->requireToken(')');
        } elseif ($ranking || $windowValue) $this->invalid();
        return compact('fn','distinct','ref','window','argument');
    }

    private function predicate(bool $having, int $depth=0): array
    {
        if ($depth>8) $this->invalid();
        $parts = [];
        do {
            if ($this->take('(')) {
                $parts[] = ['nested'=>$this->predicate($having,$depth+1)];
                $this->requireToken(')');
            } else {
                $expr = $having ? $this->expression() : ['ref'=>$this->reference()];
                $values = $sub = [];
                $rightField = null;
                if ($this->take('IS')) {
                    $op = $this->take('NOT') ? 'IS NOT NULL' : 'IS NULL';
                    $this->requireToken('NULL');
                } else {
                    $not = $this->take('NOT');
                    $op = strtoupper($this->tokens[$this->index++] ?? '');
                    if ($op==='IN') {
                        $this->requireToken('(');
                        if (strtoupper($this->tokens[$this->index] ?? '')==='SELECT') $sub = $this->block();
                        else do { $values[] = $this->literal(); } while ($this->take(','));
                        $this->requireToken(')');
                    } elseif ($op==='BETWEEN') {
                        $values[] = $this->literal();
                        $this->requireToken('AND');
                        $values[] = $this->literal();
                    } elseif ($op==='LIKE' || (!$not && in_array($op,['=','!=','<>','<','>','<=','>='],true))) {
                        if (($this->tokens[$this->index+1] ?? '')==='.') $rightField = $this->reference();
                        else $values[] = $this->literal();
                    } else $this->invalid();
                    if ($not) $op = "NOT $op";
                }
                $parts[] = compact('expr','op','values','sub','rightField');
            }
            if ($this->take('AND')) $parts[] = 'AND';
            elseif ($this->take('OR')) $parts[] = 'OR';
            else break;
        } while (true);
        return $parts;
    }

    private function reference(): array
    {
        $name = $this->identifier();
        return $this->take('.') ? [$name, $this->identifier()] : [null, $name];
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
        $name = $this->mutation ? $this->identifier() : $this->reference();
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
        if (!$this->mutation && str_starts_with($value, ':')) return [null,null,substr($value,1)];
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
        if ($this->driver !== 'mysql' && str_starts_with($value, '"')) return str_replace('""', '"', substr($value, 1, -1));
        if (preg_match('/^[a-zA-Z_][a-zA-Z_0-9$]*$/D', $value)) return $this->driver === 'pgsql' ? strtolower($value) : $value;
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
            : 'Use a SELECT with supported columns, joins, filters, grouping and a LIMIT from 1 to 100.', 400);
    }
}
