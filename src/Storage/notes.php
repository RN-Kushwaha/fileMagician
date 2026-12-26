<?php
declare(strict_types=1);

if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

use FileMagician\Storage\ProjectNotes;
use FileMagician\Storage\Projects;

function handleNotesRequest(): never
{
    session_write_close();
    respond(static function () {
        $scope = $_GET['scope'] ?? 'project';
        $id = match ($scope) {
            'account' => 'account-' . hash('sha256', strtolower(loginCredentials()['email'])),
            'project' => Projects::id(),
            default => throw new RuntimeException('Choose account or project storage.', 400),
        };
        if ($id === null) throw new RuntimeException('Choose an approved project first.', 403);
        $layout = ($_GET['route'] ?? '') === 'builderDraft';
        $named = false;
        $action = $_POST['action'] ?? null;
        if ($layout) {
            $kind = $_GET['collection'] ?? null;
            $site = $_GET['site'] ?? null;
            if ($kind === 'projects' || $kind === 'components') {
                if ($kind === 'components' && $scope !== 'account') {
                    throw new RuntimeException('Choose account storage for the component library.', 400);
                }
                $id = 'account-' . hash('sha256', $kind . "\0" . $id);
            } elseif ($kind !== null) {
                throw new RuntimeException('Choose a builder collection.', 400);
            } elseif ($site !== null) {
                if (!is_string($site) || !preg_match('/^[a-f0-9]{32}$/D', $site)) {
                    throw new RuntimeException('Choose a builder project.', 400);
                }
                if (in_array($action, ['rename', 'duplicate', 'delete'], true)) {
                    return ProjectNotes::manageBuilderProject($id, $site, $action, $_POST['revision'] ?? null, $_POST['name'] ?? null);
                }
                $id = ProjectNotes::builderDraftId($id, $site);
                $named = true;
            }
        }
        if ($action !== null) throw new RuntimeException('Choose a named builder project and a valid action.', 400);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $text = $_POST['text'] ?? null;
            if ($layout && (!is_string($text) || strlen($text) > ProjectNotes::MAX_BYTES
                || !is_array(json_decode($text, true, 16)))) {
                throw new RuntimeException('Choose a valid builder draft of up to 2 MiB.', 400);
            }
            return ProjectNotes::save($id, $text, $_POST['revision'] ?? null, $layout, $named);
        }
        return ProjectNotes::read($id, $layout, $named);
    });
}
