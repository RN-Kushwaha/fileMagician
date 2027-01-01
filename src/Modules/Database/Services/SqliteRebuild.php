<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use Pdo\Sqlite;
use RuntimeException;

/** Rebuild inside a private copy only. The original connection is read-only even on apply. */
final class SqliteRebuild
{
    public static function plan(PDO $source,array $profile,array $input,array $structure,string $definition,bool $apply): array
    {
        $path = $input['destination'] ?? '';
        if ($path!=='') {
            [$parent,$name] = SqliteBrowser::destination(['name'=>'Copy','path'=>$path]);
            workspace()->destination($parent,$name,false);
        }
        $table = $structure['table'];
        $ddl = $structure['ddl'];
        $columns = array_column($structure['columns'],null,'name');
        if (strlen($ddl)>131072) throw new RuntimeException('Unsupported table definition.',400);
        $rewrite = $input['task']==='constraint';
        if ($rewrite) {
            if (!empty($input['conversion'])) throw new RuntimeException('Review conversions separately.',400);
            $body = self::constraint($source,$ddl,$columns,$input);
        } else {
            $position = array_search($input['target'],array_keys($columns),true);
            if ($position===false) throw new RuntimeException('Unsupported table definition.',400);
            $field = TableData::identifier($input['target']);
            $definition .= match ($input['constraint'] ?? '') {
                ''=>'',
                'unique'=>' UNIQUE',
                'nonnegative'=>" CHECK ($field >= 0)",
                'nonempty'=>" CHECK (length(trim($field)) > 0)",
                'boolean'=>" CHECK ($field IN (0,1))",
                default=>throw new RuntimeException('Choose a supported constraint.',400),
            };
            $body = self::replace($ddl,$position,$columns[$input['target']],$definition);
        }
        $quote = TableData::identifier(...);
        $old = $quote($table);
        $next = $quote('fm_new_'.substr(hash('sha256',$ddl),0,16));
        $names = array_keys(array_filter($columns,static fn($col)=>!$col['generated']));
        $rowid = $source->prepare("SELECT wr FROM pragma_table_list WHERE schema='main' AND name=?");
        $rowid->execute([$table]);
        if (!(int)$rowid->fetchColumn() && !array_filter($columns,static fn($col)=>$col['auto'])) {
            $alias = array_diff(['rowid','_rowid_','oid'],array_map('strtolower',array_keys($columns)));
            if (!$alias) throw new RuntimeException('Cannot preserve implicit row identifiers.',409);
            $names[] = reset($alias);
        }
        $selection = array_map($quote,$names);
        $list = implode(', ',$selection);
        $cast = null;
        if (($input['conversion'] ?? '')==='exact') {
            $type = strtoupper($input['type']);
            if (!in_array($type,['TEXT','INTEGER'],true)) throw new RuntimeException('Exact conversion requires TEXT or INTEGER.',400);
            $cast = "CAST($field AS $type)";
            $selection[array_search($input['target'],$names,true)] = $cast;
        } elseif (($input['conversion'] ?? '')!=='') throw new RuntimeException('Unknown conversion mode.',400);
        $projection = implode(', ',$selection);
        $objects = self::objects($source,$table);
        $create = "CREATE TABLE $next $body";
        $copy = "INSERT OR ABORT INTO $next ($list) SELECT $projection FROM $old";
        $swap = ["DROP TABLE $old","ALTER TABLE $next RENAME TO $old",...$objects];
        $sql = "-- Private snapshot only\n".implode(";\n",[$create,$copy,...$swap]).';';
        $token = hash('sha256',serialize([$input['scope'],$path,$structure['revision'],$sql]));
        $notes = ['Rebuild a separate SQLite snapshot. The original stays in place. Review the generated DDL, constraints and indexes.',
            $cast ? 'Only canonical integer and text values that round-trip exactly can be converted. All other fields must remain identical.'
                : 'A change in stored values or storage classes blocks publication. Keep an independent backup and allow space for temporary copies.'];
        if (!$apply) return compact('sql','token','notes')+['canApply'=>$path!=='','copyOnly'=>true];
        if ($path==='') throw new RuntimeException('Choose a new SQLite file first.',403);
        if (($input['preview'] ?? '')!==$token) throw new RuntimeException('Review this destination and table again.',409);
        $tmp = tmpfile();
        if (!$tmp) throw new RuntimeException('Cannot reserve private space for the snapshot.',507);
        try {
            NativeBackup::prepare($profile,$tmp);
            $file = stream_get_meta_data($tmp)['uri'];
            $db = new Sqlite('sqlite:'.$file,null,null,[Sqlite::ATTR_OPEN_FLAGS=>Sqlite::OPEN_READWRITE]);
            $db->exec('PRAGMA trusted_schema=OFF; PRAGMA foreign_keys=OFF; PRAGMA legacy_alter_table=ON; BEGIN IMMEDIATE');
            $check = $db->prepare("SELECT sql FROM main.sqlite_schema WHERE type='table' AND name=?");
            $check->execute([$table]);
            if ($check->fetchColumn()!==$ddl || self::objects($db,$table)!==$objects) throw new RuntimeException('Schema changed during snapshot.',409);
            $check->closeCursor();
            $sequence = null;
            if (preg_match('/\bAUTOINCREMENT\b/i',$ddl)) {
                $seq = $db->prepare('SELECT seq FROM sqlite_sequence WHERE name=?');
                $seq->execute([$table]);
                $sequence = $seq->fetchColumn();
                $seq->closeCursor();
            }
            if ($cast) {
                $fromType = $type==='TEXT'?'integer':'text';
                $reverse = $type==='TEXT'?'INTEGER':'TEXT';
                $invalid = "typeof($field)<>'$fromType' OR CAST($cast AS $reverse) COLLATE BINARY IS NOT $field";
                if ($db->query("SELECT 1 FROM $old WHERE $field IS NOT NULL AND ($invalid) LIMIT 1")->fetchColumn()!==false) {
                    throw new RuntimeException('Conversion would lose information. No copy published.',409);
                }
            }
            $db->prepare($create)->execute();
            $db->prepare($copy)->execute();
            // Compare complete typed rows, including the row identifier or WITHOUT ROWID primary key.
            $values = $expected = [];
            foreach (array_unique([...$names,...array_keys($columns)]) as $field) {
                $id = $quote($field);
                $values[] = "typeof($id), $id COLLATE BINARY";
                $converted = $cast && $field===$input['target'] ? $cast : $id;
                $expected[] = "typeof($converted), $converted COLLATE BINARY";
            }
            $fields = implode(', ',$values);
            $original = implode(', ',$expected);
            if ($db->query("SELECT $original FROM $old EXCEPT SELECT $fields FROM $next LIMIT 1")->fetch()!==false
                || $db->query("SELECT count(*) FROM $old")->fetchColumn()!==$db->query("SELECT count(*) FROM $next")->fetchColumn()) {
                throw new RuntimeException('Conversion changes existing data. No file created.',409);
            }
            foreach ($swap as $command) $db->prepare($command)->execute();
            if (is_int($sequence)) {
                $update = $db->prepare('UPDATE sqlite_sequence SET seq=max(seq,CAST(? AS INTEGER)) WHERE name=?');
                $update->execute([$sequence,$table]);
                if (!$update->rowCount()) $db->prepare('INSERT INTO sqlite_sequence(name,seq) VALUES(?,CAST(? AS INTEGER))')->execute([$table,$sequence]);
                unset($update);
            }
            if (self::objects($db,$table)!==$objects || $db->query('PRAGMA integrity_check(1)')->fetchColumn()!=='ok'
                || $db->query('PRAGMA foreign_key_check')->fetch()!==false) throw new RuntimeException('Copy verification failed.',409);
            $db->exec('COMMIT');
            unset($seq,$check,$db);
            return workspace()->createFromStream($parent,$name,$tmp)+['applied'=>true,'verified'=>true];
        } catch (\PDOException) {
            throw new RuntimeException('Cannot rebuild this table without losing constraints or values. No copy published.',409);
        } finally {
            unset($seq,$check,$db);
            fclose($tmp);
        }
    }

