<?php
declare(strict_types=1);

/**
 * Start a directory-based request. The dispatcher rejects explicit script URLs
 * and unknown paths, including in subfolder installations.
 */
const FM_PUBLIC = __DIR__;

if (PHP_SAPI === 'cli') {
    require __DIR__ . '/../src/Core/Console/recover.php';
    exit;
}

header_remove('X-Powered-By');
require __DIR__ . '/../src/Core/Routing/dispatch.php';
