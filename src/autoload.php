<?php
declare(strict_types=1);

// Development only. Both standalone builds link the referenced classes ahead of time.
if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../vendor/php/autoload.php';
