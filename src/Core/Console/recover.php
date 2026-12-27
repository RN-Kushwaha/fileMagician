<?php
declare(strict_types=1);

/**
 * List private recovery records or restore one item from the command line. The restore
 * destination must be free, and hosted installs need explicit private paths.
 */
use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\State;
use FileMagician\Modules\Files\Services\Workspace;

if (PHP_SAPI !== 'cli') {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
require __DIR__ . '/../../autoload.php';
umask(0077);
if ($argc === 2 && in_array($argv[1], ['backup','check'], true)) {
    $path = State::directory() . '/database.sqlite';
    if (!is_file($path) || !filesize($path) || !($db = Database::open())) {
        fwrite(STDERR, "SQLite unavailable. Check PDO SQLite and private storage.\n");
        exit(1);
    }
}
if ($argc === 2 && $argv[1] === 'backup') {
    echo $db->backup(), PHP_EOL;
    return;
}
if ($argc === 2 && $argv[1] === 'check') {
    $result = $db->value('PRAGMA integrity_check');
    echo $result, PHP_EOL;
    exit($result === 'ok' ? 0 : 1);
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
    exit("Usage: php {$argv[0]} [restore ID|backup|check]\n");
}
