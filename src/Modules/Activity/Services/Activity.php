<?php
declare(strict_types=1);

namespace FileMagician\Modules\Activity\Services;

use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\State;
use FileMagician\Modules\Auth\Services\AttemptLimiter;
use FileMagician\Modules\Files\Services\Workspace;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    http_response_code(404);
    exit;
}

final class Activity
{
    private const PAGE = 30;
    private readonly ?Database $db;

    public function __construct(private Workspace $fs)
    {
        $this->db = $fs->storage->db;
    }

    /** Only offer indexed activity sections when the optional database is available. */
    public static function sections(bool $indexed): array
    {
        $sections = [
            'history'=>'History', 'versions'=>'Versions', 'trash'=>'Trash',
            'changes'=>'Recent changes', 'recent'=>'Recent files', 'bookmarks'=>'Bookmarks',
        ];
        if (!$indexed) return $sections;
        return ['activity'=>'Activity', 'errors'=>'Errors', 'security'=>'Sign-ins', 'sessions'=>'Sessions']
            + $sections + ['storage'=>'Storage & account'];
    }

    /** Maintain frequently used paths separately from immutable activity records. */
    public function track(string $action, string $path, string $target = ''): void
    {
        if (!$this->db) return;
        Database::log($action, $path, 200, $target);
        if (!in_array($action, ['open','move','rename','delete'], true)) return;
        $db = $this->db->users();
        if (!$db) return;
        try {
            if ($action === 'open') {
                if ((int)$db->value("SELECT value FROM settings WHERE name='lastCleanup'") < time()-86400) $db->prune();
                $db->transaction(function () use ($db, $path) {
                    $db->run('INSERT OR REPLACE INTO recent_files VALUES(?,?,?)', [$db->scope, $path, time()]);
                    $db->run('DELETE FROM recent_files WHERE rowid IN (SELECT rowid FROM recent_files WHERE scope=? ORDER BY rowid DESC LIMIT -1 OFFSET 100)', [$db->scope]);
                });
            } else {
                $db->transaction(function () use ($db, $path, $target) {
                    foreach (['recent_files', 'bookmarks'] as $table) {
                        $where = "scope=? AND (path=? OR substr(path,1,length(?)+1)=? || '/')";
                        $args = [$db->scope, $path, $path, $path];
                        if ($target === '') $db->run("DELETE FROM $table WHERE $where", $args);
                        else $db->run("UPDATE OR REPLACE $table SET path=? || substr(path,length(?)+1) WHERE $where", [$target, $path, ...$args]);
                    }
                });
            }
        } catch (Throwable $e) {
            error_log($e->getMessage());
        }
    }

    private function fileHistory(string $section, string $search, array $dates, int $page, string $sort, string $direction): array
    {
        $action = match ($section) {
            'history' => null, 'versions' => 'save', 'trash' => 'delete',
            default => throw new RuntimeException('This view requires SQLite.', 503),
        };
        $rows = [];
        foreach ($this->fs->storage->historyRows() as $row) {
            if ($action !== null && $row['action'] !== $action) continue;
            if (isset($dates['from']) && $row['at'] < $dates['from']) continue;
            if (isset($dates['until']) && $row['at'] >= $dates['until']) continue;
            if ($search !== '' && stripos($row['path'], $search) === false) continue;
            $rows[] = $row;
        }
        usort($rows, static function ($a, $b) use ($sort, $direction) {
            $comparison = $sort === 'at' ? $a['at'] <=> $b['at'] : strcasecmp($a[$sort], $b[$sort]);
            return ($direction === 'asc' ? $comparison : -$comparison) ?: ($b['at'] <=> $a['at']) ?: strcmp($b['id'], $a['id']);
        });
        $more = count($rows) > ($page + 1) * self::PAGE;
        $rows = array_slice($rows, $page * self::PAGE, self::PAGE);
        return compact('rows', 'page', 'more');
    }

