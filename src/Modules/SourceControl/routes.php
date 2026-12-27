<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('source', 'api/source', ['GET', 'POST'], FileMagician\Modules\SourceControl\Controllers\SourceControlController::class);
