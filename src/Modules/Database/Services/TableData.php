<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Catalog-verified relation and column descriptors used by the grid, row forms and SQL editor. */
final class TableData
{
    private const PAGE_SIZE = 25;
    private const MAX_OFFSET = 100000;

    public function __construct(
        public readonly string $driver,
        public readonly string $qualified,
        public readonly array $columns,
        public readonly array $primary,
        public readonly bool $insertable,
        public readonly bool $batchEditable,
        public readonly string $revision = '',
    ) {
        if (!$columns) throw new RuntimeException('Cannot access the table columns.', 403);
        if (count($columns) > 128) throw new RuntimeException('The preview supports tables with up to 128 columns.', 413);
    }

    public function quote(string $name): string
    {
        return $this->driver === 'mysql' ? MySqlBrowser::quote($name) : self::identifier($name);
    }

    public static function identifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function orderColumn(string $name): string
    {
        return ($this->driver === 'pgsql' ? $this->qualified . '.' : '') . $this->quote($name);
    }

    public function text(string $column): string
    {
        return $this->driver === 'mysql' ? "CAST($column AS CHAR)" : "CAST($column AS TEXT)";
    }

    public function bytes(string $id, bool $binary): string
    {
        return match ($this->driver) {
            'sqlite' => "length(CAST($id AS BLOB))",
            'pgsql' => $binary ? "octet_length($id)" : "octet_length($id::text)",
            default => "OCTET_LENGTH($id)",
        };
    }

    public function previewColumn(string $id, bool $binary, bool $text): string
    {
        if ($this->driver === 'mysql') return MySqlBrowser::previewColumn($id, $binary, $text);
        $bytes = $this->bytes($id, $binary);
        $size = "'[' || $bytes || ' bytes]'";
        if ($binary) return $size;
        $blob = $this->driver === 'sqlite' ? "WHEN typeof($id) = 'blob' THEN $size " : '';
        $value = $this->text($id);
        return "CASE $blob WHEN length($value) > 256 THEN substr($value,1,256) || '…' ELSE $value END";
    }

    public function versionExpression(array $ids): string
    {
        if ($this->driver === 'mysql') return TableRows::versionExpression($ids);
        if ($this->driver === 'pgsql') {
            // Hash each field separately so SQL NULL stays distinct from a JSON null.
            $hashes = [];
            foreach ($ids as $name => $id) {
                $bytes = $this->columns[$name]['binary'] ? $id : "convert_to($id::text, 'UTF8')";
                $hashes[] = "COALESCE(encode(sha256($bytes),'hex'),'-')";
            }
            return "encode(sha256(convert_to(" . implode(" || ':' || ", $hashes) . ", 'UTF8')), 'hex')";
        }
        // Check size inside SQLite before PDO copies a whole field into PHP.
        $hashes = array_map(fn($id) => 'CASE WHEN ' . $this->bytes($id, false) . ' > ' . SqliteBrowser::MAX_DIGEST_BYTES
            . " THEN fm_digest('oversize', NULL) ELSE fm_digest(typeof($id),$id) END", $ids);
        return "fm_digest('row'," . implode(' || ', $hashes) . ')';
    }

    /** SQLite does not accept DEFAULT as a standalone assignment or VALUES expression. */
    public function defaultSql(string $name): string
    {
        if ($this->driver !== 'sqlite') return 'DEFAULT';
        $default = $this->columns[$name]['default'] ?? 'NULL';
        if (!preg_match("~^(?:NULL|TRUE|FALSE|CURRENT_(?:DATE|TIME|TIMESTAMP)|[+-]?[0-9]+(?:[.][0-9]+)?|'(?:''|[^'])*')$~iD", $default)) {
            throw new RuntimeException('For a computed SQLite default, omit the column on insert.', 400);
        }
        return $default;
    }

