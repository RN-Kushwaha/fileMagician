<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

foreach (FileMagician\Core\Routing\ModuleFiles::routes() as $file) require $file;
