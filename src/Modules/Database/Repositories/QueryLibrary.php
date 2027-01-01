<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Repositories;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\State;
use FileMagician\Modules\Database\Services\DatabaseConnections;
use FileMagician\Modules\Database\Services\SelectQuery;
use RuntimeException;

final class QueryLibrary
{
    private const FILE = 'database-queries';

    public static function scope(string $id, #[\SensitiveParameter] array $profile): string
    {
        return hash('sha256',serialize([Projects::id(),realpath(State::workspace()),$id,
            array_intersect_key($profile,array_flip(['driver','schema','namespace','host','port','user','path']))]));
    }

    public static function dispatch(string $id, #[\SensitiveParameter] array $profile, string $operation, array $input): array
    {
        $scope = self::scope($id,$profile);
        if ($operation==='library') {
            $entries = DatabaseVault::readAll(self::FILE);
            $items = array_values($entries[$scope] ?? []);
            if (!empty($profile['reports'])) {
                $runs = ReportHistory::runs($scope);
                foreach ($items as $i=>$item) {
                    if (!empty($item['minutes']) && isset($runs[$item['revision']])) $items[$i]['lastRun'] = $runs[$item['revision']];
                }
            }
            return ['entries'=>$items];
        }
        $key = $input['id'] ?? '';
        if (!is_string($key) || ($key!=='' && !preg_match('/^[a-f0-9]{32}$/D',$key))) throw new RuntimeException('Invalid saved query.',400);
        $delete = $operation==='deleteQuery';
        $entry = null;
        if (!$delete) {
            $name = $input['name'] ?? '';
            $sql = $input['sql'] ?? '';
            $dashboard = $input['dashboard'] ?? '';
            if (!DatabaseConnections::validIdentifier($name) || trim($name)==='' || strlen($name)>100
                || !is_string($sql) || trim($sql)==='' || strlen($sql)>8192 || !preg_match('//u',$sql) || str_contains($sql,"\0")
                || !is_string($dashboard) || strlen($dashboard)>80 || ($dashboard!=='' && !DatabaseConnections::validIdentifier($dashboard))) {
                throw new RuntimeException('Enter a query name, up to 8 KiB of SQL and a valid dashboard name.',400);
            }
            $dashboard = trim($dashboard);
            if ($dashboard!=='') $statement = SelectQuery::parse($sql,false,$profile['driver'] ?? 'mysql');
            $chart = $input['chart'] ?? 'bar';
            $sort = $input['sort'] ?? 'original';
            $group = $input['group'] ?? '';
            $measure = $input['measure'] ?? '';
            $aggregate = $input['aggregate'] ?? 'count';
            if (!in_array($chart,['bar','line','table'],true) || !in_array($aggregate,['count','sum','avg','min','max'],true)
                || !in_array($sort,['original','desc','asc','name'],true)
                || ($group!=='' && !DatabaseConnections::validIdentifier($group))
                || ($measure!=='' && !DatabaseConnections::validIdentifier($measure))) {
                throw new RuntimeException('Invalid chart options.',400);
            }
            $minutes = $input['minutes'] ?? '0';
            if ($minutes!=='0') {
                if (empty($profile['reports'])) throw new RuntimeException('Scheduling is disabled for this workspace.',403);
                if (!in_array($minutes,['15','60','360','1440'],true) || $dashboard===''
                    || ($chart!=='table' && !$group)) throw new RuntimeException('Schedule a dashboard SELECT. Charts need a group column.',400);
                $raw = $input['scheduleParameters'] ?? '{}';
                $values = is_string($raw) && strlen($raw)<=16384 ? json_decode($raw,true,3,JSON_BIGINT_AS_STRING) : null;
                if (!is_array($values) || count($values)>128 || count($values)!==count($statement['parameters'])) {
                    throw new RuntimeException('Supply exactly the named parameters for this scheduled query.',400);
                }
                foreach ($statement['parameters'] as $parameter) {
                    $value = $values[$parameter] ?? null;
                    if (!is_string($value) && !is_int($value) && !(is_float($value) && is_finite($value))) {
                        throw new RuntimeException('Enter a schedule value for :'.$parameter,400);
                    }
                }
            }
            $entry = compact('name','sql','dashboard','chart','sort','group','measure','aggregate') +
                ['id'=>$key ?: bin2hex(random_bytes(16)),'revision'=>bin2hex(random_bytes(16)),'updated'=>time()];
            if ($minutes!=='0') {
                $entry['minutes'] = (int)$minutes;
                if ($values) $entry['scheduleParameters'] = $values;
            }
        }
        DatabaseVault::change(self::FILE,static function ($all) use ($scope,$key,$delete,$input,$entry) {
            $items = $all[$scope] ?? [];
            if (($delete || $key!=='') && (!isset($items[$key]) || ($input['revision'] ?? '')!==$items[$key]['revision'])) {
                throw new RuntimeException('This query changed. Reload the library and try again.',409);
            }
            if ($delete) unset($items[$key]);
            else $items[$entry['id']] = $entry;
            if (count(array_column($items,'minutes'))>8) throw new RuntimeException('Schedule up to eight reports per connection.',413);
            if (count($items)>100) throw new RuntimeException('Save up to 100 queries per connection.',413);
            $all[$scope] = $items;
            if (!$items) unset($all[$scope]);
            return $all;
        });
        return $delete ? ['deleted'=>true] : compact('entry');
    }
}
