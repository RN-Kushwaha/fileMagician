<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('login', 'login', ['GET', 'POST'], FileMagician\Modules\Auth\Controllers\LoginController::class, requiresProject: false);
$register('logout', 'logout', ['POST'], FileMagician\Modules\Auth\Controllers\LogoutController::class, requiresProject: false);
$register('session', 'api/session', ['GET', 'POST'], FileMagician\Modules\Auth\Controllers\SessionController::class, requiresProject: false);
