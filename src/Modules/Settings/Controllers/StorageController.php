<?php
declare(strict_types=1);

namespace FileMagician\Modules\Settings\Controllers;

use FileMagician\Core\Configuration\Config;
use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Configuration\SettingsRepository;
use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\SqliteStore;
use FileMagician\Core\Storage\UserDatabase;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\DTOs\FormSite;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use PDO;
use RuntimeException;

/** Allow only known stores. Never take a database path or SQL identifier from the client. */
final class StorageController
{
    private const GROUPS = [
        'system'=>['Activity'=>['activity_logs'], 'Sessions'=>['sessions'], 'Settings'=>['settings','schema_migrations']],
        'users'=>['Account'=>['accounts'], 'Bookmarks'=>['bookmarks'], 'Recent files'=>['recent_files'], 'History index'=>['history'], 'Settings'=>['settings']],
        'mail'=>['Forms'=>['entries','intake','submission_limits','reply_limits'], 'Conversations'=>['mail_threads'],
            'Delivery'=>['mail_jobs','mail_content'], 'Templates'=>['templates','template_versions'],
            'Audience'=>['subscribers','subscription_links','signup_policies','suppressions','campaigns'], 'Settings'=>['settings']],
    ];

    public static function dispatch(): never
    {
        session_write_close();
        header('Cache-Control: no-store');
        respond(static function () {
            $role = $_GET['database'] ?? '';
            $folder = $_GET['folder'] ?? '';
            if (Projects::managed() && Projects::id() === null) throw new RuntimeException('Open a project first.', 403);
            $writable = Projects::mode() !== 'readonly';
            $post = $_SERVER['REQUEST_METHOD'] === 'POST';
            if ($post && !$writable) throw new RuntimeException('This project is read-only.', 403);
            if ($post && ($_POST['action'] ?? '') === 'timezone') {
                if (getenv('FM_TIMEZONE') !== false || isset(Config::load()['FM_TIMEZONE'])) {
                    throw new RuntimeException('The server manages the time zone.', 403);
                }
                $timezone = $_POST['timezone'] ?? '';
                if (!is_string($timezone) || !in_array($timezone, timezone_identifiers_list(), true)) {
                    throw new RuntimeException('Choose a valid time zone.', 400);
                }
                SettingsRepository::save('config.settings', compact('timezone'));
                Database::log('storage', 'system', detail:'timezone');
                return ['notice'=>'Time zone saved. Reload to apply it.'];
            }
            if (!is_string($role) || !isset(self::GROUPS[$role]) || !is_string($folder)) {
                throw new RuntimeException('Choose a storage database.', 400);
            }
            $directory = '';
            if ($role === 'mail') {
                $directory = (new FormSite(workspace()->path($folder), false))->directory;
                if (!is_file($directory . '/' . SiteDatabase::FILE)) {
                    throw new RuntimeException('No mail database here. Choose an existing site or open Mail for this folder first.', 404);
                }
                $db = SiteDatabase::open($directory);
            } else {
                $system = Database::open();
                $db = $role === 'users' ? $system?->users() : $system;
                if (!$db) throw new RuntimeException('Database unavailable. Check PDO SQLite, FM_SQLITE and private storage.', 503);
            }
            $notice = '';
            if ($post) {
                $action = $_POST['action'] ?? '';
                switch ($action) {
                    case 'check':
                        $db->check();
                        $notice = 'Integrity and foreign key checks passed.';
                        break;
                    case 'backup':
                        $notice = 'Saved a private snapshot beside the database as ' . basename($db->backup());
                        break;
                    case 'compact':
                        $db->compact();
                        $notice = 'Database compacted.';
                        break;
                    case 'cleanup':
                        $removed = $db instanceof SiteDatabase ? (new DeliveryQueue($directory))->prune() : $db->prune();
                        $notice = "Cleanup complete. Removed $removed expired records.";
                        break;
                    case 'retention':
                        self::save($db, $directory);
                        $notice = 'Retention saved. Changes apply at the next cleanup.';
                        break;
                    default:
                        throw new RuntimeException('Unknown storage action.', 400);
                }
                Database::log('storage', $role, detail:$action);
            }
            return $db->transaction(static fn() => self::report($db, $role), write:false) + compact('writable','notice');
        });
    }

