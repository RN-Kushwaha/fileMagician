<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class PostgresObjects
{
    private static function catalog(PDO $pdo, string $schema): array
    {
        $query = $pdo->prepare("SELECT 'trigger' AS kind,t.tgname AS title,t.oid,r.relname AS relation,t.tgfoid AS routine,NULL AS args
            FROM pg_trigger t JOIN pg_class r ON r.oid=t.tgrelid JOIN pg_namespace n ON n.oid=r.relnamespace
            WHERE NOT t.tgisinternal AND n.nspname=? AND has_table_privilege(r.oid,'SELECT')
            UNION ALL
            SELECT 'procedure',p.proname,p.oid,NULL,p.oid,pg_get_function_identity_arguments(p.oid)
            FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname=? AND p.prokind='p' AND has_function_privilege(p.oid,'EXECUTE')
            ORDER BY kind,title,oid LIMIT 10001");
        $query->execute([$schema,$schema]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>10000) throw new RuntimeException('Too many database objects.', 413);
        $counts = array_count_values(array_column($rows,'title'));
        foreach ($rows as &$row) {
            $row['name'] = $row['title'];
            if ($counts[$row['title']] > 1) $row['name'] .= $row['kind'] === 'trigger'
                ? ' on ' . $row['relation'] : '(' . $row['args'] . ')';
        }
        return $rows;
    }

    public static function dispatch(PDO $pdo, string $schema, string $operation, array $input): array
    {
        $catalog = self::catalog($pdo,$schema);
        if ($operation === 'objects') return ['objects'=>array_map(static fn($o) => ['kind'=>$o['kind'],'name'=>$o['name']], $catalog)];
        $kind = $input['kind'] ?? null;
        $name = $input['name'] ?? null;
        $matches = array_values(array_filter($catalog, static fn($item) => $item['kind'] === $kind && $item['name'] === $name));
        if (count($matches) !== 1) throw new RuntimeException('Database object is missing or ambiguous.',404);
        $row = $matches[0];
        $query = $pdo->prepare("SELECT p.prosrc, l.lanname, n.nspname,pg_get_functiondef(p.oid) AS ddl,
            pg_get_userbyid(p.proowner) AS owner, current_user AS actor,p.prosecdef::int AS sec,
            (SELECT count(*) FROM pg_trigger t WHERE t.tgfoid=p.oid) AS uses
            FROM pg_proc p JOIN pg_language l ON l.oid=p.prolang JOIN pg_namespace n ON n.oid=p.pronamespace WHERE p.oid=?");
        $query->execute([$row['routine']]);
        $fn = $query->fetch(PDO::FETCH_ASSOC);
        if (!$fn) throw new RuntimeException('The routine changed. Refresh and retry.', 409);
        $quote = TableData::identifier(...);
        $qualified = $quote($schema) . '.' . $quote($row['title']);
        $body = $fn['prosrc'];
        $current = $fn['ddl'];
        $canApply = $fn['actor'] === $fn['owner'] && $fn['nspname'] === $schema;
        $object = compact('kind','name') + ['definer'=>$fn['owner'],'definition'=>$current,'security_type'=>$fn['sec'] ? 'DEFINER' : 'INVOKER'];
        if ($kind === 'trigger') {
            $trigger = $pdo->prepare('SELECT pg_get_triggerdef(oid,true) FROM pg_trigger WHERE oid=?');
            $trigger->execute([$row['oid']]);
            $object['table_name'] = $row['relation'];
            $object['definition'] = $trigger->fetchColumn() . ";\n" . $current;
            $drop = 'DROP TRIGGER ' . $quote($row['title']) . ' ON ' . $quote($schema) . '.' . $quote($row['relation']);
            $canApply = $canApply && (int)$fn['uses'] === 1;
        } else {
            $params = $pdo->prepare("SELECT CASE p.proargmodes[i] WHEN 'o' THEN 'OUT' WHEN 'b' THEN 'INOUT' WHEN 'v' THEN 'VARIADIC' ELSE 'IN' END AS mode,
                p.proargnames[i] AS name, format_type(a.type_oid,NULL) AS type
                FROM pg_proc p CROSS JOIN LATERAL unnest(COALESCE(p.proallargtypes,p.proargtypes::oid[])) WITH ORDINALITY a(type_oid,i)
                WHERE p.oid=? ORDER BY i");
            $params->execute([$row['oid']]);
            $object['params'] = $params->fetchAll(PDO::FETCH_ASSOC);
            preg_match_all('/\b([a-z_][a-z0-9_]*)\s+(?:NO\s+)?(?:SCROLL\s+)?CURSOR\b/i',$body,$m);
            $object['cursors'] = array_values(array_unique($m[1]));
            $drop = 'DROP PROCEDURE ' . $qualified . '(' . $row['args'] . ')';
        }
        $revision = $object['revision'] = hash('sha256', serialize([$row,$object,$current]));
        $editable = in_array($fn['lanname'], ['sql','plpgsql'], true)
            && preg_match('/^AS (\$[A-Za-z0-9_]*\$)/m', $current, $marker, PREG_OFFSET_CAPTURE);
        $object['editable'] = (bool)$editable;
        if ($operation === 'objectDetail') return $object;
        $action = $input['action'] ?? null;
        if (in_array($action,['editDefinition','previewDefinition','applyDefinition'],true) && $editable) {
            $literal = $marker[1][0] . $body . $marker[1][0];
            $position = $marker[1][1];
            if (rtrim(substr($current,$position)) !== $literal) throw new RuntimeException('Cannot isolate the routine body.',400);
            return CatalogEdit::edit($pdo,$input,$revision,$current,$body,
                static fn($replacement) => substr_replace($current,$pdo->quote($replacement),$position,strlen($literal)),null,$canApply);
        }
        CatalogEdit::check($input,$revision);
        if ($action === 'drop') {
            $pdo->exec($drop);
            return ['removed'=>true];
        }
        if ($kind !== 'procedure' || $action !== 'run') throw new RuntimeException('Unsupported object action.',400);
        $encoded = $input['arguments'] ?? null;
        $args = is_string($encoded) && strlen($encoded)<=65536 ? json_decode($encoded,true,4) : null;
        if (!is_array($args) || !array_is_list($args) || count($args)!==count($object['params'])) throw new RuntimeException('Check procedure arguments.',400);
        $fields = [];
        foreach ($object['params'] as $i=>$param) {
            if ($param['mode'] !== 'IN' || (!is_string($args[$i]) && $args[$i] !== null)) throw new RuntimeException('Only IN arguments are supported.',400);
            $fields[] = 'CAST(? AS ' . $param['type'] . ')';
        }
        $pdo->exec('SET LOCAL search_path = pg_catalog, ' . $quote($schema));
        $call = $pdo->prepare("CALL $qualified(" . implode(', ', $fields) . ')');
        $call->execute($args);
        return ['executed'=>true,'results'=>[]];
    }
}
