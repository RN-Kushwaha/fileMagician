<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Database\Repositories\ConnectionStore;
use FileMagician\Modules\Database\Services\MySqlBrowser;
use RuntimeException;

final class DatabaseApiController
{
    public static function dispatch(): never
    {
        session_write_close();
        respond(static function () {
            $operation = $_POST['operation'] ?? '';
            if (!in_array($operation, ['connections', 'tables', 'schema', 'structure', 'schemaPreview', 'schemaApply',
                'rows', 'query', 'queryPreview', 'queryApply', 'queryApplyBatch', 'rowForm', 'rowWrite',
                'objects', 'objectDetail', 'objectChange', 'test', 'save', 'connection', 'testSaved', 'update', 'delete'], true)) {
                throw new RuntimeException('Unknown database operation.', 400);
            }
            $public = static fn(string $id, #[\SensitiveParameter] array $profile): array =>
                ['id'=>$id, 'name'=>$profile['name'], 'schema'=>$profile['schema']];
            $id = $_POST['connection'] ?? null;
            $saved = in_array($operation, ['connection', 'testSaved', 'update', 'delete'], true) || ($operation === 'test' && $id !== null);
            if ($saved && (!is_string($id) || !preg_match('/^saved-[a-f0-9]{32}$/D', $id))) {
                throw new RuntimeException('Connection unavailable.', 404);
            }
            if ($operation === 'delete') {
                ConnectionStore::remove($id);
                return ['deleted'=>true];
            }
            $profiles = $operation === 'save' || ($operation === 'test' && !$saved) ? [] : ConnectionStore::profiles();
            if ($saved && !isset($profiles[$id])) throw new RuntimeException('Connection unavailable.', 404);
            if ($operation === 'connection') {
                $profile = $profiles[$id];
                return ['connection'=>$public($id, $profile) + ['host'=>$profile['host'], 'port'=>$profile['port'],
                    'user'=>$profile['user'], 'revision'=>ConnectionStore::revision($profile)]];
            }
            if ($operation === 'connections') {
                $profiles = MySqlBrowser::environmentProfiles() + $profiles;
                return ['connections'=>array_map($public, array_keys($profiles), array_values($profiles))];
            }
            MySqlBrowser::requireDriver();
            if ($operation === 'testSaved') return MySqlBrowser::browse($profiles[$id], 'test');
            if (in_array($operation, ['test', 'save', 'update'], true)) {
                $input = $_POST;
                if ($saved) {
                    $current = $profiles[$id];
                    $revision = ConnectionStore::revision($current);
                    if (($_POST['revision'] ?? '') !== $revision) {
                        throw new RuntimeException('This connection changed. Reopen the form and try again.', 409);
                    }
                    if (($input['password'] ?? '') === '') {
                        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT);
                        if ($current['host'] !== ($input['host'] ?? null) || $current['port'] !== $port
                            || $current['user'] !== ($input['user'] ?? null)) {
                            throw new RuntimeException('Enter the password when changing the host, port or username.', 400);
                        }
                        $input['password'] = $current['password'];
                    }
                }
                $profile = MySqlBrowser::profile($input);
                $test = MySqlBrowser::browse($profile, 'test');
                if ($operation === 'test') return $test;
                if ($operation === 'update') ConnectionStore::update($id, $revision, $profile);
                else $id = ConnectionStore::add($profile);
                return ['connection'=>$public($id, $profile)];
            }
            $profiles = MySqlBrowser::environmentProfiles() + $profiles;
            if (!is_string($id) || !isset($profiles[$id])) throw new RuntimeException('Connection unavailable.', 404);
            $profile = $profiles[$id];
            if (!in_array($operation, ['queryPreview', 'queryApply', 'queryApplyBatch'], true)) return MySqlBrowser::browse($profile, $operation, $_POST);

            $scope = serialize([$id, $profile, Projects::id()]);
            $binding = static function (mixed $sql) use ($scope): string {
                if (!is_string($sql) || strlen($sql) > 8192) throw new RuntimeException('Enter a SQL statement of up to 8 KiB.', 400);
                return hash('sha256', $scope . $sql);
            };
            $auth = $_SESSION['auth'] ?? null;
            $openSession = static function () use ($auth): void {
                if (!session_start()) throw new RuntimeException('The SQL preview could not access the session.', 503);
                if ($auth === null || ($_SESSION['auth'] ?? null) !== $auth) {
                    session_write_close();
                    throw new RuntimeException('Sign in again and preview the statement.', 401);
                }
                $now = time();
                $_SESSION['sqlPreviews'] = array_filter($_SESSION['sqlPreviews'] ?? [], static fn(array $ticket) => $ticket['expires'] > $now);
            };
            if ($operation !== 'queryPreview') {
                $single = $operation === 'queryApply';
                $encoded = $_POST['writes'] ?? null;
                $entries = $single ? [$_POST] : (is_string($encoded) ? json_decode($encoded, true, 4) : null);
                if (!is_array($entries) || !array_is_list($entries) || !$entries) {
                    throw new RuntimeException('Include at least one reviewed SQL statement.', 400);
                }
                $requests = [];
                foreach ($entries as $entry) {
                    $token = $entry['preview'] ?? null;
                    if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/D', $token) || isset($requests[$token])) {
                        throw new RuntimeException('Run each statement to preview it before applying.', 409);
                    }
                    $hash = $binding($entry['sql'] ?? null);
                    $requests[$token] = ['sql'=>$entry['sql'], 'binding'=>$hash];
                }
                $writes = [];
                $openSession();
                foreach ($requests as $token => $entry) {
                    $ticket = $_SESSION['sqlPreviews'][$token] ?? null;
                    if (!$ticket || $ticket['binding'] !== $entry['binding']) {
                        session_write_close();
                        throw new RuntimeException('A preview expired or changed. Run the SQL again to review the batch.', 409);
                    }
                    $writes[] = ['sql'=>$entry['sql'], 'snapshot'=>$ticket['snapshot']];
                }
                foreach ($requests as $token => $entry) unset($_SESSION['sqlPreviews'][$token]);
                if (!session_write_close()) throw new RuntimeException('The SQL preview could not be saved.', 503);
                return MySqlBrowser::browse($profile, $operation, $single ? $writes[0] : compact('writes'));
            }
            $sql = $_POST['sql'] ?? null;
            $hash = $binding($sql);
            $result = MySqlBrowser::browse($profile, $operation, ['sql'=>$sql]);
            $snapshot = $result['snapshot'];
            unset($result['snapshot']);
            $token = bin2hex(random_bytes(24));
            $openSession();
            $_SESSION['sqlPreviews'][$token] = ['binding'=>$hash, 'snapshot'=>$snapshot, 'expires'=>time() + MySqlBrowser::SQL_TIMEOUT];
            if (!session_write_close()) throw new RuntimeException('The SQL preview could not be saved.', 503);
            return $result + ['preview'=>$token];
        });
    }
}
