<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use PDOException;
use RuntimeException;

/** Small parameterized batches inside the outer transfer transaction. */
final class TransferWriter
{
    private array $rows = [];
    private array $bindings = [];
    private int $size = 0;
    private int $through = 0;
    private ?\PDOStatement $keyCheck = null;

    public function __construct(private PDO $pdo, private TableData $data, private array $columns, private bool $apply,private bool $single=false)
    {
        if (!$columns || count($columns)>128 || count(array_filter($columns,'is_string'))!==count($columns) || count(array_unique($columns))!==count($columns)) {
            throw new RuntimeException('Use 1–128 distinct column names.',400);
        }
        foreach ($columns as $column) {
            if (!isset($data->columns[$column]) || $data->columns[$column]['generated']) {
                throw new RuntimeException('Match file headings to writable destination columns.',400);
            }
        }
        foreach ($data->columns as $field) {
            if (!$field['hasDefault'] && !$field['generated'] && !in_array($field['name'],$columns,true)) {
                throw new RuntimeException('Include all required destination columns.',400);
            }
        }
    }

    public function exists(array $row,int $number): bool
    {
        $data = $this->data;
        if (!$data->primary || array_diff($data->primary,$this->columns) || count($row)!==count($this->columns)) {
            throw new RuntimeException("Include every primary key to check duplicates at row $number.",400);
        }
        $conditions = $values = [];
        foreach ($data->primary as $name) {
            $value = $row[array_search($name,$this->columns,true)];
            if (!is_string($value) && !is_int($value)) throw new RuntimeException("Invalid key at row $number.",400);
            $conditions[] = $data->quote($name).'=?';
            $values[] = $value;
        }
        $lock = $this->apply && $data->driver==='mysql' ? ' FOR UPDATE' : '';
        $this->keyCheck ??= $this->pdo->prepare("SELECT 1 FROM $data->qualified WHERE ".implode(' AND ',$conditions)." LIMIT 1$lock");
        $this->keyCheck->execute($values);
        $exists = $this->keyCheck->fetchColumn()!==false;
        $this->keyCheck->closeCursor();
        return $exists;
    }

    public function accept(array $values,int $number): void
    {
        if (count($values)!==count($this->columns)) throw new RuntimeException("Column count mismatch at row $number.",400);
        $params = [];
        foreach ($values as $i=>$value) {
            $field = $this->data->columns[$this->columns[$i]];
            $type = PDO::PARAM_STR;
            $expr = '?';
            if ($value===null) {
                if (!$field['nullable']) throw new RuntimeException("Unexpected NULL at row $number.",400);
                $type = PDO::PARAM_NULL;
            } elseif ($value instanceof \stdClass && is_string($value->base64 ?? null) && count((array)$value)===1) {
                if (($this->data->driver!=='sqlite' && !$field['binary']) || ($value=base64_decode($value->base64,true))===false) {
                    throw new RuntimeException("Invalid binary value at row $number.",400);
                }
                $type = PDO::PARAM_LOB;
            } elseif (is_bool($value)) {
                $value = $value ? 1 : 0;
                $type = PDO::PARAM_INT;
            } elseif (is_int($value)) $type = PDO::PARAM_INT;
            elseif (is_float($value) && is_finite($value)) {
                $value = json_encode($value,JSON_PRESERVE_ZERO_FRACTION);
                if ($this->data->driver==='sqlite') $expr = 'CAST(? AS REAL)';
            } elseif (!is_string($value) || ($this->data->driver==='pgsql' && str_contains($value,"\0"))) {
                throw new RuntimeException("Use scalar values or encoded binary fields at row $number.",400);
            }
            if (!$this->apply) continue;
            $params[] = $expr;
            $this->bindings[] = [$value,$type];
            $this->size += strlen((string)$value);
        }
        if (!$this->apply) return;
        $this->rows[] = '(' . implode(',',$params) . ')';
        $this->through = $number;
        if ($this->single || count($this->rows)>=100 || count($this->bindings)>=800 || $this->size>=524288) $this->flush();
    }

    private function flush(): void
    {
        if (!$this->rows) return;
        $data = $this->data;
        $insert = $data->driver==='sqlite' ? 'INSERT OR ABORT' : 'INSERT';
        $override = $data->driver==='pgsql' ? ' OVERRIDING SYSTEM VALUE' : '';
        $names = implode(',',array_map($data->quote(...),$this->columns));
        try {
            $query = $this->pdo->prepare("$insert INTO $data->qualified ($names)$override VALUES " . implode(',',$this->rows));
            foreach ($this->bindings as $i=>[$value,$type]) $query->bindValue($i+1,$value,$type);
            $query->execute();
            if ($query->rowCount()!==count($this->rows)) throw new RuntimeException('A trigger skipped rows. The transfer was cancelled.',409);
        } catch (PDOException) {
            $first = $this->through-count($this->rows)+1;
            if ($first===$this->through) throw new RuntimeException("Database rejected row $first. Check types, keys and permissions.",409);
            throw new RuntimeException("Database rejected rows {$first}–$this->through. Check types, keys and permissions.",409);
        }
        $this->rows = $this->bindings = [];
        $this->size = 0;
    }

    public function finish(): void
    {
        if (!$this->apply || !$this->through) return;
        $this->flush();
        if ($this->data->driver!=='pgsql') return;
        foreach ($this->columns as $column) {
            if (!$this->data->columns[$column]['auto']) continue;
            // RESTART is transactional. Never move a sequence backwards or use a name from the upload.
            $find = $this->pdo->prepare('SELECT n.nspname,c.relname,s.seqincrement FROM pg_class c
                JOIN pg_namespace n ON n.oid=c.relnamespace JOIN pg_sequence s ON s.seqrelid=c.oid
                WHERE c.oid=pg_get_serial_sequence(?,?)::regclass');
            $find->execute([$this->data->qualified,$column]);
            $seq = $find->fetch(PDO::FETCH_ASSOC);
            if (!$seq) continue;
            if ((int)$seq['seqincrement']!==1) throw new RuntimeException('Custom sequence increments require native restore.',409);
            $sequence = TableData::identifier($seq['nspname']) . '.' . TableData::identifier($seq['relname']);
            $key = $this->data->quote($column);
            $next = $this->pdo->query("SELECT max($key)::bigint+1 FROM " . $this->data->qualified .
                " HAVING max($key) >= (SELECT last_value + is_called::int FROM $sequence)")->fetchColumn();
            if ($next!==false && preg_match('/^-?[0-9]+$/D',(string)$next)) $this->pdo->exec("ALTER SEQUENCE $sequence RESTART WITH $next");
        }
    }
}
