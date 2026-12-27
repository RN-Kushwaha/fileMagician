<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('notes', 'api/notes', ['GET', 'POST'], FileMagician\Modules\Notes\Controllers\NotesController::class, requiresProject: false);
