<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('server', 'server', ['GET', 'POST'], FileMagician\Modules\Server\Controllers\ServerController::class, redirectToProjects: true);
$register('updates', 'api/updates', ['POST'], FileMagician\Modules\Server\Controllers\UpdateController::class, requiresProject: false);
