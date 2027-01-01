<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Http\JsonBudget;
use FileMagician\Modules\Database\Repositories\ConnectionStore;
use FileMagician\Modules\Database\Repositories\QueryLibrary;
use FileMagician\Modules\Database\Repositories\ReportHistory;
use FileMagician\Modules\Database\Services\DatabaseConnections;
use FileMagician\Modules\Database\Services\DatabaseInspector;
use FileMagician\Core\Storage\Database;
use FileMagician\Modules\Database\Services\DatabaseAdapter;
use FileMagician\Modules\Database\Services\SqliteBrowser;
use FileMagician\Modules\Database\Services\TableDesigner;
use FileMagician\Modules\Database\Services\TransferFiles;
use FileMagician\Modules\Database\Repositories\BackupCatalog;
use RuntimeException;

final class DatabaseApiController
{
    public static function dispatch(): never
    {
        session_write_close();
        respond(static function () {
            $operation = $_POST['operation'] ?? '';
            $library = ['library','reportHistory','clearHistory','saveAlerts','saveQuery','deleteQuery'];
            $admin = [...DatabaseInspector::OPS,'planObject','createObject','query','cancelQuery','activity','access','accessPreview','accessApply'];
            $backups = ['backupCatalog','backupPolicy','saveBackup','removeBackup'];
            $transfers = ['openBackup','prepareRecovery','restoreRecovery','writeBlob','exportData','downloadData','startUpload','uploadStatus','uploadChunk','reviewData','applyData','cancelTransfer'];
            if (!in_array($operation, ['connections','createSqlite', 'tables', 'schema', 'structure', 'schemaPreview', 'schemaApply',
                'designOptions','designPreview','designApply', ...$backups, ...$transfers, ...$library, ...$admin,
                'rows', 'queryPreview', 'queryApply', 'queryApplyBatch', 'rowForm','rowBlob', 'rowWrite',
                'objects', 'objectDetail', 'objectChange', 'test', 'save', 'connection', 'testSaved', 'update', 'delete'], true)) {
                throw new RuntimeException('Unknown database operation.', 400);
            }
            if ($operation==='createSqlite') return SqliteBrowser::createFile($_POST);
            $public = static fn(string $id, #[\SensitiveParameter] array $profile): array =>
                ['id'=>$id, 'name'=>$profile['name'], 'schema'=>$profile['schema']]
                + array_intersect_key($profile, array_flip(['driver','namespace','reports','backups','historyDays','isolatedReads','nativeReads']));
            $id = $_POST['connection'] ?? null;
            $saved = in_array($operation, ['connection', 'testSaved', 'update', 'delete'], true) || ($operation === 'test' && $id !== null);
            if ($saved && (!is_string($id) || !preg_match('/^saved-[a-f0-9]{32}$/D', $id))) {
                throw new RuntimeException('Connection unavailable.', 404);
            }
            $profiles = $operation === 'save' || ($operation === 'test' && !$saved) ? [] : ConnectionStore::profiles();
            $profiles = array_filter($profiles, static fn(array $p) => SqliteBrowser::inScope($p));
            if ($saved && !isset($profiles[$id])) throw new RuntimeException('Connection unavailable.', 404);
            if ($operation === 'delete') {
                ConnectionStore::remove($id);
                return ['deleted'=>true];
            }
            if ($operation === 'connection') {
                $profile = $profiles[$id];
                $fields = isset($profile['path']) ? ['path'=>$profile['path']]
                    : ['host'=>$profile['host'], 'port'=>$profile['port'], 'user'=>$profile['user']];
                return ['connection'=>$public($id, $profile) + $fields + ['revision'=>ConnectionStore::revision($profile)]];
            }
            if ($operation === 'connections') {
                $profiles = DatabaseConnections::profiles() + $profiles;
                return ['connections'=>array_map($public, array_keys($profiles), array_values($profiles))];
            }
            if ($operation === 'testSaved') return DatabaseConnections::browse($profiles[$id], 'test');
            if (in_array($operation, ['test', 'save', 'update'], true)) {
                $input = $_POST;
                if ($saved) {
                    $current = $profiles[$id];
                    $revision = ConnectionStore::revision($current);
                    if (($_POST['revision'] ?? '') !== $revision) {
                        throw new RuntimeException('This connection changed. Reopen the form and try again.', 409);
                    }
                    $driver = $current['driver'] ?? 'mysql';
                    if (($input['driver'] ?? 'mysql') !== $driver) {
                        throw new RuntimeException('Add a new connection to switch database engines.', 400);
                    }
                    if ($driver !== 'sqlite' && ($input['password'] ?? '') === '') {
                        $port = filter_var($input['port'] ?? null, FILTER_VALIDATE_INT);
                        if ($current['host'] !== ($input['host'] ?? null) || $current['port'] !== $port
                            || $current['user'] !== ($input['user'] ?? null)) {
                            throw new RuntimeException('Enter the password when changing the host, port or username.', 400);
                        }
                        $input['password'] = $current['password'];
                    }
                }
                $profile = DatabaseConnections::profile($input);
                $test = DatabaseConnections::browse($profile, 'test');
                if ($operation === 'test') return $test;
                if ($operation === 'update') ConnectionStore::update($id, $revision, $profile);
                else $id = ConnectionStore::add($profile);
                return ['connection'=>$public($id, $profile)];
            }
            $profiles = DatabaseConnections::profiles() + $profiles;
            if (!is_string($id) || !isset($profiles[$id])) throw new RuntimeException('Connection unavailable.', 404);
            $profile = $profiles[$id];
            if (in_array($operation,$backups,true)) {
                $catalog = new BackupCatalog($id,$profile);
                if ($operation==='backupPolicy') return $catalog->configure($_POST);
                if ($operation==='removeBackup') return $catalog->remove($_POST);
                if ($operation==='saveBackup') $catalog->save();
                return $catalog->catalog();
            }
            if (in_array($operation,['reportHistory','clearHistory','saveAlerts'],true)) return ReportHistory::history($id,$profile,$operation,$_POST);
            if (in_array($operation,$library,true)) return QueryLibrary::dispatch($id,$profile,$operation,$_POST);
            if ($operation==='designOptions' && !isset($_POST['table'])) return TableDesigner::options($profile['driver'] ?? 'mysql');
            if (in_array($operation,$admin,true) || in_array($operation,$transfers,true) || in_array($operation,['designOptions','designPreview','designApply'],true)) {
                $scope = hash('sha256',serialize([$id,$profile,Projects::id(),session_id()]));
                if (in_array($operation,$transfers,true)) return TransferFiles::dispatch($profile,$operation,$_POST,$scope,$id);
                $audit = in_array($operation,['createObject','maintainApply','accessApply','designApply'],true);
                $start = hrtime(true);
                $status = 500;
                try {
                    $result = DatabaseConnections::browse($profile,$operation,['scope'=>$scope]+$_POST);
                    $status = 200;
                    return $result;
                } catch (RuntimeException $error) {
                    $status = $error->getCode() ?: 500;
                    throw $error;
                } finally {
                    if (!empty($profile['historyDays']) && in_array($operation,['query','activity'],true)) {
                        try {
                            ReportHistory::record($id,$profile,$operation,$start,$status,$result['metrics'] ?? [],$result['fingerprint'] ?? null);
                        } catch (\Throwable) {
                            error_log('Database timing history could not be saved.');
                        }
                    }
                    if ($audit) {
                        $actor = loginCredentials()['email'] ?? 'operator';
                        $action = $_POST['task'] ?? $_POST['action'] ?? '';
                        $target = $_POST['table'] ?? '';
                        if ($operation==='accessApply') {
                            $account = $_POST['account'] ?? '';
                            $target = in_array($action,['createRole','createUser'],true) ? ($_POST['name'] ?? '')
                                : (is_string($account) && preg_match('/^[a-f0-9]{64}$/D',$account) ? 'account '.substr($account,0,16) : '');
                        } elseif ($operation==='createObject') {
                            $target = $_POST['target'] ?? '';
                        }
                        $label = is_string($action) && preg_match('/^[a-zA-Z]{1,24}$/D',$action) ? $action : '';
                        Database::log('database.'.$operation,$profile['name'],$status,
                            DatabaseConnections::validIdentifier($target)?$target:'',$actor.' · '.$label);
                    }
                }
            }
            if (!in_array($operation, ['queryPreview', 'queryApply', 'queryApplyBatch'], true)) return DatabaseConnections::browse($profile, $operation, $_POST);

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
                if (!$single && is_string($encoded)) JsonBudget::check($encoded, 50000);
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
                return DatabaseConnections::browse($profile, $operation, $single ? $writes[0] : compact('writes'));
            }
            $sql = $_POST['sql'] ?? null;
            $hash = $binding($sql);
            $result = DatabaseConnections::browse($profile, $operation, ['sql'=>$sql]);
            $snapshot = $result['snapshot'];
            unset($result['snapshot']);
            $token = bin2hex(random_bytes(24));
            $openSession();
            $_SESSION['sqlPreviews'][$token] = ['binding'=>$hash, 'snapshot'=>$snapshot, 'expires'=>time() + DatabaseAdapter::SQL_TIMEOUT];
            if (!session_write_close()) throw new RuntimeException('The SQL preview could not be saved.', 503);
            return $result + ['preview'=>$token];
        });
    }
}
