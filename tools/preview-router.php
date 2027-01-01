<?php
declare(strict_types=1);

// Mirror the release's rewrite rules without loading the development bootstrap.
if (PHP_SAPI !== 'cli-server') exit;
$root = realpath($_SERVER['DOCUMENT_ROOT']);
$path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'], 2)[0]);
if (!$root || str_contains($path, "\0")) {
    http_response_code(404);
    exit;
}
$file = realpath($root . $path);
if ($file && str_starts_with($file, $root . '/') && is_file($file)) {
    // The built-in server ignores the packaged library's access rules.
    if (str_starts_with($file, $root . '/library/') || basename($file) === '.htaccess') {
        http_response_code(404);
        exit;
    }
    return false;
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['FM_CLEAN_ROUTES'] = '1';
unset($_SERVER['PATH_INFO']);
require $root . '/index.php';
