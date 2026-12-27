<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('database', 'database', ['GET'], FileMagician\Modules\Database\Controllers\DatabaseController::class, redirectToProjects: true);
$register('databaseApi', 'api/database', ['POST'], FileMagician\Modules\Database\Controllers\DatabaseApiController::class);
