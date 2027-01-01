<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Administrator scripts only. Never dispatch these through createObject or a native client. */
final class EnginePlans
{
    public static function review(PDO $db,array $profile,array $input): array
    {
        $pg = ($profile['driver'] ?? '')==='pgsql';
        $task = $input['task'] ?? '';
        $value = static function (string $key) use ($input): string {
            $v = $input[$key] ?? '';
            if (!is_string($v) || !preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,62}$/D',$v)) throw new RuntimeException('Use simple names up to 63 characters.',400);
            return $v;
        };
        if (!empty($profile['replicationStatus']) && $task==='subscription' && $pg) {
            $name = TableData::identifier($value('name'));
            $publication = TableData::identifier($value('publication'));
            $service = $value('service');
            $slot = $value('slot');
            if (!preg_match('/^[a-z_][a-z0-9_]*$/D',$slot)) throw new RuntimeException('Use a lowercase replication slot name.',400);
            $sql = "CREATE SUBSCRIPTION $name CONNECTION 'service=$service' PUBLICATION $publication\n".
                "  WITH (connect=false, enabled=false, create_slot=false, copy_data=false, slot_name='$slot');";
            $notes = ['Creates a disabled subscription without contacting the publisher. Configure the server-side libpq service with TLS and a dedicated login.',
                'Verify the publication, pre-created slot, WAL retention and initial data consistency. Enable and refresh the subscription separately after review.'];
        } elseif (!$pg && ($profile['driver'] ?? 'mysql')==='mysql' && $task==='replica' && !empty($profile['replicationStatus'])) {
            $version = $db->getAttribute(PDO::ATTR_SERVER_VERSION);
            if (stripos($version,'mariadb')!==false || version_compare($version,'8.0.23','<')) throw new RuntimeException('Use MySQL 8.0.23 or later for this plan.',409);
            $channel = $value('name');
            $user = $value('user');
            $host = $input['host'] ?? '';
            $port = filter_var($input['port'] ?? 0,FILTER_VALIDATE_INT);
            if (!is_string($host) || !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) || strlen($user)>32
                || $port<1 || $port>65535 || strlen($channel)>64) throw new RuntimeException('Check the source hostname, port and replication login.',400);
            $sql = "CHANGE REPLICATION SOURCE TO\n  SOURCE_HOST='$host', SOURCE_PORT=$port, SOURCE_USER='$user',\n".
                "  SOURCE_AUTO_POSITION=1, SOURCE_SSL=1, SOURCE_SSL_VERIFY_SERVER_CERT=1\nFOR CHANNEL '$channel';";
            $notes = ['Use a new channel on an isolated replica. Verify GTID mode, server IDs, matching initial data and the trusted CA.',
                'Supply credentials separately with native tools. Review channel state before starting replication.'];
        } elseif (!$pg && ($profile['driver'] ?? 'mysql')==='mysql' && $task==='definer') {
            $type = $input['kind'] ?? '';
            $name = $input['name'] ?? '';
            $account = $input['account'] ?? '';
            if (!in_array($type,['VIEW','PROCEDURE','FUNCTION','EVENT','TRIGGER'],true) || !DatabaseConnections::validIdentifier($name)
                || !is_string($account) || !preg_match('/^([A-Za-z0-9_.-]{1,32})@([A-Za-z0-9_.%:-]{1,255})$/D',$account,$parts)) {
                throw new RuntimeException('Choose a supported object and a target user@host.',400);
            }
            $object = MySqlBrowser::quote($profile['schema']).'.'.MySqlBrowser::quote($name);
            $row = $db->query("SHOW CREATE $type $object")->fetch(PDO::FETCH_ASSOC);
            $ddl = $row['SQL Original Statement'] ?? $row['Create '.ucfirst(strtolower($type))] ?? null;
            if (!$ddl || strlen($ddl)>262144) throw new RuntimeException('Check object permissions and definition size.',409);
            $id = '`(?:[^`]|\x60\x60)+`';
            $pattern = "~^(CREATE\\s+(?:ALGORITHM\\s*=\\s*\\w+\\s+)?DEFINER\\s*=\\s*)($id@$id)(?=\\s)~i";
            if (!preg_match($pattern,$ddl,$match)) throw new RuntimeException('Review the original definer with native tools.',409);
            $target = MySqlBrowser::quote($parts[1]).'@'.MySqlBrowser::quote($parts[2]);
            $sql = $match[1].$target.substr($ddl,strlen($match[0])).';';
            $notes = ["Map ".$match[2]." to $target. Review the complete source definition and qualified references before creating it in an empty isolated schema.",
                'The body and SQL SECURITY mode are unchanged. Use a native client with appropriate delimiters. Keep events disabled.'];
        } else throw new RuntimeException('This plan is unavailable for this connection.',403);
        return compact('sql','notes');
    }

    public static function partition(PDO $db,string $schema,string $table,array $fields,array $input): string
    {
        $kind = $input['partitionMode'] ?? 'key';
        $parts = $input['parts'] ?? '';
        $quote = MySqlBrowser::quote(...);
        if ($kind==='range') {
            $column = $input['field'] ?? '';
            $bounds = $input['bounds'] ?? '';
            if (!is_string($column) || !preg_match('/^(tinyint|smallint|mediumint|int|bigint)\b/i',$fields[$column]['label'] ?? '')
                || !is_string($bounds) || strlen($bounds)>1024) throw new RuntimeException('Choose an integer column and increasing range boundaries.',400);
            $items = [];
            $previous = null;
            foreach (explode(',',$bounds) as $i=>$value) {
                $limit = filter_var(trim($value),FILTER_VALIDATE_INT);
                if ($i>=63 || $limit===false || ($previous!==null && $limit<=$previous)) throw new RuntimeException('Enter up to 63 strictly increasing integers.',400);
                $items[] = "PARTITION p$i VALUES LESS THAN ($limit)";
                $previous = $limit;
            }
            $items[] = 'PARTITION pmax VALUES LESS THAN MAXVALUE';
            return 'PARTITION BY RANGE ('.$quote($column).") (\n  ".implode(",\n  ",$items)."\n)";
        }
        if ($kind!=='remove' && !in_array($parts,['2','4','8','16','32','64'],true)) throw new RuntimeException('Choose a partition count.',400);
        if ($kind==='key') {
            if (!in_array('PRI',array_column($fields,'key'),true)) throw new RuntimeException('Choose a primary-key table.',400);
            return "PARTITION BY KEY() PARTITIONS $parts";
        }
        $stmt = $db->prepare("SELECT PARTITION_METHOD AS method,COUNT(*) AS total FROM information_schema.PARTITIONS
            WHERE BINARY TABLE_SCHEMA=BINARY ? AND BINARY TABLE_NAME=BINARY ? AND PARTITION_NAME IS NOT NULL
            AND SUBPARTITION_NAME IS NULL GROUP BY PARTITION_METHOD");
        $stmt->execute([$schema,$table]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $kind==='remove') return 'REMOVE PARTITIONING';
        if ($row && in_array($row['method'],['HASH','KEY','LINEAR HASH','LINEAR KEY'],true)) {
            if ($kind==='add' && $row['total']+$parts<=8192) return "ADD PARTITION PARTITIONS $parts";
            if ($kind==='coalesce' && $row['total']>$parts) return "COALESCE PARTITION $parts";
        }
        throw new RuntimeException('Choose a compatible partition operation and count. KEY requires a primary key.',409);
    }
}
