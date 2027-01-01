<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\State;
use PDO;
use Pdo\Sqlite;
use RuntimeException;

final class SqliteBrowser extends RelationalBrowser
{
    public const MAX_DIGEST_BYTES = 16 * 1024 * 1024;

    private static function scope(): string
    {
        return hash('sha256', serialize([Projects::id(), realpath(State::workspace())]));
    }

    public static function inScope(array $profile): bool
    {
        return ($profile['driver'] ?? null) !== 'sqlite' || ($profile['scope'] ?? null) === self::scope();
    }

    public static function profile(#[\SensitiveParameter] array $input, bool $environment = false): array
    {
        $name = $input['name'] ?? null;
        $path = $input['path'] ?? null;
        if (!DatabaseConnections::validIdentifier($name) || trim($name) === '' || strlen($name) > 120
            || !is_string($path) || strlen($path) > 1024 || preg_match('~[\\\\:\x00-\x1f?#]|(?:^|/)\.{0,2}(?:/|$)~', $path)
            || !preg_match('/\.(?:sqlite3?|db|db3)$/iD', $path)) {
            throw new RuntimeException('Enter a name and an existing SQLite file relative to the workspace.', 400);
        }
        return ['driver'=>'sqlite', 'name'=>trim($name), 'path'=>$path, 'schema'=>basename($path), 'scope'=>self::scope()];
    }

    public static function destination(array $input): array
    {
        $profile = self::profile($input);
        $id = $profile['path'];
        $parent = \FileMagician\Core\Storage\WorkspacePaths::parent($id);
        $name = basename($id);
        if (!preg_match('/^[\pL\pN _-]+\.(?:sqlite3?|db3?)$/iuD',$name)) throw new RuntimeException('Use a simple database filename with one extension.',400);
        if (!class_exists(Sqlite::class)) throw new RuntimeException('Enable pdo_sqlite to create a database.',503);
        foreach (['-wal','-shm','-journal'] as $suffix) workspace()->destination($parent,$name.$suffix,false);
        return [$parent,$name];
    }

    /** Check a standalone snapshot twice. The transfer ticket binds both the file and destination. */
    public static function recover(array $args, bool $apply): array
    {
        [$parent,$name] = self::destination(['name'=>'Snapshot','path'=>$args['destination']]);
        if (!$apply) workspace()->destination($parent,$name);
        $stream = $args['stream'];
        if (fread($stream,16)!=="SQLite format 3\0") throw new RuntimeException('Select a standalone SQLite snapshot.',400);
        // SQLite's own file locking must not contend with the transfer's exclusive lock.
        $copy = @tmpfile();
        if (!$copy || !rewind($stream) || @stream_copy_to_stream($stream,$copy)!==fstat($stream)['size'] || !@fflush($copy)) {
            throw new RuntimeException('Cannot stage snapshot for verification.',507);
        }
        $file = stream_get_meta_data($copy)['uri'];
        try {
            $db = new Sqlite('sqlite:'.$file,null,null,[Sqlite::ATTR_OPEN_FLAGS=>Sqlite::OPEN_READONLY]);
            $db->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON; PRAGMA cell_size_check=ON');
            if ($db->query('PRAGMA integrity_check(1)')->fetchColumn()!=='ok'
                || $db->query('PRAGMA foreign_key_check')->fetch()!==false
                || $db->query('PRAGMA page_size')->fetchColumn()*$db->query('PRAGMA page_count')->fetchColumn()!==fstat($stream)['size']) {
                throw new RuntimeException('The snapshot has damaged pages, extra bytes or broken references.',409);
            }
            $objects = $db->query('SELECT type, count(*) FROM sqlite_schema GROUP BY type')->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (\PDOException) {
            throw new RuntimeException('Cannot verify this SQLite snapshot.',409);
        } finally {
            unset($db);
            foreach (['-wal','-shm'] as $suffix) @unlink($file.$suffix);
        }
        $result = ['native'=>true,'sha256'=>hash_file('sha256',$file),'summary'=>[],'count'=>0,'revisions'=>[],
            'detail'=>$args['destination'].' · Integrity and references verified · '.implode(', ',array_map(
                static fn($kind,$n)=>"$kind × $n",array_keys($objects),$objects))];
        if ($apply) $result += workspace()->createFromStream($parent,$name,$stream) + ['verified'=>true];
        return $result;
    }

    public static function createFile(array $input): array
    {
        [$parent,$name] = self::destination($input);
        $tmp = tmpfile();
        if (!$tmp) throw new RuntimeException('Cannot reserve temporary space.',507);
        try {
            $db = new Sqlite('sqlite:'.stream_get_meta_data($tmp)['uri']);
            $db->exec('PRAGMA user_version=1');
            unset($db);
            $bytes = stream_get_contents($tmp);
            if (!is_string($bytes) || !str_starts_with($bytes,"SQLite format 3\0")) throw new RuntimeException('Cannot initialize SQLite.',503);
            return workspace()->create($parent,$name,false,$bytes);
        } finally { fclose($tmp); }
    }

    protected function connect(array $profile, bool $write, int $timeout): PDO
    {
        if (!self::inScope($profile)) throw new RuntimeException('Connection unavailable.', 404);
        $path = $profile['workerFile'] ?? workspace()->file($profile['path']);
        $unsafe = new RuntimeException('Choose a regular SQLite database in this workspace without linked files.', 400);
        foreach (['','-wal','-shm','-journal'] as $suffix) {
            $file = $path . $suffix;
            $stat = @lstat($file);
            if (!$stat && $suffix !== '') continue;
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1 || realpath($file) !== $file) throw $unsafe;
        }
        if (@file_get_contents($path, false, null, 0, 16) !== "SQLite format 3\0") throw $unsafe;
        $pdo = new Sqlite('sqlite:' . $path, options:[
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES=>true, PDO::ATTR_TIMEOUT=>min(4,$timeout),
            Sqlite::ATTR_OPEN_FLAGS=>$write ? Sqlite::OPEN_READWRITE : Sqlite::OPEN_READONLY,
        ]);
        $pdo->exec('PRAGMA trusted_schema=OFF; PRAGMA foreign_keys=ON; PRAGMA cell_size_check=ON');
        if (!$write) $pdo->exec('PRAGMA query_only=ON');
        $pdo->createFunction('fm_digest', static function ($type, $value) {
            if ($type === 'oversize') throw new RuntimeException('SQLite row checks support fields up to 16 MiB.', 413);
            return hash('sha256', $type . ':' . (is_string($value) ? $value : serialize($value)));
        }, 2);
        if (version_compare($pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.37.0', '<')) {
            throw new RuntimeException('The Database workspace requires SQLite 3.37 or later.', 503);
        }
        $pdo->query('SELECT name FROM main.sqlite_schema LIMIT 1')->closeCursor();
        return $pdo;
    }

    protected function tables(int $limit): array
    {
        return array_column($this->fetch("SELECT name FROM pragma_table_list WHERE schema='main' AND type='table'
            AND name NOT GLOB 'sqlite_*' ORDER BY name LIMIT $limit"), 'name');
    }

    protected function structure(string $name): array
    {
        $entry = $this->fetch("SELECT t.wr,t.strict,s.sql FROM pragma_table_list t JOIN main.sqlite_schema s ON s.name=t.name
            WHERE t.schema='main' AND t.type='table' AND t.name=? AND t.name NOT GLOB 'sqlite_*' AND s.type='table'", [$name])[0] ?? null;
        if (!$entry) throw new RuntimeException('Table unavailable in this SQLite database.', 404);
        $indexes = $keys = [];
        $parts = $this->fetch('SELECT i.name,i.origin,i."unique",i.partial,x.name AS col,x."desc",x.coll
            FROM pragma_index_list(?,?) i JOIN pragma_index_xinfo(i.name,?) x ON x."key"=1 ORDER BY i.seq,x.seqno LIMIT 4097',
            [$name,'main','main']);
        if (count($parts) > 4096) throw new RuntimeException('Too many index columns.', 413);
        foreach ($parts as $part) {
            $index = $part['name'];
            $indexes[$index] ??= ['name'=>$index, 'unique'=>(bool)$part['unique'], 'type'=>'BTREE',
                'primary'=>$part['origin']==='pk', 'locked'=>$part['origin']!=='c', 'simple'=>!$part['partial'], 'columns'=>[]];
            if ($part['col'] === null) $indexes[$index]['simple'] = false;
            else $keys[$part['col']] = $part['unique'] ? 'UNI' : 'MUL';
            $indexes[$index]['columns'][] = ['name'=>$part['col'] ?? 'Expression','prefix'=>null,
                'descending'=>(bool)$part['desc'],'collation'=>$part['coll'] ?? 'BINARY'];
        }
        $columns = [];
        $fields = $this->fetch('SELECT * FROM pragma_table_xinfo(?,?) ORDER BY cid', [$name,'main']);
        $rowid = !$entry['wr'] && !in_array(true, array_column($indexes, 'primary'), true);
        foreach ($fields as $field) {
            $column = $field['name'];
            $label = $field['type'] ?: 'untyped';
            $type = strtolower(strtok($label, '( '));
            $primary = (int)$field['pk'];
            $auto = $rowid && $primary && $type === 'integer';
            $generated = (int)$field['hidden'] > 1;
            $columns[] = compact('label','type','primary','generated','auto') + ['name'=>$column,
                'key'=>$primary ? 'PRI' : ($keys[$column] ?? ''), 'default'=>$field['dflt_value'],
                'nullable'=>!$field['notnull'] && !$auto, 'extra'=>$auto ? 'rowid' : ($generated ? 'generated' : ''),
                'collation'=>null,'comment'=>''];
            if ($auto) $indexes[] = ['name'=>'PRIMARY','unique'=>true,'primary'=>true,'locked'=>true,'type'=>'ROWID',
                'columns'=>[['name'=>$column,'prefix'=>null,'descending'=>false]]];
        }
        $foreignKeys = $parents = [];
        foreach ($this->fetch('SELECT * FROM pragma_foreign_key_list(?,?) ORDER BY id,seq', [$name,'main']) as $fk) {
            $key = 'fk_' . $fk['id'];
            $parent = $fk['table'];
            $foreignKeys[$key] ??= ['name'=>$key,'schema'=>'main','table'=>$parent,'columns'=>[]];
            if ($fk['to'] === null) {
                $parents[$parent] ??= array_column($this->fetch('SELECT name FROM pragma_table_info(?,?) WHERE pk>0 ORDER BY pk', [$parent,'main']), 'name');
            }
            $foreignKeys[$key]['columns'][] = [$fk['from'], $fk['to'] ?? $parents[$parent][$fk['seq']] ?? ''];
        }
        $ddl = $entry['sql'];
        $revision = hash('sha256', serialize([$ddl, $indexes, $this->pdo->query('PRAGMA schema_version')->fetchColumn()]));
        return compact('columns','ddl','revision') + ['schema'=>'main','table'=>$name,'driver'=>'sqlite',
            'indexes'=>array_values($indexes),'foreignKeys'=>array_values($foreignKeys),
            'columnTypes'=>$entry['strict'] ? ['INT','INTEGER','REAL','TEXT','BLOB','ANY'] : [...SchemaChanges::TYPES,'INTEGER','REAL','BLOB']];
    }

    protected function objects(string $operation, array $input): array
    {
        if ($operation === 'objects') {
            return ['objects'=>$this->fetch("SELECT 'trigger' AS kind,name FROM main.sqlite_schema WHERE type='trigger' ORDER BY name LIMIT 10000")];
        }
        $name = $input['name'] ?? null;
        if (($input['kind'] ?? '') !== 'trigger' || !DatabaseConnections::validIdentifier($name)) throw new RuntimeException('Choose a trigger.', 400);
        $object = $this->fetch("SELECT 'trigger' AS kind,name,tbl_name AS table_name,sql AS definition
            FROM main.sqlite_schema WHERE type='trigger' AND name=?", [$name])[0] ?? null;
        if (!$object) throw new RuntimeException('Trigger not found.', 404);
        $object['revision'] = hash('sha256', $object['definition']);
        if ($operation === 'objectDetail') return $object;
        $drop = 'DROP TRIGGER ' . $this->qualified($name);
        if (($input['action'] ?? '') === 'drop') {
            CatalogEdit::check($input, $object['revision']);
            $this->pdo->exec($drop);
            return ['removed'=>true];
        }
        $current = $object['definition'];
        if (!preg_match('~^(.*?\bBEGIN\b)(.*)\bEND\s*$~isD', $current, $matches)) throw new RuntimeException('Cannot isolate this trigger body.', 400);
        $prefix = $matches[1];
        $body = trim($matches[2]);
        return CatalogEdit::edit($this->pdo, $input, $object['revision'], $current, $body,
            static fn($replacement) => "$prefix\n$replacement\nEND", $drop);
    }
}
