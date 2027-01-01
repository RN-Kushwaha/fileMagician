<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class SpecialistTools
{
    public static function catalog(string $driver,string $schema,callable $fetch): array
    {
        $geometry = $history = $routines = [];
        if ($driver==='mysql') {
            $geometry = $fetch("SELECT c.TABLE_NAME AS relation,c.COLUMN_NAME AS field FROM information_schema.COLUMNS c
                JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
                WHERE BINARY c.TABLE_SCHEMA=BINARY ? AND t.TABLE_TYPE='BASE TABLE' AND c.DATA_TYPE IN
                ('geometry','point','linestring','polygon','multipoint','multilinestring','multipolygon','geometrycollection')
                ORDER BY 1,2 LIMIT 200",[$schema]);
            $history = array_column($fetch("SELECT TABLE_NAME AS relation FROM information_schema.TABLES
                WHERE BINARY TABLE_SCHEMA=BINARY ? AND TABLE_TYPE='SYSTEM VERSIONED' ORDER BY 1 LIMIT 200",[$schema]),'relation');
        } elseif ($driver==='pgsql') {
            $geometry = $fetch("SELECT c.relname AS relation,a.attname AS field,x.nspname AS extension_schema FROM pg_class c
                JOIN pg_namespace n ON n.oid=c.relnamespace JOIN pg_attribute a ON a.attrelid=c.oid
                JOIN pg_type t ON t.oid=a.atttypid JOIN pg_extension e ON e.extnamespace=t.typnamespace AND e.extname='postgis'
                JOIN pg_namespace x ON x.oid=e.extnamespace WHERE n.nspname=? AND c.relkind IN ('r','p')
                AND a.attnum>0 AND NOT a.attisdropped AND t.typname IN ('geometry','geography') AND has_table_privilege(c.oid,'SELECT')
                ORDER BY 1,2 LIMIT 200",[$schema]);
            $routines = $fetch("SELECT p.proname AS routine,pg_get_function_identity_arguments(p.oid) AS arguments,
                l.lanname AS language,pg_get_userbyid(p.proowner) AS owner,CASE WHEN p.prosecdef THEN 'Definer' ELSE 'Invoker' END AS security,
                s.calls,s.total_time AS total_ms,s.self_time AS self_ms FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
                JOIN pg_language l ON l.oid=p.prolang LEFT JOIN pg_stat_user_functions s ON s.funcid=p.oid
                WHERE n.nspname=? AND p.prokind IN ('f','p') AND has_function_privilege(p.oid,'EXECUTE') ORDER BY 1,2 LIMIT 200",[$schema]);
        }
        return compact('geometry','history','routines');
    }

    public static function sample(PDO $pdo,string $driver,string $schema,array $input,array $catalog,callable $fetch,callable $q): array
    {
        $name = $input['table'] ?? '';
        $page = filter_var($input['page'] ?? 1,FILTER_VALIDATE_INT);
        if (!DatabaseConnections::validIdentifier($name) || !$page || $page<1 || $page>4000) throw new RuntimeException('Select a table and valid page.',400);
        $source = $q($schema).'.'.$q($name);
        $offset = ($page-1)*25;
        if (isset($input['asOf']) && in_array($name,$catalog['history'],true)) {
            return TemporalHistory::sample($pdo,$source,$input,$page);
        }
        foreach ($catalog['geometry'] as $item) {
            if ($item['relation']!==$name || $item['field']!==($input['field'] ?? null)) continue;
            $id = $q($item['field']);
            $prefix = $driver==='pgsql' ? $q($item['extension_schema']).'.' : '';
            $geo = $prefix."ST_AsGeoJSON($id)";
            $srid = $prefix."ST_SRID($id)";
            $records = $fetch("SELECT $srid AS srid,CASE WHEN octet_length($geo)<=65536 THEN $geo END AS geo
                FROM $source WHERE $id IS NOT NULL LIMIT 26 OFFSET $offset");
            return ['records'=>array_slice($records,0,25),'hasNext'=>count($records)>25 && $page<4000];
        }
        throw new RuntimeException('Choose an available spatial column or system-versioned table.',400);
    }
}
