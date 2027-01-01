<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Http\JsonBudget;
use PDO;
use RuntimeException;

/** Logical table transfers. The caller owns one transaction spanning all selected tables. */
final class DataTransfer
{
    public const RECORD = 4194304;
    public const ROWS = 2000000;
    public const DATA_ROWS = 20000000;
    public const TABLES = 128;
    public const FORMAT = 'fileMagician-data-v1';

    public static function decodeRecord(string $line, bool $associative): mixed
    {
        JsonBudget::check($line, 50000);
        return json_decode($line, $associative, $associative ? 12 : 10, JSON_BIGINT_AS_STRING);
    }

    private static function validateFormat(array $input, array $formats): string
    {
        $format = $input['format'] ?? null;
        if (!in_array($format,$formats,true) || !in_array($input['separator'] ?? ',', [',',";","\t"],true)) {
            throw new RuntimeException('Choose a supported file format and separator.',400);
        }
        return $format;
    }

    public static function run(PDO $pdo, string $driver, callable $lookup, string $operation, array $input,string $schema): array
    {
        $format = self::validateFormat($input, ['csv','jsonl','fmbackup']);
        if (function_exists('set_time_limit')) set_time_limit(DatabaseAdapter::SQL_TIMEOUT);
        if ($driver==='pgsql') {
            $pdo->exec("SET LOCAL TIME ZONE 'UTC'; SET LOCAL DateStyle='ISO, YMD'; SET LOCAL IntervalStyle='iso_8601'; SET LOCAL row_security=off");
        }
        if ($driver==='mysql') $pdo->exec("SET SESSION time_zone='+00:00'");
        if ($operation==='exportData' && ($input['manifest'] ?? null)===true) {
            return ServerRecovery::manifest($pdo,$driver,$schema,$lookup);
        }
        if ($operation==='exportData') return self::export($pdo,$driver,$lookup,$input);
        if ($format==='fmbackup' && !empty($input['fresh'])) {
            return RecoveryPlan::restore($pdo,$driver,$schema,$lookup,$input,$operation==='applyData');
        }
        return TransferReader::read($pdo,$driver,$lookup,$input,$operation==='applyData');
    }

    public static function shape(TableData $data): array
    {
        $shape = [];
        foreach ($data->columns as $column) {
            if (!$column['generated']) $shape[] = [$column['name'],$column['label'],$column['nullable'],$column['auto'],array_search($column['name'],$data->primary,true)];
        }
        return $shape;
    }

