<?php
declare(strict_types=1);

namespace FileMagician\Modules\Activity\Controllers;

use FileMagician\Modules\Activity\Services\Activity;

final class ActivityController
{
    public static function dispatch(): never
    {
        if ($_SERVER['REQUEST_METHOD'] === 'GET') session_write_close();
        respond(function () {
            $activity = new Activity(workspace());
            return $_SERVER['REQUEST_METHOD'] === 'POST' ? $activity->change($_POST) : $activity->browse($_GET);
        });
    }
}