    private static function objects(PDO $db,string $table): array
    {
        $stmt = $db->prepare("SELECT sql FROM main.sqlite_schema WHERE type IN ('index','trigger') AND tbl_name=? AND sql IS NOT NULL ORDER BY rowid LIMIT 257");
        $stmt->execute([$table]);
        $items = [];
        $bytes = 0;
        while (($sql=$stmt->fetchColumn())!==false) {
            $bytes += strlen($sql);
            if ($bytes>262144 || count($items)>=256 || !preg_match('/^CREATE\s+(?:UNIQUE\s+)?(?:TRIGGER|INDEX)\s/i',$sql)) {
                throw new RuntimeException('Rebuild complex dependencies with native tools.',409);
            }
            $items[] = $sql;
        }
        return $items;
    }

    /** Only named, table-level constraints can be replaced or removed. Preserve inline clauses. */
    private static function constraint(PDO $db,string $ddl,array $columns,array $input): string
    {
        $name = $input['target'];
        if (!preg_match('/^[a-zA-Z_][a-zA-Z_0-9]{0,62}$/D',$name)) throw new RuntimeException('Choose a simple constraint name.',400);
        [$pieces,$suffix] = self::parts($ddl);
        $matches = [];
        foreach ($pieces as $i=>$piece) {
            if (preg_match('~^\s*CONSTRAINT\s+(?:"'.$name.'"|\['.$name.'\]|\x60'.$name.'\x60|'.$name.')\s+(CHECK|UNIQUE|FOREIGN\s+KEY)\s*\(~i',$piece)) $matches[] = $i;
        }
        $mode = $input['mode'] ?? '';
        if (!in_array($mode,['add','replace','remove'],true) || count($matches)!==($mode==='add'?0:1)) {
            throw new RuntimeException('Check the name and existing table-level CHECK, UNIQUE or FOREIGN KEY constraint.',409);
        }
        if ($matches) unset($pieces[$matches[0]]);
        if ($mode!=='remove') {
            $q = TableData::identifier(...);
            $first = $input['field'] ?? '';
            $second = $input['other'] ?? '';
            if (!is_string($first) || !isset($columns[$first])) throw new RuntimeException('Choose a column.',400);
            $field = $q($first);
            $kind = $input['constraint'] ?? '';
            if ($kind==='foreign') {
                $table = $input['parent'] ?? '';
                if (!DatabaseConnections::validIdentifier($table) || preg_match('/^sqlite_/i',$table)) throw new RuntimeException('Choose a parent table.',400);
                $stmt = $db->prepare("SELECT name FROM pragma_table_info(?,'main') WHERE pk>0 ORDER BY pk LIMIT 2");
                $stmt->execute([$table]);
                $pk = $stmt->fetchAll(PDO::FETCH_COLUMN);
                if (count($pk)!==1) throw new RuntimeException('Choose a parent table with a single primary key.',400);
                $action = $input['onDelete'] ?? 'RESTRICT';
                if (!in_array($action,['RESTRICT','CASCADE','SET NULL'],true) || ($action==='SET NULL' && !$columns[$first]['nullable'])) {
                    throw new RuntimeException('Choose a compatible delete action.',400);
                }
                $rule = "FOREIGN KEY ($field) REFERENCES ".$q($table).' ('.$q($pk[0]).") ON DELETE $action";
            } elseif ($kind==='range') {
                $min = filter_var($input['min'] ?? '',FILTER_VALIDATE_INT);
                $max = filter_var($input['max'] ?? '',FILTER_VALIDATE_INT);
                if ($min===false || $max===false || $min>$max) throw new RuntimeException('Enter a valid integer range.',400);
                $rule = "CHECK ($field BETWEEN $min AND $max)";
            } else {
                if (!is_string($second) || !isset($columns[$second]) || $first===$second) throw new RuntimeException('Choose two different fields.',400);
                $other = $q($second);
                $rule = match ($kind) {
                    'pair'=>"UNIQUE ($field, $other)",
                    'ordered'=>"CHECK ($field <= $other)",
                    default=>throw new RuntimeException('Unsupported table constraint.',400),
                };
            }
            $pieces[] = ' CONSTRAINT '.$q($name).' '.$rule;
        }
        return '('.implode(',',$pieces).$suffix;
    }

