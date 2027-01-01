<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Repositories;

use FileMagician\Core\Storage\State;
use FileMagician\Modules\Database\Services\DatabaseConnections;
use RuntimeException;

final class ReportHistory
{
    private static function prune(array $items,int $days): array
    {
        $since = time()-86400*$days;
        return array_slice(array_values(array_filter($items,static fn($item)=>$item['at']>=$since)),0,5000);
    }

    public static function record(string $id,array $profile,string $operation,int $start,int $status,array $metrics,?string $fingerprint=null): void
    {
        $file = 'database-history-'.QueryLibrary::scope($id,$profile);
        $row = ['at'=>time(),'kind'=>$operation,'ms'=>round((hrtime(true)-$start)/1e6,1),'status'=>$status,'metrics'=>$metrics];
        if ($fingerprint!==null) $row['fingerprint'] = $fingerprint;
        DatabaseVault::change($file,static function ($rows) use ($row,$profile) {
            $samples = self::prune([$row,...$rows],$profile['historyDays']);
            // Leave room for authentication overhead even with wide activity samples.
            while (strlen(json_encode($samples,JSON_THROW_ON_ERROR))>2000000) {
                $samples = array_slice($samples,0,(int)(count($samples)*0.95));
            }
            return $samples;
        });
    }

    public static function history(string $id,array $profile,string $op,array $input=[]): array
    {
        if (empty($profile['historyDays'])) throw new RuntimeException('History is disabled.',403);
        $offset = filter_var($input['offset'] ?? 0,FILTER_VALIDATE_INT);
        $kind = $input['kind'] ?? '';
        if ($offset===false || $offset<0 || $offset>=5000 || !in_array($kind,['','activity','query'],true)) {
            throw new RuntimeException('Choose a valid history page.',400);
        }
        $file = 'database-history-'.QueryLibrary::scope($id,$profile);
        if ($op==='clearHistory') DatabaseVault::change($file,static fn()=>[]);
        $settings = 'database-alerts-'.QueryLibrary::scope($id,$profile);
        if ($op==='saveAlerts') {
            $rules = [];
            foreach (['slowMs'=>1800000,'slowCount'=>5000,'errorCount'=>5000,'minutes'=>1440] as $key=>$max) {
                $value = filter_var($input[$key] ?? null,FILTER_VALIDATE_INT);
                if ($value===false || $value>$max || $value<(str_ends_with($key,'Count')?0:1)) {
                    throw new RuntimeException("Invalid alert setting for $key.",400);
                }
                $rules[$key] = $value;
            }
            DatabaseVault::change($settings,static fn()=>$rules);
        }
        $rules = DatabaseVault::readAll($settings)+['slowMs'=>1000,'slowCount'=>0,'errorCount'=>0,'minutes'=>15];
        $items = self::prune(DatabaseVault::readAll($file),$profile['historyDays']);
        $since = time()-60*$rules['minutes'];
        $slow = $errors = 0;
        $groups = $alerts = [];
        foreach ($items as $item) {
            if ($item['kind']!=='query') continue;
            $late = $item['ms']>=$rules['slowMs'];
            if ($item['at']>=$since) {
                if ($late) ++$slow;
                if ($item['status']!==200) ++$errors;
            }
            if (isset($item['fingerprint'])) $groups[$item['fingerprint']][] = $item['ms'];
        }
        if ($rules['slowCount'] && $slow>=$rules['slowCount']) $alerts[] = "$slow slow reads";
        if ($rules['errorCount'] && $errors>=$rules['errorCount']) $alerts[] = "$errors failed reads";
        $queries = [];
        foreach ($groups as $fingerprint=>$times) {
            $max = max($times);
            if ($max<$rules['slowMs']) continue;
            sort($times,SORT_NUMERIC);
            $calls = count($times);
            $queries[] = ['fingerprint'=>$fingerprint,'calls'=>$calls,'slow'=>count(array_filter($times,static fn($ms)=>$ms>=$rules['slowMs'])),
                'mean_ms'=>round(array_sum($times)/$calls,1),'p95_ms'=>$times[(int)ceil(.95*$calls)-1],'max_ms'=>$max];
        }
        usort($queries,static fn($a,$b)=>$b['slow']<=>$a['slow'] ?: $b['max_ms']<=>$a['max_ms']);
        if ($kind!=='') $items = array_values(array_filter($items,static fn($row)=>$row['kind']===$kind));
        return compact('rules','alerts')+['queries'=>array_slice($queries,0,50),'total'=>count($items),'items'=>array_slice($items,$offset,100)];
    }

    public static function runs(string $scope): array
    {
        return DatabaseVault::readAll('database-reports-'.$scope);
    }

    public static function worker(): never
    {
        if (PHP_SAPI!=='cli') exit(1);
        try {
            if (!getenv('FM_STATE') || !getenv('FM_ROOT') || !getenv('FM_DATABASES')) throw new RuntimeException();
            $count = 0;
            foreach (DatabaseConnections::profiles() as $id=>$profile) {
                if (!empty($profile['reports'])) $count += self::tick($id,$profile);
            }
            echo "Scheduled reports processed: $count\n";
        } catch (\Throwable) {
            fwrite(STDERR,"Check FM_ROOT, FM_STATE, FM_DATABASES and private storage permissions.\n");
            exit(1);
        }
        exit;
    }

    /** Invoked only by the CLI worker. Execute the same bounded SELECT as the dashboard. */
    public static function tick(string $id,#[\SensitiveParameter] array $profile): int
    {
        if (PHP_SAPI!=='cli' || empty($profile['reports'])) throw new RuntimeException('Scheduling disabled.',403);
        $scope = QueryLibrary::scope($id,$profile);
        $lock = State::lock('database-worker-'.$scope.'.lock');
        try {
            $entries = QueryLibrary::dispatch($id,$profile,'library',[])['entries'];
            $runs = [];
            $completed = 0;
            foreach ($entries as $entry) {
                if (empty($entry['minutes'])) continue;
                $key = $entry['revision'];
                $last = $entry['lastRun'] ?? null;
                if ($last && $last['at']+$entry['minutes']*60>time()) {
                    $runs[$key] = $last;
                    continue;
                }
                $args = ['sql'=>$entry['sql'],'seconds'=>'30','scope'=>$scope,
                    'parameters'=>json_encode($entry['scheduleParameters'] ?? [],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)];
                if ($entry['chart']!=='table') {
                    $args += ['calculation'=>$entry['aggregate'],'group'=>$entry['group'],'measure'=>$entry['measure'],
                        'sort'=>$entry['sort']==='original'?'name':$entry['sort']];
                }
                try {
                    $result = DatabaseConnections::browse($profile,'query',$args);
                    $preview = ['columns'=>array_column($result['columns'],'name'),'rows'=>array_slice($result['rows'],0,25),
                        'more'=>$result['hasMore'] || count($result['rows'])>25,'preview'=>$result['previewOnly']];
                    if (strlen(json_encode($preview,JSON_THROW_ON_ERROR))>65536) throw new RuntimeException('Preview too large.');
                    $runs[$key] = ['at'=>time(),'ok'=>true]+$preview;
                } catch (\Throwable) {
                    $runs[$key] = ['at'=>time(),'ok'=>false];
                }
                ++$completed;
            }
            DatabaseVault::change('database-reports-'.$scope,static fn()=>$runs);
            return $completed;
        } finally { fclose($lock); }
    }
}
