<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('builderMedia', 'api/builder-media', ['GET', 'POST'], FileMagician\Modules\MediaLibrary\Controllers\MediaController::class, requiresProject: false);
