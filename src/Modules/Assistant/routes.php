<?php
declare(strict_types=1);
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('assistant', 'assistant', ['GET','POST'], FileMagician\Modules\Assistant\Controllers\AssistantController::class);
