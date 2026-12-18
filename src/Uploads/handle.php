<?php
declare(strict_types=1);

/**
 * Serve the upload panel. GET returns a folder summary and POST passes the multipart
 * batch and destination to the upload service.
 */
if (!defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}
use FileMagician\Uploads\Uploads;

respond(function () {
    $uploads = new Uploads(workspace());
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $listing = $uploads->listing($_GET['directory'] ?? '/');
        FileMagician\Storage\Database::log('browse', $_GET['directory'] ?? '/');
        return $listing;
    }
    return $uploads->receive($_POST['directory'] ?? $_GET['directory'] ?? '/', $_FILES['files'] ?? []);
});
