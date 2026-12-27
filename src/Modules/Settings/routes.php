<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('settings', 'api/settings', ['GET', 'POST'], FileMagician\Modules\Settings\Controllers\SettingsController::class, writesProject: false);
$register('projects', 'projects', ['GET', 'POST'], FileMagician\Modules\Settings\Controllers\ProjectController::class, requiresProject: false);
