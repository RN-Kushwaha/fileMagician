<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** MariaDB SYSTEM_TIME periods. Transaction identifiers stay decimal strings throughout. */
final class TemporalHistory
{
    public static function period(string $ddl,array $columns): array
    {
        if (preg_match('/^\s*PERIOD FOR SYSTEM_TIME\s*\(`((?:[^`]|\x60\x60)+)`,\s*`((?:[^`]|\x60\x60)+)`\)/mi',$ddl,$m)) {
            $start = str_replace('``','`',$m[1]);
            $end = str_replace('``','`',$m[2]);
            $type = $columns[$start]['type'] ?? null;
            if (in_array($type,['timestamp','bigint'],true) && ($columns[$end]['type'] ?? null)===$type) {
                return [$start,$end,$type==='bigint'];
            }
        } elseif (!preg_match('/\bAS ROW (?:START|END)\b/i',$ddl) && !isset($columns['row_start']) && !isset($columns['row_end'])) {
            return ['row_start','row_end',false];
        }
        throw new RuntimeException('Cannot identify this system-time period safely.',409);
    }

    public static function sample(PDO $db,string $source,array $input,int $page): array
    {
        $db->exec("SET SESSION time_zone='+00:00'");
        $ddl = $db->query("SHOW CREATE TABLE $source")->fetchColumn(1);
        $columns = [];
        foreach ($db->query("SHOW FULL COLUMNS FROM $source") as $column) {
            [$name,$label,$type,,$binary] = MySqlBrowser::columnMetadata($column);
            $columns[$name] = compact('name','label','type','binary')+['text'=>true,'nullable'=>true,
                'key'=>$column['Key'],'generated'=>true,'auto'=>false];
        }
        [$start,$end,$transaction] = self::period($ddl,$columns);
        $mode = $input['historyMode'] ?? 'timestamp';
        $at = $input['asOf'] ?? '';
        $stats = [];
        $retentionSql = null;
        if ($mode==='all') {
            $clause = 'ALL';
            foreach ([$start,$end] as $name) $columns[$name] ??= ['name'=>$name,'type'=>'timestamp','label'=>'timestamp(6)',
                'binary'=>false,'text'=>true,'nullable'=>false,'key'=>'','generated'=>true,'auto'=>false];
        } else {
            if ($mode==='transaction' && $transaction) {
                if (!is_string($at) || !preg_match('/^[1-9][0-9]{0,19}$/D',$at)
                    || (strlen($at)===20 && strcmp($at,'18446744073709551614')>0)) throw new RuntimeException('Enter a positive transaction ID.',400);
                $bound = "TRANSACTION $at";
                $cutoff = $at;
            } elseif ($mode==='timestamp' && !$transaction) {
                if (!is_string($at) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/D',$at)
                    || (\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',$at,new \DateTimeZone('UTC')) ?: null)?->format('Y-m-d\TH:i:s')!==$at) {
                    throw new RuntimeException('Enter a valid UTC date and time.',400);
                }
                $cutoff = $db->quote(str_replace('T',' ',$at));
                $bound = 'TIMESTAMP '.$cutoff;
            } else throw new RuntimeException($transaction?'Choose a transaction ID or all versions.':'Choose a timestamp or all versions.',400);
            $clause = "AS OF $bound";
            if (($input['retention'] ?? '')==='1') {
                $first = MySqlBrowser::quote($start);
                $last = MySqlBrowser::quote($end);
                $stats = $db->query("SELECT COUNT(*) AS versions, COALESCE(SUM($last < $cutoff),0) AS older_versions,
                    MIN($first) AS oldest_start FROM $source FOR SYSTEM_TIME ALL")->fetchAll(PDO::FETCH_ASSOC);
                if ($transaction || $db->query("SELECT $cutoff < UTC_TIMESTAMP(6)")->fetchColumn()) {
                    $retentionSql = ($transaction?'':"SET SESSION time_zone='+00:00';\n")."DELETE HISTORY FROM $source BEFORE SYSTEM_TIME $bound;";
                }
            }
        }
        $keys = array_column(array_filter($columns,static fn($c)=>$c['key']==='PRI'),'name');
        if ($mode==='all') $keys = array_unique([...$keys,$start,$end]);
        $data = new TableData('mysql',"$source FOR SYSTEM_TIME $clause",$columns,$keys,false,false);
        return $data->rows($db,compact('page')) + compact('stats','retentionSql','start','end','transaction');
    }
}
