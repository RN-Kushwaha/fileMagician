<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('manager', '', ['GET'], FileMagician\Modules\Files\Controllers\ManagerController::class, redirectToProjects: true);
$register('files', 'api/files', ['GET', 'POST'], FileMagician\Modules\Files\Controllers\FileController::class);
$register('download', 'api/download', ['GET'], FileMagician\Modules\Files\Controllers\DownloadController::class);