    public function browse(array $query): array
    {
        $db = $this->db;
        $section = $query['section'] ?? ($db ? 'activity' : 'history');
        $search = $query['q'] ?? '';
        $page = filter_var($query['page'] ?? 0, FILTER_VALIDATE_INT);
        if (!is_string($section) || !is_string($query['action'] ?? '') || !is_string($query['id'] ?? '')
            || !is_string($search) || strlen($search) > 256 || $page === false || $page < 0 || $page > 10000) {
            throw new RuntimeException('Invalid search or page.', 400);
        }
        if ($section === 'compare') return $this->fs->storage->compare($this->fs, $query['id'] ?? '');
        $dates = [];
        foreach (['from','until'] as $key) {
            if (!isset($query[$key]) || $query[$key] === '') continue;
            $dates[$key] = filter_var($query[$key], FILTER_VALIDATE_INT);
            if ($dates[$key] === false) throw new RuntimeException('Invalid date.', 400);
        }
        $sortable = match ($section) {
            'activity', 'errors', 'security' => ['path', 'action', 'status', 'at', 'ip'],
            'sessions' => ['device', 'started', 'at', 'ip'],
            'history' => ['path', 'action', 'at'],
            default => ['path', 'at'],
        };
        $sort = $query['sort'] ?? 'at';
        $direction = $query['direction'] ?? 'desc';
        if (!in_array($sort, $sortable, true) || !in_array($direction, ['asc', 'desc'], true)) {
            throw new RuntimeException('Invalid sort column or direction.', 400);
        }
        if ($section === 'changes') {
            $rows = (new \FileMagician\Modules\Images\Repositories\ImageEdits($this->fs))->recent();
            $rows = array_values(array_filter($rows, static fn(array $row): bool =>
                ($search === '' || stripos($row['path'], $search) !== false)
                && (!isset($dates['from']) || $row['at'] >= $dates['from'])
                && (!isset($dates['until']) || $row['at'] < $dates['until'])));
            if ($sort === 'path') {
                usort($rows, static fn(array $a, array $b): int =>
                    strcasecmp($a['path'], $b['path']) * ($direction === 'asc' ? 1 : -1));
            } elseif ($direction === 'asc') {
                $rows = array_reverse($rows);
            }
            return ['rows'=>$page ? [] : $rows, 'page'=>$page, 'more'=>false];
        }
        if (in_array($section, ['history','versions','trash','bookmarks','recent'], true)) $db = $db?->users();
        if (!$db) return $this->fileHistory($section, $search, $dates, $page, $sort, $direction);
        if ($section === 'storage') {
            $users = $db->users();
            $this->fs->storage->indexHistory();
            return $this->fs->storage->usage() + [
                'database'=>$db->bytes() + ($users?->bytes() ?? 0), 'schema'=>Database::VERSION,
                'days'=>$db->retention(), 'email'=>loginCredentials()['email'],
                'managed'=>!usesEnvAccount(),
                'events'=>$db->value('SELECT count(*) FROM activity_logs WHERE scope=?', [$db->scope]),
                'versions'=>$users?->value('SELECT count(*) FROM file_versions WHERE scope=?', [$db->scope]),
                'trash'=>$users?->value('SELECT count(*) FROM trash WHERE scope=?', [$db->scope]),
            ];
        }
        $args = [$db->scope];
        $where = 'scope=?';
        $order = 'at DESC,rowid DESC';
        switch ($section) {
            case 'activity':
            case 'errors':
            case 'security':
                $table = $section === 'errors' ? 'error_logs' : 'activity_logs';
                if ($section === 'security') $where .= " AND action IN ('login','logout','revoke','account','setup','denied')";
                $fields = 'action,path,target,at,status,ip,detail';
                $text = "action || ' ' || path || ' ' || target || ' ' || ip || ' ' || detail || ' ' || status";
                $order = 'id DESC';
                if (!empty($query['action'])) {
                    $where .= ' AND action=?';
                    $args[] = $query['action'];
                }
                break;
            case 'history':
            case 'versions':
            case 'trash':
                $table = $section === 'versions' ? 'file_versions' : $section;
                $fields = 'id,path,at,action';
                $this->fs->storage->indexHistory();
                $text = 'path';
                $order = 'at DESC,id DESC';
                break;
            case 'bookmarks':
            case 'recent':
                $table = $section === 'recent' ? 'recent_files' : 'bookmarks';
                $fields = 'path,at,EXISTS(SELECT 1 FROM bookmarks b WHERE b.scope=t.scope AND b.path=t.path) AS starred';
                $text = 'path';
                break;
            case 'sessions':
                $table = 'sessions';
                $fields = 'id,ip,device,started,seen AS at,token=? AS current';
                $where = 'account=? AND (' . Database::SESSION_VALID . ')';
                $now = time();
                $args = [sessionToken(), $_SESSION['auth'], $now, $now, $now];
                $text = "ip || ' ' || device";
                $order = 'seen DESC,id DESC';
                break;
            default:
                throw new RuntimeException('Unknown view.', 400);
        }
        if ($search !== '') {
            $where .= " AND instr(lower($text),lower(?))>0";
            $args[] = $search;
        }
        foreach ($dates as $key=>$date) {
            $operator = $key === 'from' ? '>=' : '<';
            $where .= ' AND ' . ($section === 'sessions' ? 'seen' : 'at') . $operator . '?';
            $args[] = $date;
        }
        if (isset($query['sort']) || isset($query['direction'])) {
            $column = $section === 'sessions' && $sort === 'at' ? 'seen' : $sort;
            $collation = in_array($sort, ['at', 'started', 'status'], true) ? '' : ' COLLATE NOCASE';
            // Keep the existing descending tie-breaker, without sorting the same timestamp twice.
            if (str_starts_with($order, "$column DESC,")) $order = explode(',', $order, 2)[1];
            $order = "$column$collation $direction, $order";
        }
        $rows = $db->run("SELECT $fields FROM $table t WHERE $where ORDER BY $order LIMIT ? OFFSET ?",
            [...$args, self::PAGE+1, $page*self::PAGE])->fetchAll();
        $more = count($rows) > self::PAGE;
        if ($more) array_pop($rows);
        return compact('rows','page','more');
    }

