<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Database-local dependencies and sequence state are verified separately from table rows. */
final class RecoveryMetadata
{
    private static function rows(PDO $db,string $sql,string $schema,int $limit=2000): array
    {
        $query = $db->prepare($sql.' ORDER BY 1,2,3 LIMIT '.($limit+1));
        $query->execute(array_fill(0,substr_count($sql,'?'),$schema));
        $rows = [];
        $bytes = 0;
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $bytes += strlen(serialize($row));
            if (count($rows)>=$limit || $bytes>1048576) throw new RuntimeException('Recovery metadata exceeds the verification limit.',413);
            $rows[] = $row;
        }
        usort($rows,static fn($a,$b)=>strcmp(serialize($a),serialize($b)));
        return $rows;
    }

    public static function capture(PDO $db,string $driver,string $schema): array
    {
        $pg = $driver==='pgsql';
        $sequences = self::rows($db,$pg
            ? "SELECT c.relname AS name,format_type(s.seqtypid,NULL) AS type,s.seqstart,s.seqincrement,s.seqmin,s.seqmax,s.seqcache,
                s.seqcycle::int,t.relname AS owned_table,a.attname AS owned_column
                FROM pg_sequence s JOIN pg_class c ON c.oid=s.seqrelid JOIN pg_namespace n ON n.oid=c.relnamespace
                LEFT JOIN pg_depend d ON d.classid='pg_class'::regclass AND d.objid=c.oid AND d.refclassid='pg_class'::regclass AND d.deptype IN ('a','i')
                LEFT JOIN pg_class t ON t.oid=d.refobjid LEFT JOIN pg_attribute a ON a.attrelid=d.refobjid AND a.attnum=d.refobjsubid
                WHERE n.nspname=?"
            : "SELECT TABLE_NAME AS name,TABLE_TYPE AS kind,ENGINE AS engine FROM information_schema.TABLES
                WHERE BINARY TABLE_SCHEMA=BINARY ? AND TABLE_TYPE='SEQUENCE'",$schema,256);
        $quote = $pg ? TableData::identifier(...) : MySqlBrowser::quote(...);
        foreach ($sequences as $i=>$seq) {
            $fields = $pg ? 'last_value,is_called::int' : '*';
            $table = $quote($schema).'.'.$quote($seq['name']);
            $state = $db->query("SELECT $fields FROM $table LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$state) throw new RuntimeException('Cannot verify the current sequence state.',409);
            $sequences[$i] += $state;
        }
        if ($pg) {
            $dependencies = self::rows($db,"SELECT 'constraint' AS kind,c.relname AS relation,k.conname AS name,pg_get_constraintdef(k.oid) AS definition
                FROM pg_constraint k JOIN pg_class c ON c.oid=k.conrelid JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=?
                UNION ALL SELECT 'view',c.relname,'',pg_get_viewdef(c.oid) FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                WHERE n.nspname=? AND c.relkind IN ('v','m')
                UNION ALL SELECT 'default',c.relname,a.attname,pg_get_expr(d.adbin,d.adrelid) FROM pg_attrdef d JOIN pg_class c ON c.oid=d.adrelid
                JOIN pg_attribute a ON a.attrelid=c.oid AND a.attnum=d.adnum JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=?
                UNION ALL SELECT 'trigger',c.relname,t.tgname,pg_get_triggerdef(t.oid) FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid
                JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=? AND NOT t.tgisinternal",$schema);
            $access = self::rows($db,"WITH objects(kind,name,owner,acl,field) AS (
                SELECT 'SCHEMA',quote_ident(nspname),nspowner,nspacl,NULL::text FROM pg_namespace WHERE nspname=?
                UNION ALL SELECT CASE WHEN c.relkind='S' THEN 'SEQUENCE' WHEN c.relkind='v' THEN 'VIEW'
                    WHEN c.relkind='m' THEN 'MATERIALIZED VIEW' ELSE 'TABLE' END,format('%I.%I',n.nspname,c.relname),c.relowner,c.relacl,NULL
                    FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=? AND c.relkind IN ('r','p','v','m','S')
                UNION ALL SELECT 'COLUMN',format('%I.%I',n.nspname,c.relname),c.relowner,a.attacl,quote_ident(a.attname)
                    FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid JOIN pg_namespace n ON n.oid=c.relnamespace
                    WHERE n.nspname=? AND a.attacl IS NOT NULL AND a.attnum>0 AND NOT a.attisdropped
                UNION ALL SELECT 'TYPE',format('%I.%I',n.nspname,t.typname),t.typowner,coalesce(t.typacl,acldefault('T',t.typowner)),NULL
                    FROM pg_type t JOIN pg_namespace n ON n.oid=t.typnamespace LEFT JOIN pg_class c ON c.oid=t.typrelid
                    WHERE n.nspname=? AND (t.typtype IN ('e','d','r') OR c.relkind='c')
                UNION ALL SELECT CASE WHEN p.prokind='p' THEN 'PROCEDURE' WHEN p.prokind='a' THEN 'AGGREGATE' ELSE 'FUNCTION' END,
                    format('%I.%I(%s)',n.nspname,p.proname,pg_get_function_identity_arguments(p.oid)),p.proowner,coalesce(p.proacl,acldefault('f',p.proowner)),NULL
                    FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname=?)
                SELECT kind,name,field,pg_get_userbyid(owner) AS owner,
                    CASE WHEN a.grantee=0 THEN 'PUBLIC' ELSE quote_ident(pg_get_userbyid(a.grantee)) END AS grantee,
                    a.privilege_type AS privilege, a.is_grantable::int AS grantable
                FROM objects LEFT JOIN LATERAL aclexplode(acl) a ON a.grantee<>owner",$schema);
        } else {
            $dependencies = self::rows($db,"SELECT r.TABLE_NAME AS relation,r.CONSTRAINT_NAME AS name,k.REFERENCED_TABLE_NAME AS parent,
                r.UPDATE_RULE AS on_update,r.DELETE_RULE AS on_delete,k.COLUMN_NAME AS child_column,k.REFERENCED_COLUMN_NAME AS parent_column,
                k.ORDINAL_POSITION AS position,IF(k.REFERENCED_TABLE_SCHEMA=k.TABLE_SCHEMA,'',k.REFERENCED_TABLE_SCHEMA) AS external_schema
                FROM information_schema.REFERENTIAL_CONSTRAINTS r JOIN information_schema.KEY_COLUMN_USAGE k
                ON k.CONSTRAINT_SCHEMA=r.CONSTRAINT_SCHEMA AND k.TABLE_NAME=r.TABLE_NAME AND k.CONSTRAINT_NAME=r.CONSTRAINT_NAME
                WHERE BINARY r.CONSTRAINT_SCHEMA=BINARY ?",$schema);
            foreach ($dependencies as $key) {
                if ($key['parent']===null || $key['parent_column']===null) throw new RuntimeException('Cannot verify the referenced key. Check table permissions.',409);
            }
            $access = self::rows($db,"SELECT 'schema' AS kind,'' AS name,GRANTEE AS grantee,PRIVILEGE_TYPE AS privilege,IS_GRANTABLE AS grantable,'' AS field
                FROM information_schema.SCHEMA_PRIVILEGES WHERE BINARY TABLE_SCHEMA=BINARY ?
                UNION ALL SELECT 'table',TABLE_NAME,GRANTEE,PRIVILEGE_TYPE,IS_GRANTABLE,'' FROM information_schema.TABLE_PRIVILEGES
                WHERE BINARY TABLE_SCHEMA=BINARY ?
                UNION ALL SELECT 'column',TABLE_NAME,GRANTEE,PRIVILEGE_TYPE,IS_GRANTABLE,COLUMN_NAME FROM information_schema.COLUMN_PRIVILEGES
                WHERE BINARY TABLE_SCHEMA=BINARY ?",$schema);
        }
        // Definitions can contain sensitive expressions. Never send their contents to the browser.
        foreach ($dependencies as $i=>$row) {
            if (isset($row['definition'])) $dependencies[$i]['definition'] = hash('sha256',$row['definition']);
        }
        return compact('sequences','dependencies','access');
    }

    /** Review only. Never feed source-supplied principals or SQL back into a restore client. */
    public static function accessPlan(array $access,string $destination,bool $pg,array $ownerMap=[]): array
    {
        $owners = $revokes = $grants = [];
        foreach ($access as $row) {
            $name = $row['name'];
            $kind = $row['kind'];
            $privilege = $row['privilege'];
            $recipient = $row['grantee'];
            if ($pg) {
                $mapped = $ownerMap[$row['owner']] ?? $row['owner'];
                if (!DatabaseConnections::validIdentifier($mapped) || strlen($mapped)>63) throw new RuntimeException('Check the recovery owner map.',503);
                $owner = TableData::identifier($mapped);
                if ($kind!=='COLUMN') $owners["ALTER $kind $name OWNER TO $owner;"] = true;
                $object = match ($kind) {
                    'COLUMN','VIEW','MATERIALIZED VIEW'=>'TABLE',
                    'AGGREGATE'=>'FUNCTION',
                    default=>$kind,
                }.' '.$name;
                if (in_array($kind,['TYPE','FUNCTION','PROCEDURE','AGGREGATE'],true)) {
                    // New routines and types normally have PUBLIC access, even when the source revoked it.
                    $revokes["REVOKE ALL ON $object FROM PUBLIC;"] = true;
                }
                if (!$recipient) continue;
                if ($kind==='COLUMN') $privilege .= ' ('.$row['field'].')';
            } else {
                if (!preg_match("/^'[a-zA-Z0-9_.-]+'@'[a-zA-Z0-9_.%:-]*'$/D",$recipient)) {
                    $grants[] = '-- Unsupported account name. Review this grant in the native administration tools.';
                    continue;
                }
                $object = MySqlBrowser::quote($destination).'.'.($kind==='schema'?'*':MySqlBrowser::quote($name));
                if ($kind==='column') $privilege .= ' ('.MySqlBrowser::quote($row['field']).')';
            }
            $with = in_array($row['grantable'],[1,'1','YES'],true)?' WITH GRANT OPTION':'';
            $grants[] = "GRANT $privilege ON $object TO $recipient$with;";
        }
        return [...array_keys($owners),...array_keys($revokes),...$grants];
    }
}