    private static function days(string $key, int $min = 1, int $max = 365): int
    {
        $value = $_POST[$key] ?? null;
        $days = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($days === false || $days < $min || $days > $max) throw new RuntimeException("Choose {$min}–{$max} days.", 400);
        return $days;
    }

    private static function save(SqliteStore $db, string $directory): void
    {
        if ($db instanceof SiteDatabase) {
            Connections::saveRetention($directory, self::days('retention'), self::days('captureDays'), self::days('submissionDays',0,3650));
            return;
        }
        $values = $db instanceof Database
            ? ['retention'=>self::days('retention'),'errorDays'=>self::days('errorDays'),'loginDays'=>self::days('loginDays')]
            : ['recentDays'=>self::days('recentDays',0,3650)];
        $db->transaction(static function () use ($db, $values) {
            foreach ($values as $key=>$days) $db->run('INSERT OR REPLACE INTO settings VALUES(?,?)', [$key,$days]);
        });
    }

    /** Sample at most 128 rows per table when SQLite lacks the optional dbstat module. */
    private static function estimate(SqliteStore $db, string $table, int $count): int
    {
        if (!$count) return 0;
        $fields = [];
        foreach ($db->run("PRAGMA table_info($table)") as $column) {
            $name = '"' . str_replace('"', '""', $column['name']) . '"';
            $fields[] = $column['type'] === 'INTEGER' ? '8' : "coalesce(length(cast($name AS BLOB)),0)";
        }
        $row = implode('+', $fields);
        return (int)round($count * $db->value("SELECT avg(bytes) FROM (SELECT $row AS bytes FROM $table LIMIT 128)"));
    }

    private static function report(SqliteStore $db, string $role): array
    {
        $sizes = null;
        // dbstat is optional in shared-host SQLite builds. Counts remain available without it.
        if ($db->value("SELECT sqlite_compileoption_used('ENABLE_DBSTAT_VTAB')")) {
            $sizes = $db->run('SELECT m.tbl_name, sum(d.pgsize) FROM dbstat d
                JOIN sqlite_master m ON m.name=d.name GROUP BY m.tbl_name')->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        $groups = [];
        foreach (self::GROUPS[$role] as $name=>$tables) {
            $count = $bytes = 0;
            foreach ($tables as $table) {
                $rows = (int)$db->value("SELECT count(*) FROM $table");
                $count += $rows;
                $bytes += $sizes === null ? self::estimate($db, $table, $rows) : ($sizes[$table] ?? 0);
            }
            $groups[] = compact('name','count','bytes');
        }
        if ($db instanceof SiteDatabase) {
            $settings = $db->get('settings','settings') ?? [];
            $days = ['retention'=>$settings['retention'] ?? 30,'captureDays'=>$settings['captureDays'] ?? 7,
                'submissionDays'=>$settings['submissionDays'] ?? 0];
            $last = $db->get('settings','cleanup')['at'] ?? 0;
        } else {
            $days = $db instanceof UserDatabase ? ['recentDays'=>$db->recentDays()] :
                ['retention'=>$db->retention(),'loginDays'=>$db->retention('loginDays'),'errorDays'=>$db->retention('errorDays')];
            $last = (int)$db->value("SELECT value FROM settings WHERE name='lastCleanup'");
        }
        return ['estimated'=>$sizes === null,'file'=>$db::FILE,'version'=>$db::VERSION,'bytes'=>$db->bytes(),
            'free'=>$db->value('PRAGMA freelist_count')*$db->value('PRAGMA page_size')] + compact('groups','days','last');
    }
}