    private static function replace(string $ddl,int $position,array $field,string $definition): string
    {
        [$pieces,$suffix] = self::parts($ddl);
        $part = trim($pieces[$position] ?? '');
        $unsupported = new RuntimeException('Use a native rebuild for custom column constraints, comments or defaults.',400);
        $column = preg_quote($field['name'],'~');
        $quoted = preg_quote(TableData::identifier($field['name']),'~');
        $type = preg_quote($field['label'],'~');
        if (!preg_match("~^(?:$quoted|$column|\\[$column\\]|\\x60$column\\x60)\\s+$type(?:\\s+(?:NOT\\s+)?NULL)?(?:\\s+DEFAULT\\s+(?:NULL|CURRENT_TIMESTAMP|[-+0-9.]+|'(?:''|[^'])*'))?$~iD",$part)) throw $unsupported;
        $pieces[$position] = $definition;
        return '('.implode(',',$pieces).$suffix;
    }

    /** Split only at top-level commas, retaining the final ) and table options. */
    public static function parts(string $ddl): array
    {
        $unsupported = new RuntimeException('Use a native rebuild for custom column constraints, comments or defaults.',400);
        if (str_contains($ddl,'--') || str_contains($ddl,'/*') || str_contains($ddl,';')) throw $unsupported;
        if (!preg_match('~^CREATE\s+TABLE\s+(?:"(?:[^"]|"")*"|\[[^\]]+\]|\x60[^\x60]+\x60|[a-zA-Z_][a-zA-Z0-9_$]*)\s*\(~i',$ddl,$head)) throw $unsupported;
        $first = strlen($head[0])-1;
        $body = substr($ddl,$first);
        $depth = 0;
        $pieces = [];
        $start = 1;
        $end = strlen($body);
        for ($i=0;$i<$end;++$i) {
            $c = $body[$i];
            if (str_contains("'\"[",$c) || $c===chr(96)) {
                $stop = $c==='['?']':$c;
                while (++$i<$end) {
                    if ($body[$i]!==$stop) continue;
                    if (($body[$i+1] ?? '')!==$stop) break;
                    ++$i;
                }
                continue;
            }
            if ($c==='(') ++$depth;
            if ($depth===1 && ($c===',' || $c===')')) {
                $pieces[] = substr($body,$start,$i-$start);
                if ($c===')') return [$pieces,substr($body,$i)];
                $start = $i+1;
            }
            if ($c===')') --$depth;
        }
        throw $unsupported;
    }
}
