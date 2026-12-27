<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('builder', 'builder', ['GET'], FileMagician\Modules\PageBuilder\Controllers\BuilderController::class, requiresProject: false);
$register('builderDraft', 'api/builder', ['GET', 'POST'], FileMagician\Modules\PageBuilder\Controllers\DraftController::class, requiresProject: false);
