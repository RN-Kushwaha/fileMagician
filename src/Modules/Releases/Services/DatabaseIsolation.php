<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Services;

/** Compare literal configuration locally. Never load application code or connect to a database. */
final class DatabaseIsolation
{
    public static function check(string $live, string $stage): array
    {
        $current = self::targets($live);
        $draft = self::targets($stage);
        if (array_intersect($current,$draft)) {
            return ['risk'=>true,'message'=>'Staging and live appear to share a database target. Set separate staging credentials and storage before running code.'];
        }
        if (!$draft) {
            return ['risk'=>false,'message'=>'No staging database target could be read. Check inherited settings and credentials before running staging code.'];
        }
        if (!$current) {
            return ['risk'=>false,'message'=>'No live database target could be read. Verify the effective configuration and grants for both environments.'];
        }
        return ['risk'=>false,'message'=>'No matching literal database target was found. Aliases, runtime settings and access permissions remain unverified.'];
    }

    private static function target(string $host, string $name): string
    {
        if ($host !== '::1') $host = preg_replace('/:\d+$/D','',$host);
        $host = rtrim($host,'.');
        if (in_array($host,['127.0.0.1','[::1]','::1'],true)) $host = 'localhost';
        return $host . '/' . strtolower(rawurldecode(trim($name,'/')));
    }

    private static function targets(string $root): array
    {
        $targets = [];
        foreach (['.env','.env.local','.env.production','.env.staging','.env.testing','.env.development','wp-config.php','config.php','database.php','db.php'] as $name) {
            $file = "$root/$name";
            if (!is_file($file) || realpath($file) !== $file || @fileperms($file) === false) continue;
            $stat = @lstat($file);
            if (!$stat || $stat['nlink'] !== 1 || $stat['size'] > 65536 || $stat['dev'] !== stat($root)['dev']) continue;
            $data = @file_get_contents($file,false,null,0,65537);
            if (!$data || strlen($data)>65536) continue;
            $values = [];
            $pattern = str_ends_with($name,'.php')
                ? '~(?:^|<\?php|;)\s*define\s*\(\s*["\x27](DB_HOST|DB_NAME)["\x27]\s*,\s*(["\x27][^"\x27\r\n]+["\x27])\s*\)~im'
                : '~^[ \t]*(?:export[ \t]+)?(DB_HOST|DB_NAME|DB_DATABASE|DATABASE_URL|DB_URL)[ \t]*=[ \t]*("[^"\r\n]+"|\x27[^\x27\r\n]+\x27|[^\s#]+)~im';
            preg_match_all($pattern,$data,$matches,PREG_SET_ORDER);
            foreach ($matches as $match) {
                $value = trim($match[2],"'\"");
                if ($value !== '' && !str_contains($value,'$')) $values[strtoupper($match[1])] = strtolower($value);
            }
            $db = $values['DB_DATABASE'] ?? $values['DB_NAME'] ?? '';
            if ($db !== '') $targets[] = self::target($values['DB_HOST'] ?? 'localhost',$db);
            foreach (['DATABASE_URL','DB_URL'] as $key) {
                $parts = parse_url($values[$key] ?? '');
                if (isset($parts['host'],$parts['path'])) $targets[] = self::target($parts['host'],$parts['path']);
            }
        }
        return $targets;
    }
}
