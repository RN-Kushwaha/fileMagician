<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Parse the same file again at apply time. Backup DDL is documentation only. */
final class TransferReader
{
    public static function read(PDO $pdo, string $driver, callable $lookup, array $input, bool $apply): array
    {
        $format = $input['format'];
        $backup = $format==='fmbackup';
        $stream = $input['stream'];
        $count = 0;
        $revisions = $samples = $summary = [];
        $writer = null;
        $mapping = is_string($input['mapping']) && strlen($input['mapping'])<=16384 ? json_decode($input['mapping'],true,3) : null;
        $encoding = $input['encoding'];
        $marker = $input['nullMarker'];
        if (!is_array($mapping) || count($mapping)>128 || !is_string($marker) || strlen($marker)>128
            || !in_array($encoding,['UTF-8','Windows-1252','ISO-8859-1'],true)
            || !in_array($input['duplicates'],['skip','reject'],true)) throw new RuntimeException('Invalid import settings.',400);
        $skip = !$backup && $input['duplicates']==='skip';
        $skipped = 0;
        $decisions = '';
        $start = static function ($table, $columns, $shape = null) use (
            $pdo,$lookup,$input,$apply,$backup,$skip,&$revisions,&$summary,&$writer
        ) {
            if (!DatabaseConnections::validIdentifier($table) || isset($revisions[$table]) || count($summary)>=DataTransfer::TABLES) {
                throw new RuntimeException('Invalid or repeated destination table.',400);
            }
            [$data] = $lookup($table);
            if (!$data->batchEditable) throw new RuntimeException('Imports require transactional tables.',400);
            if ($backup && $shape!==DataTransfer::shape($data)) throw new RuntimeException('Restore needs matching columns, types and keys in the destination.',409);
            if ($apply && ($input['expected'][$table] ?? null)!==$data->revision) throw new RuntimeException('Destination changed. Review the file again.',409);
            if ($backup) {
                $lock = $apply && $data->driver==='mysql' ? ' FOR UPDATE' : '';
                if ($pdo->query("SELECT 1 FROM $data->qualified LIMIT 1$lock")->fetchColumn()!==false) {
                    throw new RuntimeException('Restore requires empty destination tables. No existing rows will be replaced.',409);
                }
            }
            $revisions[$table] = $data->revision;
            $writer = new TransferWriter($pdo,$data,$columns,$apply,$skip || (!$backup && !empty($input['precise'])));
            $summary[] = ['table'=>$table,'rows'=>0,'columns'=>$columns];
        };
        $digest = hash_init('sha256');
        $finished = false;
        $header = true;
        $columns = [];
        $lineNo = 0;
        while (($line = fgets($stream,DataTransfer::RECORD+1))!==false) {
            ++$lineNo;
            if ($finished || (strlen($line)>=DataTransfer::RECORD && !str_ends_with($line,"\n"))) self::invalid($lineNo);
            if ($format==='csv') {
                if ($header) $line = preg_replace('/^\xEF\xBB\xBF/','',$line);
                if (trim($line,"\r\n")==='') continue;
                $record = self::csv($stream,$line,$input['separator'],$lineNo,$encoding);
                if ($header) {
                    if (array_diff(array_keys($mapping),$record)) throw new RuntimeException('Mapping includes an unknown source column.',400);
                    $columns = array_map(static fn($name)=>$mapping[$name] ?? $name,$record);
                    $start($input['table'],$columns);
                    $header = false;
                    continue;
                }
                if ($input['nulls']) $record = array_map(static fn($v) => $v===$marker ? null : $v,$record);
            } else {
                $item = DataTransfer::decodeRecord($line, false);
                if ($backup) {
                    if ($header) {
                        if (($item->format ?? '')!==DataTransfer::FORMAT || ($item->driver ?? '')!==$driver) self::invalid($lineNo);
                        $header = false;
                        hash_update($digest,$line);
                        continue;
                    }
                    if (isset($item->sha256)) {
                        if (!$writer || $item->sha256!==hash_final($digest) || ($item->count ?? null)!==$count) {
                            throw new RuntimeException('Backup checksum or row count mismatch.',400);
                        }
                        $finished = true;
                        continue;
                    }
                    hash_update($digest,$line);
                    if (isset($item->table)) {
                        if (!is_array($item->columns ?? null) || !array_is_list($item->columns) || count($item->columns)>128) self::invalid($lineNo);
                        $writer?->finish();
                        $start($item->table,array_column($item->columns,0),$item->columns);
                        continue;
                    }
                    if (!$writer || !is_array($item)) self::invalid($lineNo);
                    $record = $item;
                } else {
                    if (!$item instanceof \stdClass) self::invalid($lineNo);
                    $item = (array)$item;
                    if ($header) {
                        $columns = array_map('strval',array_keys($item));
                        $start($input['table'],$columns);
                        $header = false;
                    }
                    if (count($item)!==count($columns) || array_diff($columns,array_keys($item))) self::invalid($lineNo);
                    $record = array_map(static fn($name) => $item[$name],$columns);
                }
            }
            if (++$count>($backup?DataTransfer::ROWS:DataTransfer::DATA_ROWS)) throw new RuntimeException('The row limit is two million per backup or twenty million per data file.',413);
            if ($skip && $count>10000) throw new RuntimeException('Skip existing keys supports up to 10,000 rows.',413);
            if ($skip) {
                $decision = $writer->exists($record,$count) ? '1' : '0';
                if ($apply && ($input['decisions'][$count-1] ?? null)!==$decision) {
                    throw new RuntimeException("Existing keys changed at row $count. Review the import again.",409);
                }
                if (!$apply) $decisions .= $decision;
                if ($decision==='1') { ++$skipped; continue; }
            }
            $writer->accept($record,$count);
            ++$summary[array_key_last($summary)]['rows'];
            if (!$apply && count($samples)<5 && count($summary)===1) {
                $samples[] = array_map(static function ($value) {
                    if (is_object($value)) return '[Binary]';
                    if ($value===null || is_bool($value)) return $value;
                    preg_match('/^.{0,128}/us',(string)$value,$match);
                    return $match[0];
                },array_slice($record,0,10));
            }
        }
        if (!feof($stream) || !$writer || ($backup && !$finished) || (!$backup && !$count)) throw new RuntimeException('The file is empty or incomplete.',400);
        $writer->finish();
        $count -= $skipped;
        return ($skip && !$apply ? compact('decisions') : []) + compact('summary','count','samples','revisions','skipped') + ['applied'=>$apply];
    }

