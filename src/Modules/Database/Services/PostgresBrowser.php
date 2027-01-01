<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class PostgresBrowser extends RelationalBrowser
{
    public static function profile(#[\SensitiveParameter] array $input, bool $environment = false): array
    {
        $profile = DatabaseConnections::serverProfile($input, $environment, 5432);
        $namespace = $input['namespace'] ?? 'public';
        if (!DatabaseConnections::validIdentifier($namespace) || strlen($namespace) > 63
            || preg_match('/^(pg_|information_schema$)/i', $namespace)
            || !preg_match('/^[a-zA-Z0-9_.-]{1,63}$/D', $profile['schema'])
            || in_array($profile['schema'], ['template0','template1'], true)) {
            throw new RuntimeException('Enter a PostgreSQL database name and a non-system schema.', 400);
        }
        return ['driver'=>'pgsql','namespace'=>$namespace] + $profile;
    }

    protected function connect(#[\SensitiveParameter] array $profile, bool $write, int $timeout): PDO
    {
        $ca = DatabaseConnections::certificate($profile);
        if ($ca !== null && preg_match('/[;\'\\\\\x00-\x1f]/', $ca)) throw new RuntimeException('Invalid CA path.', 400);
        $ssl = $ca === null ? 'sslmode=prefer' : "sslmode=verify-full;sslrootcert='$ca'";
        $dsn = 'pgsql:host=' . $profile['host'] . ';port=' . $profile['port'] . ';dbname=' . $profile['schema']
            . ';connect_timeout=4;client_encoding=UTF8;' . $ssl;
        $pdo = new PDO($dsn, $profile['user'], $profile['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_STRINGIFY_FETCHES=>true]);
        $pdo->exec("SET search_path=pg_catalog; SET standard_conforming_strings=on; SET lock_timeout='5s'; SET statement_timeout=" . ($timeout * 1000));
        if ((int)$pdo->query('SHOW server_version_num')->fetchColumn() < 120000) throw new RuntimeException('PostgreSQL 12 or newer is required.', 503);
        $check = $pdo->prepare("SELECT 1 FROM pg_namespace WHERE nspname=? AND has_schema_privilege(oid,'USAGE')");
        $check->execute([$this->schema]);
        if (!$check->fetchColumn()) throw new RuntimeException('Schema is missing or inaccessible.', 404);
        return $pdo;
    }

    private const TABLES = " FROM pg_class t JOIN pg_namespace n ON n.oid=t.relnamespace
        WHERE n.nspname=? AND t.relkind IN ('r','p') AND has_table_privilege(t.oid, 'SELECT')";

    protected function tables(int $limit): array
    {
        return array_column($this->fetch('SELECT t.relname' . self::TABLES . " ORDER BY t.relname LIMIT $limit", [$this->schema]), 'relname');
    }

    private function fields(string $ids, array $params, int $limit): array
    {
        return $this->fetch("SELECT a.attrelid AS rel, a.attname AS name,format_type(a.atttypid,a.atttypmod) AS label,
            typ.typname AS type, a.attnotnull::int AS required, a.attidentity AS identity_kind, a.attgenerated AS generated,
            pg_get_expr(d.adbin,d.adrelid) AS expr, col_description(a.attrelid,a.attnum) AS comment, co.collname AS collation,
            (co.collnamespace='pg_catalog'::regnamespace)::int AS catalog_collation,
            CASE WHEN array_position(pk.indkey::smallint[],a.attnum) < pk.indnkeyatts
                THEN array_position(pk.indkey::smallint[],a.attnum) + 1 END AS pk
            FROM pg_attribute a JOIN pg_type typ ON typ.oid=a.atttypid
            LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum
            LEFT JOIN pg_collation co ON co.oid=a.attcollation
            LEFT JOIN pg_index pk ON pk.indrelid=a.attrelid AND pk.indisprimary AND a.attnum=ANY(pk.indkey)
            WHERE a.attrelid IN ($ids) AND a.attnum>0 AND NOT a.attisdropped ORDER BY a.attrelid,a.attnum LIMIT $limit", $params);
    }

    private function references(string $ids, array $params, int $limit): array
    {
        return $this->fetch("SELECT c.conrelid AS rel,c.conname AS name,r.relname AS target,n.nspname AS scope,
            a.attname AS source,b.attname AS destination FROM pg_constraint c
            JOIN pg_class r ON r.oid=c.confrelid JOIN pg_namespace n ON n.oid=r.relnamespace
            CROSS JOIN LATERAL generate_subscripts(c.conkey,1) s(i)
            JOIN pg_attribute a ON a.attrelid=c.conrelid AND a.attnum=c.conkey[s.i]
            JOIN pg_attribute b ON b.attrelid=c.confrelid AND b.attnum=c.confkey[s.i]
            WHERE c.contype='f' AND c.conrelid IN ($ids) ORDER BY c.conrelid,c.conname,s.i LIMIT $limit", $params);
    }

    /** Batch catalog calls so rendering an ER diagram does not need per-table network trips. */
    protected function diagram(): array
    {
        $list = $this->fetch('SELECT t.oid,t.relname' . self::TABLES . ' ORDER BY t.relname LIMIT 121', [$this->schema]);
        $truncated = count($list) > 120;
        $tables = $relationships = $visible = [];
        foreach (array_slice($list, 0, 120) as $row) $tables[$row['oid']] = ['name'=>$row['relname'],'columns'=>[]];
        if ($tables) {
            $params = array_keys($tables);
            $ids = implode(',', array_fill(0,count($params),'?'));
            foreach ($this->fields($ids, $params, 6001) as $i=>$f) {
                if ($i === 6000) { $truncated = true; break; }
                $table = $tables[$f['rel']]['name'];
                $visible[$table][$f['name']] = true;
                $tables[$f['rel']]['columns'][] = ['name'=>$f['name'],'type'=>$f['label'],'primary'=>(bool)$f['pk'],'nullable'=>!$f['required']];
            }
            foreach ($this->references($ids, $params, 3001) as $i=>$fk) {
                if ($i === 3000) { $truncated = true; break; }
                $from = $tables[$fk['rel']]['name'];
                if ($fk['scope'] !== $this->schema || !isset($visible[$from][$fk['source']],$visible[$fk['target']][$fk['destination']])) continue;
                $key = $fk['rel'] . ':' . $fk['name'];
                $relationships[$key] ??= ['name'=>$fk['name'],'from'=>$from,'to'=>$fk['target'],'columns'=>[]];
                $relationships[$key]['columns'][] = [$fk['source'],$fk['destination']];
            }
        }
        return ['schema'=>$this->schema,'tables'=>array_values($tables),'relationships'=>array_values($relationships),'truncated'=>$truncated];
    }

    protected function structure(string $name): array
    {
        $oid = $this->fetch('SELECT t.oid' . self::TABLES . ' AND t.relname=?', [$this->schema,$name])[0]['oid'] ?? null;
        if (!$oid) throw new RuntimeException('Table unavailable in this PostgreSQL schema.', 404);
        $indexes = $keys = $foreignKeys = $columns = $parts = $other = [];
        $rows = $this->fetch("SELECT i.relname AS name, am.amname AS type, x.indisunique::int AS uniq,x.indisprimary::int AS pk,
            c.conname AS constraint_name, a.attname AS column_name,pg_get_indexdef(i.oid,s.i,true) AS expr,
            pg_get_indexdef(i.oid) AS ddl, (x.indoption[s.i-1] & 1) AS descending,
            (x.indpred IS NULL AND x.indexprs IS NULL AND x.indnatts=x.indnkeyatts AND x.indisvalid AND x.indcollation[s.i-1]=a.attcollation)::int AS simple
            FROM pg_index x JOIN pg_class i ON i.oid=x.indexrelid JOIN pg_am am ON am.oid=i.relam
            LEFT JOIN pg_constraint c ON c.conindid=i.oid AND c.conrelid=x.indrelid AND c.contype IN ('p','u','x')
            CROSS JOIN LATERAL generate_series(1,x.indnkeyatts) s(i)
            LEFT JOIN pg_attribute a ON a.attrelid=x.indrelid AND a.attnum=x.indkey[s.i-1]
            WHERE x.indrelid=? ORDER BY i.relname,s.i LIMIT 4097", [$oid]);
        if (count($rows) > 4096) throw new RuntimeException('Too many index columns.', 413);
        foreach ($rows as $entry) {
            $key = $entry['name'];
            $indexes[$key] ??= ['name'=>$key,'unique'=>(bool)$entry['uniq'],'primary'=>(bool)$entry['pk'],
                'type'=>$entry['type'],'constraint'=>$entry['constraint_name'],'simple'=>(bool)$entry['simple'],'columns'=>[]];
            $indexes[$key]['columns'][] = ['name'=>$entry['column_name'] ?? $entry['expr'],'prefix'=>null,'descending'=>(bool)$entry['descending']];
            if ($entry['column_name'] !== null) $keys[$entry['column_name']] = $entry['uniq'] ? 'UNI' : 'MUL';
            if (!$entry['constraint_name']) $other[$key] = $entry['ddl'];
        }
        foreach ($this->fields('?', [$oid], 1600) as $f) {
            $primary = (int)$f['pk'];
            $generated = $f['generated'] !== '';
            $auto = $f['identity_kind'] !== '' || str_starts_with((string)$f['expr'], 'nextval(');
            $extra = $generated ? 'generated' : ($auto ? 'identity' : '');
            $type = match ($f['type']) { 'bpchar'=>'char',default=>$f['type'] };
            $columns[] = compact('primary','auto','generated','extra','type') + ['name'=>$f['name'],'label'=>$f['label'],
                'nullable'=>!$f['required'],'key'=>$primary ? 'PRI' : ($keys[$f['name']] ?? ''),
                'default'=>$generated ? null : $f['expr'],'collation'=>$f['collation'],'catalogCollation'=>(bool)$f['catalog_collation'],'comment'=>$f['comment'] ?? ''];
            $suffix = match (true) {
                $generated => ' GENERATED ALWAYS AS (' . $f['expr'] . ')' . ($f['generated'] === 'v' ? ' VIRTUAL' : ' STORED'),
                $f['identity_kind'] !== '' => ' GENERATED ' . ($f['identity_kind']==='a' ? 'ALWAYS' : 'BY DEFAULT') . ' AS IDENTITY',
                $f['expr'] !== null => ' DEFAULT ' . $f['expr'], default => '',
            };
            $parts[] = self::quote($f['name']) . ' ' . $f['label'] . $suffix . ($f['required'] ? ' NOT NULL' : '');
        }
        foreach ($this->fetch("SELECT conname,pg_get_constraintdef(oid) AS ddl FROM pg_constraint
            WHERE conrelid=? AND contype IN ('p','u','c','f','x') ORDER BY conname", [$oid]) as $constraint) {
            $parts[] = 'CONSTRAINT ' . self::quote($constraint['conname']) . ' ' . $constraint['ddl'];
        }
        foreach ($this->references('?', [$oid], 3001) as $fk) {
            $key = $fk['name'];
            $foreignKeys[$key] ??= ['name'=>$key,'schema'=>$fk['scope'],'table'=>$fk['target'],'columns'=>[]];
            $foreignKeys[$key]['columns'][] = [$fk['source'],$fk['destination']];
        }
        $ddl = 'CREATE TABLE ' . $this->qualified($name) . " (\n  " . implode(",\n  ",$parts) . "\n);";
        foreach ($other as $sql) $ddl .= "\n$sql;";
        $revision = hash('sha256', serialize([$oid,$ddl,$columns,$indexes]));
        return compact('columns','ddl','revision') + ['schema'=>$this->schema,'table'=>$name,'driver'=>'pgsql',
            'indexes'=>array_values($indexes),'foreignKeys'=>array_values($foreignKeys),
            'columnTypes'=>['INT','BIGINT','DECIMAL(10,2)','VARCHAR(255)','TEXT','DATE','TIMESTAMP','TIMESTAMPTZ','BOOLEAN','JSON','JSONB','UUID','BYTEA']];
    }

    protected function objects(string $operation, array $input): array
    {
        return PostgresObjects::dispatch($this->pdo, $this->schema, $operation, $input);
    }
}
