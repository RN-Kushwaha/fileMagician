<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

/** Shared request helpers, loaded together for development and packaged builds. */
require __DIR__ . '/../Routing/urls.php';
require __DIR__ . '/../Security/returnUrls.php';
require __DIR__ . '/functions.php';