    private static function csv($stream, string $line, string $separator, int $lineNo,string $encoding): array
    {
        // Bound multiline records and reject malformed quoting instead of silently changing cell values.
        $quotes = substr_count($line,'"');
        while ($quotes%2) {
            $left = DataTransfer::RECORD-strlen($line);
            if ($left<=0 || ($more = fgets($stream,$left+1))===false) self::invalid($lineNo);
            $quotes += substr_count($more,'"');
            $line .= $more;
        }
        if ($encoding!=='UTF-8') {
            if (!function_exists('iconv')) throw new RuntimeException('Enable iconv for legacy encodings.',503);
            $line = @iconv($encoding,'UTF-8',$line);
            if ($line===false || strlen($line)>DataTransfer::RECORD) self::invalid($lineNo);
        }
        if (!preg_match('//u',$line)) self::invalid($lineNo);
        $line = rtrim($line,"\r\n");
        $position = 0;
        $record = [];
        $delimiter = preg_quote($separator,'~');
        $pattern = '~\G(?:"((?:[^"]++|"")*+)"|([^"' . $delimiter . '\r\n]*+))(' . $delimiter . '|$)~D';
        do {
            if (count($record)>=128 || !preg_match($pattern,$line,$match,PREG_UNMATCHED_AS_NULL,$position)) self::invalid($lineNo);
            $record[] = $match[1]===null ? $match[2] : str_replace('""','"',$match[1]);
            $position += strlen($match[0]);
        } while ($match[3]!=='');
        return $record;
    }

    private static function invalid(int $line): never
    {
        throw new RuntimeException("Invalid or oversized record near line $line. Check the file format.",400);
    }
}
