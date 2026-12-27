<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('mail', 'mail', ['GET'], FileMagician\Modules\Mail\Controllers\WorkspaceController::class, redirectToProjects: true);
$register('formInbox', 'api/form-inbox', ['GET', 'POST'], FileMagician\Modules\Mail\Controllers\InboxController::class);
