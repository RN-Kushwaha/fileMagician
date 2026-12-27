<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('uploads', 'api/uploads', ['GET', 'POST'], FileMagician\Modules\Uploads\Controllers\UploadController::class);
