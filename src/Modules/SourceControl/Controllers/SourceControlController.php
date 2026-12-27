<?php
declare(strict_types=1);

namespace FileMagician\Modules\SourceControl\Controllers;

use FileMagician\Modules\SourceControl\Services\Checkpoints;
use RuntimeException;

final class SourceControlController
{
    public static function dispatch(): never
    {
        session_write_close();
        respond(function () {
            $control = new Checkpoints(workspace());
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (isset($_POST['action'])) {
                    if ($_POST['action'] === 'revert' && is_string($_POST['head'] ?? null) &&
                        is_string($_POST['path'] ?? null) && is_string($_POST['hash'] ?? null)) {
                        return $control->revert($_POST['path'], $_POST['head'], $_POST['hash']);
                    }
                    if ($_POST['action'] !== 'restore' || !is_string($_POST['checkpoint'] ?? null) ||
                        !is_string($_POST['path'] ?? null) || !is_string($_POST['expected'] ?? null)) {
                        throw new RuntimeException('Invalid restore request.', 400);
                    }
                    return $control->restore($_POST['checkpoint'],$_POST['path'],$_POST['expected']);
                }
                $selection = is_string($_POST['files'] ?? null) ? json_decode($_POST['files'], true) : null;
                if (!is_array($selection) || !array_is_list($selection) || !is_string($_POST['head'] ?? null) || !is_string($_POST['message'] ?? null)) {
                    throw new RuntimeException('Invalid checkpoint request.', 400);
                }
                return $control->save($_POST['head'], $selection, $_POST['message']);
            }
            if (isset($_GET['from']) || isset($_GET['to'])) {
                if (!is_string($_GET['from'] ?? null) || !is_string($_GET['to'] ?? null) || !is_string($_GET['path'] ?? '')) {
                    throw new RuntimeException('Choose two checkpoints to compare.', 400);
                }
                return $control->compare($_GET['from'], $_GET['to'], $_GET['path'] ?? null);
            }
            if (isset($_GET['checkpoint'])) {
                if (!is_string($_GET['checkpoint']) || !is_string($_GET['path'] ?? '')) throw new RuntimeException('Invalid checkpoint request.',400);
                return $control->historical($_GET['checkpoint'],$_GET['path'] ?? null);
            }
            if (isset($_GET['history'])) {
                if (!is_string($_GET['cursor'] ?? '')) throw new RuntimeException('Invalid history cursor.',400);
                return $control->history($_GET['cursor'] ?? '');
            }
            if (!isset($_GET['path'])) return $control->status();
            foreach (['path','head','hash'] as $key) {
                if (!is_string($_GET[$key] ?? null)) throw new RuntimeException('Invalid diff request.', 400);
            }
            return $control->diff($_GET['path'], $_GET['head'], $_GET['hash']);
        });
    }
}
