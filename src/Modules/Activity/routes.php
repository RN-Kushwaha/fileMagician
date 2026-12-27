<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('activity', 'api/activity', ['GET', 'POST'], FileMagician\Modules\Activity\Controllers\ActivityController::class);
