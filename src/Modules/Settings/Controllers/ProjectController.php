<?php
declare(strict_types=1);

namespace FileMagician\Modules\Settings\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\State;
use RuntimeException;

final class ProjectController
{
    public static function dispatch(): void
    {
        $fromProject = $_GET['from'] ?? null;
        $projectPageParams = Projects::validReference($fromProject) ? ['from'=>$fromProject] : [];
        $projectsUrl = routeUrl('projects', $projectPageParams);

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['browseWorkspace'])) {
            respond(static fn() => State::projectFolders($_POST['workspaceFolder'] ?? ''));
        }

        $projectError = '';
        $projectName = '';
        $projectFolder = '';
        $projectMode = Projects::effectiveMode([]);
        $editId = $_GET['edit'] ?? null;
        $editRevision = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = $_POST['action'] ?? '';
            $editId = $action === 'update' ? ($_POST['id'] ?? null) : null;
            $editRevision = is_string($_POST['revision'] ?? null) ? substr($_POST['revision'], 0, 64) : '';
            try {
                match ($action) {
                    'remove' => Projects::remove($_POST['id'] ?? null),
                    'add' => Projects::add($_POST['name'] ?? null, $_POST['folder'] ?? null, $_POST['mode'] ?? null),
                    'update' => Projects::update($editId, $_POST['name'] ?? null, $_POST['folder'] ?? null, $editRevision, $_POST['mode'] ?? null),
                    default => throw new RuntimeException('Choose a project action.', 400),
                };
                header('Location: ' . $projectsUrl, true, 303);
                exit;
            } catch (RuntimeException $error) {
                if (!in_array($error->getCode(), [400, 403, 404, 409, 503], true)) throw $error;
                httpResCode($error->getCode());
                $projectError = $error->getMessage();
                $projectName = is_string($_POST['name'] ?? null) ? substr($_POST['name'], 0, 80) : '';
                $projectFolder = is_string($_POST['folder'] ?? null) ? substr($_POST['folder'], 0, 2048) : '';
                if (is_string($_POST['mode'] ?? null)) $projectMode = $_POST['mode'];
            }
        }
        try {
            $projects = Projects::all();
            $projectBoundary = Projects::managed() ? null : State::projectBoundary();
        } catch (RuntimeException $error) {
            httpResCode(503);
            $projectError = 'The approved project configuration is unavailable.';
            $projects = [];
            $projectBoundary = null;
        }
        $editingId = Projects::findId($editId, $projects);
        $editing = $projectBoundary !== null && $editingId !== null;
        if ($editing && $_SERVER['REQUEST_METHOD'] === 'GET') {
            $project = $projects[$editingId];
            $projectName = $project['name'];
            $projectMode = Projects::effectiveMode($project);
            $root = $project['root'];
            $prefix = $projectBoundary . '/';
            $projectFolder = $root === $projectBoundary ? '.' : (str_starts_with($root, $prefix) ? substr($root, strlen($prefix)) : '');
            $editRevision = Projects::revision($project);
        } elseif ($editId !== null && !$editing && $projectError === '') {
            httpResCode($projectBoundary === null ? 403 : 404);
            $projectError = $projectBoundary === null ? 'Approved projects are managed by the server configuration.' : 'Project not found.';
        }
        $escape = static fn(string $value): string => h($value, ENT_QUOTES | ENT_SUBSTITUTE);
        $returnId = Projects::findId($fromProject, $projects);
        $projectReturnParams = $returnId !== null ? ['project'=>$projects[$returnId]['slug']] : [];
        $hasDefaultWorkspace = !Projects::managed();
        $canOpenWorkspace = $projectReturnParams || $hasDefaultWorkspace;
        $page = 'projects';
        $pageTitle = 'Projects';
        $refreshUrl = routeUrl('projects', ($editing ? ['edit'=>$editId] : []) + $projectPageParams);
        fileMagicianPolicy(httpsMedia:true);
        require __DIR__ . '/../Views/projects.php';
    }
}
