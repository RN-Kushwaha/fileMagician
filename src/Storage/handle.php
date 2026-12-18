<?php
declare(strict_types=1);

use FileMagician\Storage\Activity;

if (!defined('FM_PUBLIC')) {
    http_response_code(404);
    exit;
}

respond(function () {
    $activity = new Activity(workspace());
    return $_SERVER['REQUEST_METHOD'] === 'POST' ? $activity->change($_POST) : $activity->browse($_GET);
});
