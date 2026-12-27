<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

final class ObjectDefinition
{
    public static function edit(PDO $pdo, string $schema, string $kind, string $name, string $action, array $input): array
    {
        $object = DatabaseObjects::detail($pdo, $schema, $kind, $name);
        $qualified = MySqlBrowser::quote($schema) . '.' . MySqlBrowser::quote($name);
        $type = strtoupper($kind);
        $metadata = $pdo->query("SHOW CREATE $type $qualified")->fetch(PDO::FETCH_ASSOC);
        $key = match ($kind) { 'trigger'=>'SQL Original Statement', 'event'=>'Create Event', 'procedure'=>'Create Procedure' };
        $current = trim((string) ($metadata[$key] ?? ''));
        $body = trim((string) $object['definition']);
        if ($current === '' || $body === '' || !str_ends_with($current, $body)) {
            throw new RuntimeException('The database account could not read the complete editable definition.', 403);
        }
        $prefix = substr($current, 0, -strlen($body));
        $order = $kind === 'trigger' ? self::triggerOrder($pdo, $schema, $object) : '';
        $mode = (string) $metadata['sql_mode'];
        $collation = (string) $metadata['collation_connection'];
        $version = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $mariaReplace = preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $version, $match)
            && version_compare($match[1], '10.6.1', '>=');
        $owned = $pdo->query('SELECT CURRENT_USER()')->fetchColumn() === $object['definer'];
        $canApply = $owned && ($kind === 'event' || $mariaReplace);
        $reason = !$owned ? 'Use the object’s definer account to apply the change here.'
            : 'This server requires a drop and recreate. Copy the reviewed SQL for a planned replacement.';
        $revision = hash('sha256', serialize([$schema, $kind, $name, $object['revision'], $current, $order, $mode, $collation]));
        if ($action === 'editDefinition') return compact('current', 'body', 'revision', 'canApply', 'reason');
        if (($input['revision'] ?? null) !== $revision) self::stale();
        $newBody = $input['definition'] ?? null;
        if (!is_string($newBody) || strlen($newBody) > 262144 || str_contains($newBody, "\0") || preg_match('//u', $newBody) !== 1
            || trim($newBody) === '' || trim($newBody) === $body) {
            throw new RuntimeException('Enter a changed SQL body of up to 256 KiB.', 400);
        }
        $newBody = trim($newBody);
        $proposed = $prefix . $newBody;
        $create = $order === '' ? $proposed : $prefix . $order . ' ' . $newBody;
        if ($kind === 'event') {
            $at = strrpos($object['definer'], '@');
            $definer = $at === false ? 'CURRENT_USER' : MySqlBrowser::quote(substr($object['definer'], 0, $at))
                . '@' . MySqlBrowser::quote(substr($object['definer'], $at + 1));
            $command = "ALTER DEFINER = $definer EVENT $qualified DO $newBody";
        } else {
            $command = $mariaReplace ? preg_replace('/^CREATE\b/i', 'CREATE OR REPLACE', $create, 1) : $create;
        }
        $preview = hash('sha256', serialize([$revision, $newBody, $command]));
        $quotedSchema = MySqlBrowser::quote($schema);
        $settings = ['sql_mode'=>$mode, 'collation_connection'=>$collation];
        if ($kind === 'event') $settings['time_zone'] = $object['time_zone'];
        if ($action === 'previewDefinition') {
            $statements = ["USE $quotedSchema"];
            foreach ($settings as $setting => $value) {
                $statements[] = "SET @filemagician_$setting = @@SESSION.$setting";
                $statements[] = "SET SESSION $setting = " . $pdo->quote($value);
            }
            if ($kind !== 'event' && !$mariaReplace) $statements[] = "DROP $type $qualified";
            $statements[] = $command;
            foreach (array_keys($settings) as $setting) $statements[] = "SET SESSION $setting = @filemagician_$setting";
            return compact('current', 'proposed', 'revision', 'preview', 'canApply', 'reason') + ['script'=>self::script($statements)];
        }
        if ($action !== 'applyDefinition' || !$canApply) throw new RuntimeException($reason, 403);
        if (($input['preview'] ?? null) !== $preview) self::stale();
        $pdo->exec("USE $quotedSchema");
        $options = $pdo->prepare('SET SESSION sql_mode = ?, collation_connection = ?, lock_wait_timeout = 8');
        $options->execute([$mode, $collation]);
        if ($kind === 'event') {
            $timeZone = $pdo->prepare('SET SESSION time_zone = ?');
            $timeZone->execute([$object['time_zone']]);
        }
        // The chosen server command replaces one known object and never runs the body.
        $pdo->exec($command);
        return ['updated'=>true];
    }

    private static function triggerOrder(PDO $pdo, string $schema, array $object): string
    {
        $query = $pdo->prepare('SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS WHERE BINARY TRIGGER_SCHEMA = BINARY ?
            AND BINARY EVENT_OBJECT_TABLE = BINARY ? AND ACTION_TIMING = ? AND EVENT_MANIPULATION = ? ORDER BY ACTION_ORDER');
        $query->execute([$schema, $object['table_name'], $object['timing'], $object['operation']]);
        $names = $query->fetchAll(PDO::FETCH_COLUMN);
        $index = array_search($object['name'], $names, true);
        if ($index === false || count($names) < 2) return '';
        return $index ? ' FOLLOWS ' . MySqlBrowser::quote($names[$index - 1]) : ' PRECEDES ' . MySqlBrowser::quote($names[1]);
    }

    private static function script(array $statements): string
    {
        $sql = implode("\n", $statements);
        do { $delimiter = '//fm' . bin2hex(random_bytes(6)); } while (str_contains($sql, $delimiter));
        return "DELIMITER $delimiter\n" . implode("$delimiter\n", $statements) . "$delimiter\nDELIMITER ;";
    }

    private static function stale(): never
    {
        throw new RuntimeException('The definition or preview changed. Reopen the editor and review the SQL again.', 409);
    }
}
