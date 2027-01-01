<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Estimates by default. Actual plans require a separate authorized run of the bounded read. */
final class QueryPlan
{
    public static function inspect(PDO $pdo, string $driver, string $sql, array $values, bool $actual=false): array
    {
        $maria = $driver==='mysql' && stripos($pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false;
        $start = hrtime(true);
        $prefix = match ($driver) {
            'pgsql' => $actual ? 'EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) ' : 'EXPLAIN (FORMAT JSON) ',
            'sqlite' => 'EXPLAIN QUERY PLAN ',
            'mysql' => $actual ? ($maria?'ANALYZE ':'EXPLAIN ANALYZE ') : 'EXPLAIN ',
        };
        $query = $pdo->prepare($prefix . $sql);
        $query->execute($values);
        $steps = [];
        if ($actual && $driver==='mysql' && !$maria) {
            $tree = $query->fetchColumn();
            if (!is_string($tree) || strlen($tree)>524288) throw new RuntimeException('Plan too large to display.',413);
            foreach (explode("\n",trim($tree)) as $line) {
                if (count($steps)>=256) throw new RuntimeException('Plan too large to display.',413);
                $steps[] = ['title'=>trim($line),'depth'=>intdiv(strlen($line)-strlen(ltrim($line)),4),
                    'scan'=>stripos($line,'table scan')!==false,'details'=>['Operation'=>trim($line)]];
            }
        } elseif ($driver === 'pgsql') {
            $json = $query->fetchColumn();
            if (!is_string($json) || strlen($json) > 524288) throw new RuntimeException('Plan too large to display.', 413);
            $root = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
            self::postgres($root[0]['Plan'], 0, $steps);
        } else {
            $depths = [];
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                if (count($steps) >= 256) throw new RuntimeException('Plan too large to display.', 413);
                if ($driver === 'sqlite') {
                    $depth = $depths[$row['parent']] ?? 0;
                    $depths[$row['id']] = $depth + 1;
                    $detail = $row['detail'];
                    $scan = str_starts_with($detail, 'SCAN ') && !str_contains($detail, ' USING ');
                    $steps[] = ['title'=>$detail,'depth'=>$depth,'scan'=>$scan,'details'=>$row];
                } else {
                    $access = $row['type'] ?? '';
                    $steps[] = ['title'=>trim($row['table'] . ' · ' . $access),'depth'=>0,
                        'scan'=>$access === 'ALL','index'=>$row['key'],'rows'=>$row['rows'],'details'=>$row];
                }
            }
        }
        if ($actual && $driver==='sqlite') {
            $query = $pdo->prepare($sql);
            $query->execute($values);
            while ($query->fetch(PDO::FETCH_NUM)!==false) { /* Count execution time without recording data. */ }
        }
        $milliseconds = round((hrtime(true)-$start)/1000000,2);
        return compact('driver','steps','actual','milliseconds');
    }

    private static function postgres(array $node, int $depth, array &$steps): void
    {
        if (count($steps) >= 256) throw new RuntimeException('Plan too large to display.', 413);
        $children = $node['Plans'] ?? [];
        unset($node['Plans']);
        $steps[] = ['title'=>trim($node['Node Type'] . ' ' . ($node['Relation Name'] ?? '')),
            'depth'=>$depth,'index'=>$node['Index Name'] ?? null,'rows'=>$node['Plan Rows'] ?? null,
            'cost'=>$node['Total Cost'] ?? null,'scan'=>$node['Node Type'] === 'Seq Scan','details'=>$node];
        foreach ($children as $child) self::postgres($child, $depth + 1, $steps);
    }
}
