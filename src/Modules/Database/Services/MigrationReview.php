<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;

/** Catalog-derived checkpoints for a single migration. Never execute dependent DDL automatically. */
final class MigrationReview
{
    public static function steps(PDO $pdo,string $driver,array $structure,?string $column): array
    {
        $table = $structure['table'];
        $schema = $structure['schema'];
        $args = [$schema,$table];
        $incoming = match ($driver) {
            'sqlite'=>"SELECT t.name,f.\"from\" FROM pragma_table_list t JOIN pragma_foreign_key_list(t.name,'main') f
                WHERE t.schema=? AND t.type='table' AND t.name NOT GLOB 'sqlite_*' AND f.\"table\"=? COLLATE NOCASE",
            'mysql'=>"SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
                WHERE BINARY TABLE_SCHEMA=BINARY ? AND BINARY REFERENCED_TABLE_NAME=BINARY ? AND REFERENCED_TABLE_SCHEMA=TABLE_SCHEMA",
            'pgsql'=>"SELECT child.relname,k.conname FROM pg_constraint k JOIN pg_class parent ON parent.oid=k.confrelid
                JOIN pg_namespace n ON n.oid=parent.relnamespace JOIN pg_class child ON child.oid=k.conrelid
                WHERE n.nspname=? AND parent.relname=? AND child.relnamespace=n.oid AND has_table_privilege(child.oid,'SELECT')",
        };
        $views = match ($driver) {
            'sqlite'=>"SELECT name,type FROM main.sqlite_schema WHERE type IN ('trigger','view') AND instr(lower(sql),lower(?))>0",
            'mysql'=>"SELECT TABLE_NAME,'view' FROM information_schema.VIEWS WHERE BINARY TABLE_SCHEMA=BINARY ? AND LOCATE(LOWER(?),LOWER(VIEW_DEFINITION))>0
                UNION ALL SELECT TRIGGER_NAME,'trigger' FROM information_schema.TRIGGERS WHERE BINARY TRIGGER_SCHEMA=BINARY ? AND BINARY EVENT_OBJECT_TABLE=BINARY ?",
            'pgsql'=>"SELECT DISTINCT v.relname,'view' FROM pg_depend d JOIN pg_rewrite r ON d.classid='pg_rewrite'::regclass AND r.oid=d.objid
                JOIN pg_class v ON v.oid=r.ev_class JOIN pg_class t ON d.refclassid='pg_class'::regclass AND t.oid=d.refobjid
                JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname=? AND t.relname=? AND v.relnamespace=n.oid
                AND v.relkind IN ('m','v') AND has_table_privilege(v.oid,'SELECT')
                UNION ALL SELECT g.tgname,'trigger' FROM pg_trigger g JOIN pg_class t ON t.oid=g.tgrelid
                JOIN pg_namespace n ON n.oid=t.relnamespace WHERE n.nspname=? AND t.relname=? AND NOT g.tgisinternal",
        };
        $before = $after = [];
        foreach ([[$incoming,$args],[$views,$driver==='sqlite'?[$table]:[...$args,...$args]]] as $i=>[$sql,$bindings]) {
            $query = $pdo->prepare($sql.' ORDER BY 1,2 LIMIT 101');
            $query->execute($bindings);
            $rows = $query->fetchAll(PDO::FETCH_NUM);
            if (count($rows)>100) $before[] = 'More than 100 dependencies. Complete the inventory in the native catalog.';
            foreach (array_slice($rows,0,100) as [$name,$detail]) {
                $item = $i===0 ? "incoming reference $name · $detail" : "$detail $name";
                $before[] = "Review $item";
                $after[] = "Validate $item";
            }
        }
        foreach ($structure['foreignKeys'] as $key) {
            if ($column===null || in_array($column,array_column($key['columns'],0),true)) {
                $before[] = 'Check referenced key types on '.$key['table'].' · '.$key['name'];
                $after[] = 'Verify reference '.$key['name'];
            }
        }
        foreach ($structure['indexes'] as $index) {
            if ($column===null || !($index['simple'] ?? true) || in_array($column,array_column($index['columns'],'name'),true)) {
                $after[] = 'Verify index '.$index['name'];
            }
        }
        return ['before'=>$before,'after'=>array_reverse($after)];
    }

    public static function conversion(PDO $pdo,string $driver,string $source,string $field,string $type,bool $nullable): string
    {
        $length = $driver==='sqlite' ? 'length' : 'char_length';
        if ($driver==='pgsql') $field = "CAST($field AS text)";
        $sql = "SELECT COUNT(*),COUNT(v),MAX($length(v)) FROM (SELECT $field AS v FROM $source LIMIT 10000) fm_sample";
        [$count,$present,$max] = $pdo->query($sql)->fetch(PDO::FETCH_NUM);
        $nulls = $count-$present;
        $note = "Sample of $count rows · $nulls NULLs";
        if (!$nullable && $nulls) $note .= ' · NOT NULL conflict';
        if (preg_match('/^(?:varchar|char|character(?: varying)?)\((\d+)\)$/iD',$type,$match)) {
            $note .= ' · Longest value '.(int)$max.' characters';
            if ($max>$match[1]) $note .= ' · Truncation risk';
        }
        return $note.'. Check all rows before migration.';
    }
}
