<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;

/** Additional catalog facts for review only. Never interpolate these values into migrations. */
final class SchemaMetadata
{
    public static function read(PDO $pdo,string $driver,string $schema,?string $table): array
    {
        $entries = [];
        $warnings = [];
        $bytes = 0;
        $add = static function (string $kind,string $sql,array $args=[]) use ($pdo,&$entries,&$warnings,&$bytes) {
            $query = $pdo->prepare($sql.' LIMIT 1001');
            $query->execute($args);
            $count = 0;
            while ($row = $query->fetch(PDO::FETCH_NUM)) {
                $name = (string)array_shift($row);
                $detail = json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                $bytes += strlen($name)+strlen($detail);
                if (++$count>1000 || $bytes>524288) {
                    $warnings[] = "$kind comparison incomplete. Check the native catalog.";
                    break;
                }
                $entries[] = compact('kind','name','detail');
            }
            $query->closeCursor();
        };
        if ($driver==='sqlite') {
            if ($table===null) {
                foreach (['encoding','page_size','auto_vacuum','journal_mode','application_id','user_version'] as $key) {
                    $add('Database option',"SELECT '$key', * FROM pragma_$key");
                }
                $warnings[] = 'SQLite access depends on file permissions. SQL grants are unavailable.';
            } else {
                $add('Storage',"SELECT 'Table flags',wr,strict FROM pragma_table_list WHERE schema='main' AND name=?",[$table]);
                $add('Index definition',"SELECT name,sql FROM main.sqlite_schema WHERE type='index' AND tbl_name=? AND sql IS NOT NULL ORDER BY name",[$table]);
                $add('Trigger',"SELECT name,sql FROM main.sqlite_schema WHERE type='trigger' AND tbl_name=? ORDER BY name",[$table]);
                $add('Reference actions',"SELECT 'fk_' || id,on_update,on_delete,\"match\" FROM pragma_foreign_key_list(?,'main') WHERE seq=0 ORDER BY id",[$table]);
            }
        } elseif ($driver==='pgsql') {
            if ($table===null) {
                $add('Database option',"SELECT 'Locale',pg_encoding_to_char(encoding),datcollate,datctype FROM pg_database WHERE datname=current_database()");
                $add('Schema',"SELECT 'Owner',pg_get_userbyid(nspowner) FROM pg_namespace WHERE nspname=?",[$schema]);
                $add('Schema grant',"SELECT CASE WHEN a.grantee=0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END,
                    a.privilege_type,a.is_grantable,pg_get_userbyid(a.grantor) FROM pg_namespace n CROSS JOIN LATERAL aclexplode(n.nspacl) a
                    WHERE n.nspname=? ORDER BY 1,2,3,4",[$schema]);
                $add('Default grants',"SELECT pg_get_userbyid(d.defaclrole),d.defaclobjtype,d.defaclacl::text
                    FROM pg_default_acl d JOIN pg_namespace n ON n.oid=d.defaclnamespace WHERE n.nspname=? ORDER BY 1,2",[$schema]);
                $add('Routine privileges',"SELECT p.proname||'('||pg_get_function_identity_arguments(p.oid)||')',pg_get_userbyid(p.proowner),p.proacl::text,p.prosecdef
                    FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname=? AND has_function_privilege(p.oid,'EXECUTE') ORDER BY 1",[$schema]);
            } else {
                $args = [$schema,$table];
                $from = ' FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace ';
                $where = ' WHERE n.nspname=? AND c.relname=? ';
                $add('Storage',"SELECT 'Owner, RLS, forced RLS, persistence, options, tablespace, partition key',pg_get_userbyid(c.relowner),
                    c.relrowsecurity,c.relforcerowsecurity,c.relpersistence,c.reloptions::text,t.spcname,pg_get_partkeydef(c.oid) $from
                    LEFT JOIN pg_tablespace t ON t.oid=c.reltablespace $where",$args);
                $add('Index definition',"SELECT i.relname,substring(pg_get_indexdef(i.oid) from ' USING .*'),x.indisvalid,x.indisclustered,x.indisreplident,i.reloptions::text
                    $from JOIN pg_index x ON x.indrelid=c.oid JOIN pg_class i ON i.oid=x.indexrelid $where ORDER BY 1",$args);
                $add('Constraint',"SELECT k.conname,pg_get_constraintdef(k.oid),k.convalidated $from JOIN pg_constraint k ON k.conrelid=c.oid $where ORDER BY 1",$args);
                $add('Trigger',"SELECT t.tgname,t.tgenabled,pg_get_triggerdef(t.oid) $from JOIN pg_trigger t ON t.tgrelid=c.oid $where AND NOT t.tgisinternal ORDER BY 1",$args);
                $add('Table grant',"SELECT CASE WHEN a.grantee=0 THEN 'PUBLIC' ELSE pg_get_userbyid(a.grantee) END,
                    a.privilege_type,a.is_grantable,pg_get_userbyid(a.grantor) $from CROSS JOIN LATERAL aclexplode(c.relacl) a $where ORDER BY 1,2,3,4",$args);
                $add('Column grants',"SELECT a.attname,a.attacl::text $from JOIN pg_attribute a ON a.attrelid=c.oid $where AND a.attacl IS NOT NULL AND NOT a.attisdropped ORDER BY 1",$args);
            }
        } else {
            if ($table===null) {
                $add('Database option',"SELECT 'Defaults',DEFAULT_CHARACTER_SET_NAME,DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME=BINARY ?",[$schema]);
                $add('Schema grant',"SELECT GRANTEE,PRIVILEGE_TYPE,IS_GRANTABLE FROM information_schema.SCHEMA_PRIVILEGES WHERE BINARY TABLE_SCHEMA=BINARY ? ORDER BY 1,2,3",[$schema]);
            } else {
                $args = [$schema,$table];
                $where = ' WHERE BINARY TABLE_SCHEMA=BINARY ? AND BINARY TABLE_NAME=BINARY ? ';
                $add('Storage',"SELECT 'Engine, row format, collation, options',ENGINE,ROW_FORMAT,TABLE_COLLATION,CREATE_OPTIONS FROM information_schema.TABLES $where",$args);
                $add('Table grant',"SELECT GRANTEE,PRIVILEGE_TYPE,IS_GRANTABLE FROM information_schema.TABLE_PRIVILEGES $where ORDER BY 1,2,3",$args);
                $add('Column grant',"SELECT GRANTEE,COLUMN_NAME,PRIVILEGE_TYPE,IS_GRANTABLE FROM information_schema.COLUMN_PRIVILEGES $where ORDER BY 1,2,3,4",$args);
                $version = (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
                $maria = stripos($version,'MariaDB')!==false;
                if (version_compare(preg_replace('/^5\.5\.5-/','',$version),$maria?'10.2.22':'8.0.16','>=')) {
                    $checks = $maria
                        ? 'SELECT CONSTRAINT_NAME,CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS WHERE BINARY CONSTRAINT_SCHEMA=BINARY ? AND BINARY TABLE_NAME=BINARY ?'
                        : "SELECT k.CONSTRAINT_NAME,c.CHECK_CLAUSE,k.ENFORCED FROM information_schema.TABLE_CONSTRAINTS k
                            JOIN information_schema.CHECK_CONSTRAINTS c USING (CONSTRAINT_SCHEMA,CONSTRAINT_NAME)
                            WHERE BINARY k.CONSTRAINT_SCHEMA=BINARY ? AND BINARY k.TABLE_NAME=BINARY ? AND k.CONSTRAINT_TYPE='CHECK'";
                    $add('Check',$checks.' ORDER BY 1',$args);
                } else $warnings[] = 'Check definitions unavailable on this version.';
                $add('Reference actions',"SELECT CONSTRAINT_NAME,UPDATE_RULE,DELETE_RULE,MATCH_OPTION FROM information_schema.REFERENTIAL_CONSTRAINTS
                    WHERE BINARY CONSTRAINT_SCHEMA=BINARY ? AND BINARY TABLE_NAME=BINARY ? ORDER BY 1",$args);
                $add('Trigger',"SELECT TRIGGER_NAME,EVENT_MANIPULATION,ACTION_TIMING,ACTION_ORDER,DEFINER,SQL_MODE,SHA2(ACTION_STATEMENT,256)
                    FROM information_schema.TRIGGERS WHERE BINARY TRIGGER_SCHEMA=BINARY ? AND BINARY EVENT_OBJECT_TABLE=BINARY ? ORDER BY 1",$args);
                $add('Partition',"SELECT PARTITION_NAME,PARTITION_METHOD,PARTITION_EXPRESSION,PARTITION_DESCRIPTION
                    FROM information_schema.PARTITIONS $where AND PARTITION_NAME IS NOT NULL ORDER BY PARTITION_ORDINAL_POSITION",$args);
            }
        }
        return compact('entries','warnings');
    }
}
