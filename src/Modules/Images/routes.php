<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

$register('image', 'image', ['GET'], FileMagician\Modules\Images\Controllers\ImageController::class, redirectToProjects: true);
