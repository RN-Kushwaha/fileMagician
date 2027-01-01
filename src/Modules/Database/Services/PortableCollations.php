<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Portable metadata is untrusted. Emit only known names resolved on this destination. */
final class PortableCollations
{
    private array $mysql = [];
    private string $locale = '';

    public function __construct(PDO $pdo,private readonly string $driver)
    {
        if ($driver==='mysql') {
            // MariaDB exposes the charset-qualified name for shared UCA collations separately.
            foreach ($pdo->query('SELECT * FROM information_schema.COLLATION_CHARACTER_SET_APPLICABILITY LIMIT 4096') as $row) {
                $this->mysql[$row['FULL_COLLATION_NAME'] ?? $row['COLLATION_NAME']] = $row['CHARACTER_SET_NAME'];
            }
        } elseif ($driver==='pgsql') {
            $this->locale = $pdo->query("SELECT json_build_array(encoding,datcollate,datctype,
                to_jsonb(d)->>'datlocprovider',to_jsonb(d)->>'datlocale',to_jsonb(d)->>'daticulocale',
                to_jsonb(d)->>'daticurules',to_jsonb(d)->>'datcollversion')::text
                FROM pg_catalog.pg_database d WHERE datname=current_database()")->fetchColumn();
        }
    }

    /** Only the built-in SQLite comparisons can be reproduced without external code. */
    private static function sqlite(mixed $ddl,array $names): array
    {
        if (!is_string($ddl) || strlen($ddl)>131072) return [];
        try { [$parts,$tail] = SqliteRebuild::parts($ddl); }
        catch (RuntimeException) { return []; }
        if (trim($tail)!==')') return [];
        $result = [];
        foreach ($parts as $i=>$part) {
            if (!isset($names[$i])) {
                if (stripos($part,'COLLATE')!==false) return [];
                continue;
            }
            $name = $names[$i];
            $plain = preg_quote($name,'~');
            $quoted = preg_quote(TableData::identifier($name),'~');
            if (!preg_match("~^\\s*(?:$quoted|$plain|\\[$plain\\]|\\x60$plain\\x60)\\s+~i",$part,$match)) continue;
            // Mask literals and identifiers so quoted defaults cannot supply a COLLATE clause.
            $body = preg_replace_callback(<<<'REGEX'
~'(?:[^']++|'')*+'|"(?:[^"]++|"")*+"|\x60(?:[^\x60]++|\x60\x60)*+\x60|\[[^\]]*\]~
REGEX,static fn($m)=>in_array($key=strtoupper(substr($m[0],1,-1)),['BINARY','NOCASE','RTRIM'],true) ? " $key " : ' ? ',
                substr($part,strlen($match[0])));
            if ($body===null) continue;
            $count = preg_match_all('/\bCOLLATE\b/i',$body);
            if ($count===0) $result[$name] = 'BINARY';
            elseif ($count===1 && preg_match('/\bCOLLATE\s+(BINARY|NOCASE|RTRIM)(?=\s|$)/i',$body,$collation)) {
                $result[$name] = strtoupper($collation[1]);
            }
        }
        return $result;
    }

    public function capture(array $structure): array
    {
        $fields = $structure['columns'];
        if ($this->driver==='sqlite') {
            $values = self::sqlite($structure['ddl'],array_column($fields,'name'));
            foreach ($structure['indexes'] as $index) {
                foreach ($index['columns'] as $part) {
                    $name = $part['name'];
                    if (isset($part['collation']) && strtoupper($part['collation'])!==($values[$name] ?? null)) unset($values[$name]);
                }
            }
            return $values;
        }
        $values = [];
        foreach ($fields as $field) {
            $value = $field['collation'];
            if ($this->driver==='pgsql' && $value!==null) {
                if (!$field['catalogCollation']) $value = false;
                elseif ($value==='default') $value = 'default:'.$this->locale;
            }
            $values[$field['name']] = $value;
        }
        return $values;
    }

    public function resolve(string $table,array $model,mixed $ddl): array
    {
        $saved = $model['collations'] ?? [];
        $sqlite = $this->driver==='sqlite' ? self::sqlite($ddl,array_column($model['columns'],0)) : [];
        // Older SHOW CREATE output can prove an explicit column choice. Never infer server defaults.
        $legacy = $this->driver==='mysql' && !array_key_exists('collations',$model) && is_string($ddl)
            && strlen($ddl)<=262144 && !str_contains($ddl,'/*') ? explode("\n",$ddl,130) : [];
        $sql = [];
        foreach ($model['columns'] as $i=>[$name,$type]) {
            $value = $saved[$name] ?? null;
            if ($legacy && isset($legacy[$i+1])) {
                $prefix = MySqlBrowser::quote($name).' '.$type.' ';
                $line = ltrim($legacy[$i+1]);
                if (str_starts_with($line,$prefix)
                    && preg_match('/^(?:CHARACTER SET (\w+) )?COLLATE (\w+)(?: |,|$)/iD',substr($line,strlen($prefix)),$match)
                    && ($match[1]==='' || ($this->mysql[$match[2]] ?? null)===$match[1])) {
                    $value = $match[2];
                }
            }
            $clause = null;
            if ($this->driver==='sqlite') {
                $actual = $sqlite[$name] ?? null;
                if ($actual && (!array_key_exists('collations',$model) || $value===$actual)) {
                    $clause = $actual==='BINARY' ? '' : " COLLATE $actual";
                }
            } elseif (!preg_match('/^(?:(?:tiny|medium|long)?text|char|character(?: varying)?|varchar)\b/i',$type)) {
                if ($value===null) $clause = '';
            } elseif ($this->driver==='pgsql') {
                if ($value==='default:'.$this->locale) $clause = '';
                elseif (in_array($value,['C','POSIX'],true)) $clause = ' COLLATE pg_catalog.'.TableData::identifier($value);
            } elseif (is_string($value) && isset($this->mysql[$value])) {
                $clause = ' CHARACTER SET '.MySqlBrowser::quote($this->mysql[$value]).' COLLATE '.MySqlBrowser::quote($value);
            }
            if ($clause===null) {
                throw new RuntimeException("Cannot confirm the collation for $table.$name. Use native recovery or import into matching tables.",400);
            }
            $sql[$name] = $clause;
        }
        return $sql;
    }
}
