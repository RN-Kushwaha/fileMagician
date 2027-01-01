<?php
declare(strict_types=1);

/**
 * List private recovery records or restore one item from the command line. The restore
 * destination must be free, and hosted installs need explicit private paths.
 */
use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\UserDatabase;
use FileMagician\Modules\Files\Services\Workspace;

if (PHP_SAPI !== 'cli') {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../autoload.php';
umask(0077);
if (in_array($argv[1] ?? '', ['backup','check'], true) && $argc <= 3) {
    $role = $argv[2] ?? 'system';
    $dir = State::directory();
    if (!in_array($role, ['system','users'], true) || !is_file($dir . '/' . Database::FILE)
        || ($role === 'users' && !is_file($dir . '/' . UserDatabase::FILE))
        || !($system = Database::open()) || !($db = $role === 'system' ? $system : $system->users())) {
        fwrite(STDERR, "SQLite unavailable. Check the database name, PDO SQLite and private storage.\n");
        exit(1);
    }
    if ($argv[1] === 'backup') {
        echo $db->backup(), PHP_EOL;
    } else {
        $db->check();
        echo "ok\n";
    }
    return;
}
$workspace = Workspace::configured();
if ($argc === 1) {
    foreach ($workspace->storage->records() as $key => $record) {
        echo $key, ' ', json_encode($record, JSON_UNESCAPED_SLASHES), PHP_EOL;
    }
} elseif ($argc === 3 && $argv[1] === 'restore') {
    $workspace->storage->recover($workspace, $argv[2]);
    echo "Restored.\n";
} else {
    exit("Usage: php {$argv[0]} [restore ID|backup [system|users]|check [system|users]]\n");
}