    public function change(array $form): array
    {
        $db = $this->db;
        $id = $form['id'] ?? '';
        $action = $form['action'] ?? '';
        if (!is_string($id) || !is_string($action) || !is_string($form['name'] ?? '') || !is_string($form['value'] ?? '')) throw new RuntimeException('Invalid request.', 400);
        if (in_array($action, ['bookmark','unbookmark','clearRecent','preference'], true)) $db = $db?->users();
        if (!$db && !in_array($action, ['restore','purge'], true)) {
            throw new RuntimeException('This action requires SQLite.', 503);
        }
        switch ($action) {
            case 'restore':
                return ['path'=>$this->fs->storage->recover($this->fs, $id, $form['name'] ?? '')];
            case 'purge':
                $this->fs->storage->purge($id);
                break;
            case 'bookmark':
                $this->fs->path($id);
                $db->run('INSERT OR REPLACE INTO bookmarks VALUES(?,?,?)', [$db->scope,$id,time()]);
                break;
            case 'unbookmark':
                $db->run('DELETE FROM bookmarks WHERE scope=? AND path=?', [$db->scope,$id]);
                break;
            case 'clearRecent':
                $db->run('DELETE FROM recent_files WHERE scope=?', [$db->scope]);
                break;
            case 'preference':
                $db->savePreference($id, $form['value'] ?? '');
                break;
            case 'retention':
                $days = filter_var($form['days'] ?? null, FILTER_VALIDATE_INT);
                if (!$days || $days < 1 || $days > 365) throw new RuntimeException('Choose 1–365 days.', 400);
                $db->run("INSERT OR REPLACE INTO settings VALUES('retention',?)", [$days]);
                $db->prune();
                Database::log('retention', '', 200, '', "$days days");
                break;
            case 'revoke':
                if (!$db->run('DELETE FROM sessions WHERE account=? AND id=? AND token<>?',
                    [$_SESSION['auth'], $id, sessionToken()])->rowCount()) throw new RuntimeException('Session no longer available.', 409);
                Database::log('revoke');
                break;
            case 'account':
                $this->updateAccount($form);
                break;
            default:
                throw new RuntimeException('Unknown action.', 400);
        }
        return ['ok'=>true];
    }

    private function updateAccount(array $form): void
    {
        $db = $this->db;
        $guard = State::lock('account.lock');
        $email = $form['email'] ?? '';
        $password = $form['password'] ?? '';
        $current = $form['current'] ?? '';
        $verified = AttemptLimiter::attempt('limits.account', static fn() =>
            !usesEnvAccount() && is_string($current) && strlen($current) <= 4096
            && password_verify($current, loginCredentials()['hash']));
        if ($verified === null) throw new RuntimeException('Try again in a few minutes.', 429);
        if (!$verified) {
            Database::log('account', '', 403);
            throw new RuntimeException('Cannot verify current password.', 403);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($password) || strlen($password)<15
            || strlen($password)>72 || str_contains($password, "\0") || $password !== ($form['confirm'] ?? null)) {
            throw new RuntimeException('Use a valid email and matching passwords of 15–72 bytes.', 400);
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        \FileMagician\Modules\Auth\Services\Setup::publish($email, $hash, true);
        $db->run('DELETE FROM sessions');
        Database::log('account');
        $_SESSION = [];
        session_destroy();
    }
}
