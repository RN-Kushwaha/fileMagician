<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('releases', 'projects/releases', ['GET'], FileMagician\Modules\Releases\Controllers\ReleaseController::class, redirectToProjects:true);
$register('releaseApi', 'api/releases', ['POST'], FileMagician\Modules\Releases\Controllers\ReleaseApiController::class);