    public function rows(PDO $pdo, array $input): array
    {
        $qualified = $this->qualified;
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,
            'max_range'=>intdiv(self::MAX_OFFSET, self::PAGE_SIZE) + 1]]);
        $direction = $input['direction'] ?? 'asc';
        if ($page === false || !in_array($direction, ['asc', 'desc'], true)) {
            throw new RuntimeException('Invalid table, page or sort direction.', 400);
        }

        $primary = $this->primary;
        $select = $orderable = $operators = $textColumns = $display = [];
        foreach ($this->columns as $metadata) {
            $name = $metadata['name'];
            $type = $metadata['type'];
            $identifier = $this->quote($name);
            $binary = $metadata['binary'];
            $text = $metadata['text'];
            $label = substr($metadata['label'], 0, 160);
            if (preg_match('//u', $label) !== 1) $label = $type;
            $column = compact('name','type','label') + ['nullable'=>$metadata['nullable'], 'key'=>$metadata['key'],
                'editable'=>!$binary && !$metadata['auto'] && !$metadata['generated']];
            $select[$name] = $this->previewColumn($identifier, $binary, $text);
            $column['sortable'] = !$binary && $column['type'] !== 'json';
            $column['operators'] = $binary || $column['type'] === 'json' ? ['null', 'not-null']
                : ($text ? ['equals', 'contains', 'null', 'not-null'] : ['equals', 'null', 'not-null']);
            $operators[$name] = $column['operators'];
            $textColumns[$name] = $text;
            if ($column['sortable']) $orderable[$name] = $this->orderColumn($name);
            $display[] = $column;
        }
        $order = [];
        $sort = $input['sort'] ?? null;
        if ($sort !== null) {
            if (!is_string($sort) || !isset($orderable[$sort])) throw new RuntimeException('Column cannot be sorted.', 400);
            $order[] = $orderable[$sort] . ' ' . strtoupper($direction);
        }
        $keys = array_values(array_intersect($primary, array_keys($select)));
        foreach ($keys ?: array_keys($orderable) as $name) {
            if ($sort !== (string) $name) $order[] = $this->orderColumn((string) $name) . ' ASC';
        }
        [$where, $values] = $this->filters($input['filters'] ?? '[]', $operators, $textColumns);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $insertable = $this->insertable;
        $identity = $insertable ? TableRows::identityColumns($primary, $display) : [];
        $projection = [...$select, ...array_map(fn(string $name) => $this->text($this->quote($name)), $identity)];
        $rows = $pdo->prepare('SELECT ' . implode(', ', $projection) . ' FROM ' . $qualified
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ($order ? ' ORDER BY ' . implode(', ', $order) : '')
            . ' LIMIT ' . (self::PAGE_SIZE + 1) . ' OFFSET ' . $offset);
        $rows->execute($values);
        $result = $rows->fetchAll(PDO::FETCH_NUM);
        $more = count($result) > self::PAGE_SIZE;
        $result = array_slice($result, 0, self::PAGE_SIZE);
        $rowIds = [];
        if ($identity) {
            foreach ($result as &$row) $rowIds[] = TableRows::encodeIdentity(array_splice($row, count($display)));
            unset($row);
        }
        return ['columns'=>$display, 'rows'=>$result, 'rowIds'=>$rowIds, 'insertable'=>$insertable, 'batchEditable'=>$this->batchEditable, 'page'=>$page, 'offset'=>$offset,
            'hasNext'=>$more && $offset < self::MAX_OFFSET, 'limitReached'=>$more && $offset >= self::MAX_OFFSET];
    }

    public function comparison(string $id, string $type, string $operator, ?string $value, ?int $scale): string
    {
        if ($value === null) return "$id $operator";
        if ($operator === 'LIKE' && $this->driver === 'pgsql' && $type === 'jsonb') $id = $this->text($id);
        $operand = $scale === null || $this->driver !== 'mysql' ? '?' : "CAST(? AS DECIMAL(65, $scale))";
        return "$id $operator $operand";
    }

    public function queryConditions(array $conditions, array $columns, array $comparable): array
    {
        $where = $values = [];
        foreach ($conditions as [$name, $operator, $value, $scale]) {
            if (!isset($columns[$name]) || ($value !== null && !isset($comparable[$name]))) {
                throw new RuntimeException('A column in WHERE cannot be used with that comparison.', 400);
            }
            $where[] = $this->comparison($this->quote($name), $columns[$name]['type'], $operator, $value, $scale);
            if ($value !== null) $values[] = $value;
        }
        return [$where, $values];
    }

    public function exportFilters(mixed $encoded): array
    {
        $allowed = $text = [];
        foreach ($this->columns as $name=>$field) {
            $text[$name] = $field['text'];
            $allowed[$name] = $field['binary'] || $field['type']==='json' ? ['null','not-null']
                : ($field['text'] ? ['equals','contains','null','not-null'] : ['equals','null','not-null']);
        }
        return $this->filters($encoded,$allowed,$text);
    }

    private function filters(mixed $encoded, array $allowed, array $textColumns): array
    {
        $filters = is_string($encoded) && strlen($encoded) <= 24000 ? json_decode($encoded, true, 8) : null;
        if (!is_array($filters) || !array_is_list($filters) || count($filters) > 5) throw new RuntimeException('Invalid column filters.', 400);
        $conditions = $values = [];
        foreach ($filters as $filter) {
            $name = $filter['column'] ?? null;
            $operator = $filter['operator'] ?? null;
            $value = $filter['value'] ?? '';
            if (!is_string($name) || !isset($allowed[$name]) || !in_array($operator, $allowed[$name], true)
                || !is_string($value) || strlen($value) > 1024) throw new RuntimeException('Invalid column filter.', 400);
            $identifier = $this->quote($name);
            // Compare scalar values in their displayed form, including integers larger than JS or SQL floating-point precision.
            $asText = ($operator === 'equals' && !$textColumns[$name])
                || ($this->driver === 'pgsql' && $this->columns[$name]['type'] === 'jsonb');
            $operand = $asText ? $this->text($identifier) : $identifier;
            $conditions[] = $operand . match ($operator) {
                'null' => ' IS NULL', 'not-null' => ' IS NOT NULL', 'contains' => " LIKE ? ESCAPE '!'", 'equals' => ' = ?',
            };
            if ($operator === 'contains') $values[] = '%' . strtr($value, ['!'=>'!!', '%'=>'!%', '_'=>'!_']) . '%';
            if ($operator === 'equals') $values[] = $value;
        }
        return [$conditions, $values];
    }

}
