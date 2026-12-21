<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

use FileMagician\Database\ConnectionStore;
use FileMagician\Database\MySqlBrowser;

session_write_close();
respond(static function () {
    $operation = $_POST['operation'] ?? '';
    if (!in_array($operation, ['connections', 'tables', 'schema', 'structure', 'schemaPreview', 'schemaApply',
        'rows', 'query', 'rowForm', 'rowWrite', 'test', 'save', 'connection', 'testSaved', 'update', 'delete'], true)) {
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
    return MySqlBrowser::browse($profiles[$id], $operation, $_POST);
});
