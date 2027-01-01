<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Compile the bounded read grammar. Every base relation must pass the adapter's catalog lookup. */
final class ReadQuery
{
    private TableData $main;
    private array $catalog = [];
    private array $cte = [];
    private array $values = [];
    private array $params;

    private function __construct(private \Closure $lookup, array $input, private bool $cooperative)
    {
        $raw = $input['parameters'] ?? '{}';
        $params = is_string($raw) && strlen($raw)<=16384 ? json_decode($raw,true,3,JSON_BIGINT_AS_STRING) : null;
        if (!is_array($params) || count($params)>128) throw new RuntimeException('Provide named parameter values as a JSON object.',400);
        $this->params = $params;
    }

    public static function run(PDO $pdo,array $statement,callable $resolve,bool $explain,array $input=[]): array
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $actual = $explain && ($input['actual'] ?? '')==='1';
        $compiler = new self($resolve(...),$input,$driver==='sqlite' && empty($input['sqliteProgress']) && (!$explain || $actual));
        [$sql,$columns,$aggregate,$ordered] = $compiler->compile($statement,$input);
        $fingerprint = $statement['fingerprint'];
        if (isset($input['calculation'])) {
            $fingerprint = substr(hash('sha256',serialize([$fingerprint,$input['calculation'],$input['group'],$input['measure'] ?? ''])),0,16);
        }
        if (is_resource($input['stream'] ?? null)) {
            return QueryControl::execute($pdo,$input,$sql,static fn($_,$marker,$signal)=>
                DataTransfer::query($pdo,$sql,$columns,$compiler->values,$input,$marker,$signal));
        }
        if ($explain) {
            return QueryControl::execute($pdo,$input,$sql,static fn($marked)=>
                QueryPlan::inspect($pdo,$driver,$marked,$compiler->values,$actual) + ['allowAnalyze'=>$input['allowAnalyze'] ?? false]);
        }
        if (isset($input['calculation'])) $statement['limit'] = 100;
        return QueryControl::execute($pdo,$input,$sql,static function ($marked) use ($pdo,$compiler,$statement,$columns,$aggregate,$ordered,$fingerprint) {
            $query = $pdo->prepare($marked);
            $query->execute($compiler->values);
            $rows = [];
            $previewOnly = false;
            while (($row = $query->fetch(PDO::FETCH_NUM))!==false) {
                if (count($rows)===$statement['limit']) break;
                if (array_pop($row)) $previewOnly = true;
                $rows[] = $row;
            }
            return compact('columns','rows','previewOnly','aggregate','ordered','fingerprint') + ['hasMore'=>$row!==false,'pageSize'=>$statement['limit']];
        });
    }

    private function compile(array $statement,array $input): array
    {
        $prefix = [];
        foreach ($statement['cte'] as $name=>$block) {
            [$body,$fields] = $this->block($block);
            if ($block['names']) {
                if (count($block['names'])!==count($fields)) throw new RuntimeException('Match each CTE column to one output field.',400);
                $fields = array_combine($block['names'],$fields);
            }
            $id = $this->main->quote('fm_cte_' . count($prefix));
            $this->cte[$name] = new TableData($this->main->driver,$id,$fields,[],false,false);
            if (isset($block['step'])) {
                [$step,$next] = $this->block($block['step']);
                if (array_column($fields,'type')!==array_column($next,'type') || in_array(true,array_column($next,'binary'),true)) {
                    throw new RuntimeException('Use matching nonbinary fields for a recursive search.',400);
                }
                $body .= ($block['all']?' UNION ALL ':' UNION ').$step;
            }
            $prefix[] = "$id AS ($body)";
        }
        [$sql,$fields,$sources,$aggregate] = $this->block($statement['query']);
        $main = $this->main;
        foreach ($statement['union'] as [$all,$block]) {
            [$part,$other] = $this->block($block);
            if (count($fields)!==count($other)) throw new RuntimeException('UNION branches need matching columns.',400);
            foreach (array_values($other) as $i=>$field) {
                if ($field['binary']!==array_values($fields)[$i]['binary']) throw new RuntimeException('Use matching binary columns.',400);
            }
            $sql .= ($all?' UNION ALL ':' UNION ') . $part;
        }
        $order = [];
        foreach ($statement['order'] as [[$source,$name],$direction]) {
            $key = $source===null ? $name : "$source.$name";
            if (isset($fields[$key])) $id = $fields[$key]['id'];
            elseif ($statement['union']) throw new RuntimeException('Order a union by its output columns.',400);
            else [$id] = $this->field($sources,[$source,$name],true);
            $order[] = "$id $direction";
        }
        if (!$aggregate && !$statement['union'] && !$statement['query']['distinct']) {
            foreach ($sources as $alias=>$source) foreach ($source->primary as $pk) {
                if (!$source->columns[$pk]['binary']) $order[] = $main->quote((string)$alias) . '.' . $main->quote($pk);
            }
        }
        if ($statement['union'] || $statement['query']['distinct']) {
            foreach ($fields as $field) if (!$field['binary'] && $field['type']!=='json') $order[] = $field['id'];
        } elseif ($aggregate) {
            foreach ($statement['query']['group'] as $ref) $order[] = $this->field($sources,$ref,true)[0];
        }
        $prefixSql = $prefix?($statement['recursive']?'WITH RECURSIVE ':'WITH ') . implode(', ',$prefix) . ' ':'';
        if (is_resource($input['stream'] ?? null) || isset($input['calculation'])) {
            // LIMIT is the page size in the editor. All-page actions retain the explicit starting offset.
            $export = is_resource($input['stream'] ?? null);
            $cap = $export ? DataTransfer::DATA_ROWS+1 : ($main->driver==='sqlite' ? -1 : '9223372036854775807');
            if ($export || $statement['offset']) {
                $sql .= ($order?' ORDER BY '.implode(', ',$order):'')." LIMIT $cap OFFSET ".$statement['offset'];
            }
            if ($export) return [$prefixSql.$sql,$fields,false,(bool)$order];
            return $this->report($prefixSql,$sql,$fields,$input);
        }
        $limit = $statement['limit'];
        $page = filter_var($input['queryPage'] ?? 0,FILTER_VALIDATE_INT);
        $offset = $statement['offset'] + $page*$limit;
        if ($page===false || $page<0 || $offset>100000) throw new RuntimeException('Choose a page within the first 100,000 rows.',400);
        $sql .= ($order?' ORDER BY ' . implode(', ',$order):'') . ' LIMIT ' . ($limit+1) . ' OFFSET ' . $offset;
        // Bound large values after grouping, ordering and DISTINCT have used the real fields.
        $maxBytes = min(65536,intdiv(4194304,($limit+1)*count($fields)));
        $select = $previews = $columns = [];
        foreach ($fields as $name=>$field) {
            $id = 'fm_result.' . $field['id'];
            $binary = $field['binary'];
            $size = $main->bytes($id,$binary);
            $guard = $binary ? "$id IS NOT NULL" : "$size > $maxBytes";
            if ($main->driver==='sqlite') $guard = "typeof($id) = 'blob' OR $guard";
            $previews[] = $guard;
            $preview = $main->previewColumn($id,$binary,$field['text']);
            $value = $main->driver==='pgsql' ? $main->text($id) : $id;
            $select[] = $binary ? $preview : "CASE WHEN $guard THEN $preview ELSE $value END";
            $columns[] = ['name'=>(string)$name,'label'=>$field['label'],'sortable'=>false];
        }
        $select[] = 'CASE WHEN ' . implode(' OR ',$previews) . ' THEN 1 ELSE 0 END';
        return [$prefixSql . 'SELECT ' . implode(', ',$select) . " FROM ($sql) AS fm_result",
            $columns,$aggregate,(bool)$order];
    }

    private function report(string $prefix,string $sql,array $fields,array $input): array
    {
        $fn = $input['calculation'];
        $group = $input['group'] ?? '';
        $measure = $input['measure'] ?? '';
        $sort = $input['sort'] ?? 'name';
        if (!in_array($fn,['count','sum','avg','min','max'],true) || !is_string($group) || !isset($fields[$group])
            || $fields[$group]['binary'] || !is_string($measure) || !in_array($sort,['name','original','desc','asc'],true)) {
            throw new RuntimeException('Choose a valid grouping column and calculation.',400);
        }
        $key = $fields[$group]['id'];
        $value = '*';
        if ($fn!=='count') {
            if (!isset($fields[$measure]) || $fields[$measure]['binary']
                || !preg_match('/^(?:(?:tiny|small|medium|big)?int(?:eger|[248])?|numeric|decimal|real|double(?: precision)?|float[48]?|number)$/iD',$fields[$measure]['type'])) {
                throw new RuntimeException('Select a numeric measure for database calculations.',400);
            }
            $value = $fields[$measure]['id'];
        }
        $page = filter_var($input['queryPage'] ?? 0,FILTER_VALIDATE_INT);
        if ($page===false || $page<0 || $page>1000) throw new RuntimeException('Invalid group page.',400);
        $order = in_array($sort,['desc','asc'],true) ? 'fm_value '.$sort.', ' : '';
        $guard = $this->main->bytes($key,false).' > 8192';
        if ($this->main->driver==='sqlite') $guard .= " OR typeof($key)='blob'";
        $sql = $prefix."SELECT CASE WHEN $guard THEN NULL ELSE $key END AS fm_key, $fn($value) AS fm_value,
            COUNT(*) AS fm_count, CASE WHEN $guard THEN 1 ELSE 0 END FROM ($sql) AS fm_source
            GROUP BY $key ORDER BY $order$key LIMIT 101 OFFSET ".($page*100);
        $columns = [['name'=>$group],['name'=>strtoupper($fn)],['name'=>'Rows']];
        return [$sql,$columns,true,true];
    }

    private function source(string $name): TableData
    {
        if (isset($this->cte[$name])) return $this->cte[$name];
        if (count($this->catalog)>=16 && !isset($this->catalog[$name])) throw new RuntimeException('Use at most 16 tables.',400);
        $source = $this->catalog[$name] ??= ($this->lookup)($name);
        $this->main ??= $source;
        return $source;
    }

    private function block(array $block): array
    {
        $alias = $block['alias'];
        $base = $this->source($block['table']);
        $sources = [$alias=>$base];
        $from = $base->qualified . ' AS ' . $base->quote($alias);
        foreach ($block['joins'] as [$kind,$table,$as,$pairs]) {
            $other = $sources[$as] = $this->source($table);
            $on = [];
            foreach ($pairs as [$left,$right]) $on[] = $this->field($sources,$left,true)[0] . ' = ' . $this->field($sources,$right,true)[0];
            $from .= " $kind JOIN " . $other->qualified . ' AS ' . $base->quote($as) . ' ON ' . implode(' AND ',$on);
        }
        $entries = $block['fields'];
        if (!$entries) foreach ($sources as $key=>$source) foreach ($source->columns as $name=>$column) {
            $entries[] = [['ref'=>[(string)$key,(string)$name]],null];
        }
        if (count($entries)>128) throw new RuntimeException('Select up to 128 result columns.',413);
        $group = $select = $fields = $plain = [];
        foreach ($block['group'] as $ref) $group[] = $this->field($sources,$ref,true)[0];
        $aggregate = (bool)$group;
        foreach ($entries as $i=>[$expr,$as]) {
            [$id,$field,$label] = $this->expression($sources,$expr);
            $name = $as ?? $label;
            if (isset($fields[$name])) throw new RuntimeException('Give each result column a unique name.',400);
            if (!isset($expr['fn'])) $plain[] = $id;
            elseif (!$expr['window']) $aggregate = true;
            $internal = $base->quote('fm_' . $i);
            $select[] = "$id AS $internal";
            $fields[$name] = ['id'=>$internal,'name'=>$name,'expression'=>$id] + $field;
        }
        if ($aggregate && array_diff($plain,$group)) throw new RuntimeException('Group every selected non-aggregate column.',400);
        $where = $this->predicate($sources,$block['where'],[]);
        if ($this->cooperative) {
            // Depend on every joined input so SQLite checks the inner scan as well as the outer loop.
            $inputs = [];
            foreach ($sources as $alias=>$source) {
                $col = $this->field($sources,[(string)$alias,(string)array_key_first($source->columns)])[0];
                $inputs[] = "($col IS NULL)";
            }
            $where = 'fm_running('.implode('+',$inputs).')' . ($where!=='' ? " AND ($where)" : '');
        }
        $having = $this->predicate($sources,$block['having'],$fields);
        $sql = 'SELECT ' . ($block['distinct']?'DISTINCT ':'') . implode(', ',$select) . ' FROM ' . $from
            . ($where!==''?' WHERE ' . $where:'') . ($group?' GROUP BY ' . implode(', ',$group):'')
            . ($having!==''?' HAVING ' . $having:'');
        return [$sql,$fields,$sources,$aggregate];
    }

    private function field(array $sources,array $ref,bool $compare=false): array
    {
        [$alias,$name] = $ref;
        if ($alias===null) {
            $keys = array_keys(array_filter($sources,static fn($t)=>isset($t->columns[$name])));
            if (count($keys)>1) throw new RuntimeException('Use table.column for ambiguous columns.',400);
            $alias = (string)($keys[0] ?? '');
        }
        $table = $sources[$alias] ?? null;
        $field = $table->columns[$name] ?? null;
        if (!$field) throw new RuntimeException('A referenced table or column is unavailable.',400);
        if ($compare && ($field['binary'] || $field['type']==='json')) throw new RuntimeException('This column cannot be compared or sorted.',400);
        return [$table->quote($alias) . '.' . ($field['id'] ?? $table->quote($name)),$field,(count($sources)>1?"$alias.":'') . $name];
    }

    private function expression(array $sources,array $expr): array
    {
        if (isset($expr['zero'])) return ['0',['type'=>'numeric','label'=>'Depth','binary'=>false,'text'=>false],'0'];
        if (!isset($expr['fn'])) {
            [$id,$field,$name] = $this->field($sources,$expr['ref']);
            if (!empty($expr['increment'])) {
                if ($field['type']!=='numeric') throw new RuntimeException('Only increment the recursive depth.',400);
                $id .= ' + 1';
            }
            return [$id,$field,$name];
        }
        $fn = $expr['fn'];
        [$id,$field,$name] = $expr['ref'] ? $this->field($sources,$expr['ref'],$fn!=='COUNT') : [str_starts_with($fn,'COUNT')?'*':'',null,'*'];
        $prefix = $fn . '(' . ($expr['distinct']?'DISTINCT ':'');
        $suffix = $expr['argument']===null ? '' : ($id!==''?', ':'').$expr['argument'];
        $sql = $prefix . $id . $suffix . ')';
        if ($expr['window']) {
            [$partition,$order,$frame] = $expr['window'];
            $parts = $sort = [];
            foreach ($partition as $ref) $parts[] = $this->field($sources,$ref,true)[0];
            foreach ($order as [$ref,$dir]) $sort[] = $this->field($sources,$ref,true)[0] . ' ' . $dir;
            $sql .= ' OVER (' . ($parts?'PARTITION BY ' . implode(', ',$parts) . ' ':'') . ($sort?'ORDER BY ' . implode(', ',$sort):'') . $frame . ')';
        }
        $column = in_array($fn,['MIN','MAX','LEAD','LAG','FIRST_VALUE','LAST_VALUE','NTH_VALUE'],true) ? $field : ['type'=>'numeric','label'=>$fn,'binary'=>false,'text'=>false];
        return [$sql,$column,$prefix . ($fn==='NTILE'?'':$name) . $suffix . ')'];
    }

    private function predicate(array $sources,array $parts,array $fields): string
    {
        $out = [];
        foreach ($parts as $part) {
            if (is_string($part)) { $out[] = $part; continue; }
            if (isset($part['nested'])) { $out[] = '(' . $this->predicate($sources,$part['nested'],$fields) . ')'; continue; }
            $expr = $part['expr'];
            $alias = !isset($expr['fn']) && $expr['ref'][0]===null ? ($fields[$expr['ref'][1]] ?? null) : null;
            [$id,$field] = $alias ? [$alias['expression'],$alias] : $this->expression($sources,$expr);
            $op = $part['op'];
            if (($field['binary'] || $field['type']==='json') && !str_starts_with($op,'IS ')) throw new RuntimeException('Choose a comparable column.',400);
            $args = [];
            foreach ($part['values'] as $literal) {
                [$value,$scale] = $literal;
                if (isset($literal[2])) {
                    $value = $this->params[$literal[2]] ?? null;
                    if (!is_string($value) && !is_int($value) && !is_float($value)) throw new RuntimeException('Enter a value for :' . $literal[2],400);
                }
                $this->values[] = (string)$value;
                $args[] = match (true) {
                    $scale!==null && $this->main->driver==='mysql' => "CAST(? AS DECIMAL(65,$scale))",
                    $this->main->driver==='sqlite' && ($scale!==null || $field['type']==='numeric') => 'CAST(? AS NUMERIC)',
                    default => '?',
                };
            }
            if ($part['rightField']) $args[] = $this->field($sources,$part['rightField'],true)[0];
            if ($part['sub']) {
                [$sql,$cols] = $this->block($part['sub']);
                if (count($cols)!==1) throw new RuntimeException('Select one column inside IN.',400);
                $args[] = $sql;
            }
            $right = str_ends_with($op,'IN') ? '(' . implode(',',$args) . ')' : implode(' AND ',$args);
            $out[] = "$id $op $right";
        }
        return implode(' ',$out);
    }
}
