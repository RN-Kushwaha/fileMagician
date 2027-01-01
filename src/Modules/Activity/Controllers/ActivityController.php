<?php
declare(strict_types=1);

namespace FileMagician\Modules\Activity\Controllers;

use FileMagician\Core\Http\PreviewResponse;
use FileMagician\Modules\Activity\Services\Activity;
use FileMagician\Modules\Files\Services\Workspace;

final class ActivityController
{
    public static function dispatch(): never
    {
        $write = $_SERVER['REQUEST_METHOD'] === 'POST';
        $action = $write ? ($_POST['action'] ?? '') : '';
        if (!in_array($action, ['account','revoke'], true)) session_write_close();
        respond(function () use ($write, $action) {
            $shared = !$write || in_array($action, ['bookmark','unbookmark','clearRecent','preference'], true);
            $activity = new Activity(Workspace::configured(readOnly:$shared));
            if ($write) return $activity->change($_POST);
            $data = $activity->browse($_GET);
            return isset($data['previous']) ? new PreviewResponse($data, ['previous','current']) : $data;
        });
    }
}
