<?php
declare(strict_types=1);

namespace FileMagician\Modules\Notes\Controllers;

use FileMagician\Modules\Notes\Repositories\ProjectNotes;
use RuntimeException;

final class NotesController
{
    public static function dispatch(): never
    {
        session_write_close();
        respond(static function () {
            $scope = $_GET['scope'] ?? 'project';
            $id = ProjectNotes::scopeId($scope, loginCredentials()['email']);
            $action = $_POST['action'] ?? null;
            if ($action !== null) throw new RuntimeException('Choose a named builder project and a valid action.', 400);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $text = $_POST['text'] ?? null;
                return ProjectNotes::save($id, $text, $_POST['revision'] ?? null);
            }
            return ProjectNotes::read($id);
        });
    }
}