    private static function writer($file,string $format,array $input,$digest=null): \Closure
    {
        return static function (array $value) use ($file,$format,$input,$digest) {
            if ($format==='csv') {
                $row = [];
                foreach ($value as $cell) {
                    if (is_array($cell)) throw new RuntimeException('Use JSON Lines or backup for binary data.',400);
                    $text = $cell===null ? '\N' : (string)$cell;
                    if (preg_match('/^(?:[\t\r\n]|\s*[=+\-@＝＋－＠])/u',$text) && !preg_match('/^-\d+(\.\d+)?$/D',$text)) $text = "'" . $text;
                    $row[] = '"' . str_replace('"','""',$text) . '"';
                }
                $line = implode($input['separator'] ?? ',',$row) . "\r\n";
            } else {
                $encoded = json_encode($format==='jsonl' ? (object)$value : $value,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
                if ($encoded===false) throw new RuntimeException('Cannot export a value without losing precision or encoding.',400);
                $line = $encoded . "\n";
            }
            $limit = $format==='fmbackup' ? TransferFiles::LIMIT : TransferFiles::DATA_LIMIT;
            if (strlen($line)>self::RECORD || ftell($file)+strlen($line)>$limit) {
                throw new RuntimeException('Exceeded the file limit or 4 MiB per record.',413);
            }
            if ($format==='fmbackup') hash_update($digest,$line);
            if (fwrite($file,$line)!==strlen($line)) throw new RuntimeException('Insufficient space for this export.',507);
        };
    }

    public static function query(PDO $pdo,string $sql,array $fields,array $values,array $input,string $marker,$signal): array
    {
        $format = self::validateFormat($input, ['csv','jsonl']);
        $write = self::writer($input['stream'],$format,$input);
        $names = array_map('strval',array_keys($fields));
        $columns = [];
        foreach (array_values($fields) as $i=>$column) $columns["fm_$i"] = $column;
        $data = new TableData($pdo->getAttribute(PDO::ATTR_DRIVER_NAME),"($sql) AS fm_export",$columns,[],false,false);
        if ($format==='csv') $write($names);
        $count = 0;
        $deadline = microtime(true)+$input['budget'];
        foreach (self::rows($pdo,$data,array_keys($columns),'[]',$values,$marker) as $row) {
            if (($count%64)===0 && (microtime(true)>$deadline || connection_aborted() || ($signal && fstat($signal)['size']))) {
                throw new RuntimeException('Export cancelled or timed out. No partial download was published.',409);
            }
            if (++$count>self::DATA_ROWS) throw new RuntimeException('Narrow the query to twenty million rows or fewer.',413);
            $write($format==='jsonl' ? array_combine($names,$row) : $row);
        }
        return compact('format','count');
    }

    private static function export(PDO $pdo, string $driver, callable $lookup, array $input): array
    {
        $file = $input['stream'];
        $format = $input['format'];
        $backup = $format==='fmbackup';
        $encoded = $input['tables'] ?? '';
        $tables = is_string($encoded) && strlen($encoded)<=65536 ? json_decode($encoded,true,4) : null;
        if (!$tables || !is_array($tables) || !array_is_list($tables) || count($tables)>($backup ? self::TABLES : 1)) {
            throw new RuntimeException('Choose one export table or up to 128 backup tables.',400);
        }
        $catalog = [];
        foreach ($tables as $table) {
            if (!DatabaseConnections::validIdentifier($table) || isset($catalog[$table])) throw new RuntimeException('Choose distinct base tables.',400);
            [$data,$structure] = $lookup($table);
            if ($backup && !$data->batchEditable) throw new RuntimeException('Backups require transactional tables.',400);
            $catalog[$table] = [$data,$structure];
        }
        $ordered = [];
        $visit = static function ($table) use (&$visit,&$ordered,$catalog): void {
            if (array_key_exists($table,$ordered)) {
                if ($ordered[$table]===false) throw new RuntimeException('Cyclic foreign keys need a native backup tool.',400);
                return;
            }
            $ordered[$table] = false;
            $structure = $catalog[$table][1];
            foreach ($structure['foreignKeys'] as $fk) {
                if ($fk['schema']===$structure['schema'] && isset($catalog[$fk['table']]) && $fk['table']!==$table) $visit($fk['table']);
            }
            unset($ordered[$table]);
            $ordered[$table] = true;
        };
        foreach ($tables as $table) $visit($table);
        $digest = hash_init('sha256');
        $write = self::writer($file,$format,$input,$digest);
        if ($backup) $collations = new PortableCollations($pdo,$driver);
        if ($backup) $write(['format'=>self::FORMAT,'driver'=>$driver,'created'=>gmdate('c')]);
        $count = 0;
        $summary = $warnings = [];
        foreach ($ordered as $table=>$_) {
            [$data,$structure] = $catalog[$table];
            $shape = self::shape($data);
            $names = array_column($shape,0);
            if (!$names) throw new RuntimeException('No transferable columns.',400);
            if ($backup) {
                $model = RecoveryPlan::describe($pdo,$data,$structure);
                $model['collations'] = $collations->capture($structure);
                try { $collations->resolve((string)$table,$model,$structure['ddl']); }
                catch (RuntimeException $error) { $model['issues'][] = $error->getMessage(); }
                if ($model['issues']) $warnings[] = $table.' · '.implode(', ',array_unique($model['issues']));
                $write(['table'=>(string)$table,'columns'=>$shape,'ddl'=>$structure['ddl'],'model'=>$model]);
            }
            if ($format==='csv') $write($names);
            $before = $count;
            foreach (self::rows($pdo,$data,$names,$backup?'[]':($input['filters'] ?? '[]')) as $row) {
                if (++$count>($backup?self::ROWS:self::DATA_ROWS)) throw new RuntimeException('The row limit is two million per backup or twenty million per data file.',413);
                $write($format==='jsonl' ? array_combine($names,$row) : $row);
            }
            $summary[] = ['table'=>(string)$table,'rows'=>$count-$before];
        }
        if ($backup) $write(['sha256'=>hash_final(hash_copy($digest)),'count'=>$count]);
        return compact('summary','count','format','warnings');
    }

    public static function rows(PDO $pdo, TableData $data, array $names,mixed $filters='[]',array $bindings=[],string $marker=''): \Generator
    {
        $pg = $data->driver==='pgsql';
        $sqlite = $data->driver==='sqlite';
        $select = $lengths = [];
        foreach ($names as $name) {
            $column = $data->columns[$name];
            $id = $data->quote($name);
            $bytes = $data->bytes($id,$column['binary']);
            $lengths[] = "COALESCE($bytes,0)";
            $expression = $pg ? ($column['binary'] ? "encode($id,'base64')" : "$id::text") : $id;
            $select[] = "CASE WHEN $bytes <= " . self::RECORD . " THEN $expression END";
            if ($sqlite) $select[] = "typeof($id)";
        }
        $select[] = implode('+',$lengths);
        $sql = 'SELECT ' . implode(',',$select) . ' FROM ' . $data->qualified;
        [$where,$params] = $data->exportFilters($filters);
        $params = [...$bindings,...$params];
        if ($where) $sql .= ' WHERE '.implode(' AND ',$where);
        if ($data->primary) $sql .= ' ORDER BY ' . implode(',',array_map($data->orderColumn(...),$data->primary));
        if ($pg) $pdo->prepare($marker.'DECLARE fm_transfer NO SCROLL CURSOR FOR ' . $sql)->execute($params);
        if ($sqlite) $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES,false);
        if ($data->driver==='mysql') $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY,false);
        do {
            $query = $pdo->prepare($marker.($pg ? 'FETCH FORWARD 8 FROM fm_transfer' : $sql));
            $query->execute($pg?[]:$params);
            $fetched = 0;
            while (($values = $query->fetch(PDO::FETCH_NUM))!==false) {
                if ((int)array_pop($values)>self::RECORD) throw new RuntimeException('A row exceeds 4 MiB. Use a native backup for this table.',413);
                $row = [];
                $pos = 0;
                foreach ($names as $name) {
                    $value = $values[$pos++];
                    $blob = $sqlite ? $values[$pos++]==='blob' : $data->columns[$name]['binary'];
                    if ($value!==null && $blob) $value = ['base64'=>$pg ? str_replace("\n",'',$value) : base64_encode($value)];
                    $row[] = $value;
                }
                ++$fetched;
                yield $row;
            }
            $query->closeCursor();
        } while ($pg && $fetched===8);
        if ($pg) $pdo->exec('CLOSE fm_transfer');
        if ($data->driver==='mysql') $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY,true);
    }
}
