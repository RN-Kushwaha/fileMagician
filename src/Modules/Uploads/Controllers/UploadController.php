<?php
declare(strict_types=1);

namespace FileMagician\Modules\Uploads\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\Database;
use FileMagician\Modules\Images\Repositories\ImageEdits;
use FileMagician\Modules\Uploads\Services\Uploads;

final class UploadController
{
    public static function dispatch(): never
    {
        session_write_close();
        respond(function () {
            $uploads = new Uploads(workspace());
            if ($_SERVER['REQUEST_METHOD'] === 'GET') {
                $listing = $uploads->listing($_GET['directory'] ?? '/', ($_GET['compact'] ?? '') === '1');
                Database::log('browse', $_GET['directory'] ?? '/');
                return $listing;
            }
            return $uploads->receive($_POST['directory'] ?? $_GET['directory'] ?? '/', $_FILES['files'] ?? [],
                !empty($_POST['stage']) || Projects::mode() === 'live',
                ImageEdits::sceneUpload($_FILES['imageScene'] ?? null));
        }, $_SERVER['REQUEST_METHOD'] === 'GET');
    }
}
