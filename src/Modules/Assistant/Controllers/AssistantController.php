<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Controllers;

use FileMagician\Core\Storage\StageLocation;
use FileMagician\Modules\Assistant\Repositories\AssistantStore;
use FileMagician\Modules\Assistant\Services\Assistant;
use FileMagician\Modules\Assistant\Services\Context;
use RuntimeException;

final class AssistantController
{
    public static function dispatch(): never
    {
        header('Cache-Control: no-store');
        if (!StageLocation::id()) respond(static function () { throw new RuntimeException('Open a staging workspace first.',403); });
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $stageName = StageLocation::name();
            require __DIR__ . '/../Views/index.php';
            exit;
        }
        if (($_POST['action'] ?? '') !== 'preview' && ($_POST['action'] ?? '') !== 'send') session_write_close();
        respond(self::handle(...));
    }

    private static function field(string $key): string
    {
        $value = $_POST[$key] ?? '';
        if (!is_string($value) || strlen($value)>32768 || !preg_match('//u',$value)) {
            throw new RuntimeException('Invalid assistant input.',400);
        }
        return $value;
    }

    private static function items(string $key): array
    {
        $items = json_decode(self::field($key),true,5);
        if (!is_array($items) || !array_is_list($items)) throw new RuntimeException('Invalid selection.',400);
        return $items;
    }

    /** Only a short-lived, single-use handle leaves the session. Never store excerpts there. */
    private static function review(Assistant $assistant, string $action, string $confirm): array
    {
        $reviews = array_filter($_SESSION['assistantReviews'] ?? [], static fn($item)=>$item['expires'] > time());
        $mode = self::field('mode');
        $prompt = self::field('prompt');
        $selection = self::items('selection');
        if ($action === 'preview') {
            $draft = $assistant->request($mode,$prompt,$selection,null);
            $token = bin2hex(random_bytes(32));
            $reviews[$token] = ['digest'=>$draft['digest'],'expires'=>time()+600];
            $_SESSION['assistantReviews'] = array_slice($reviews,-10,null,true);
            $draft['digest'] = $token;
            return $draft;
        }
        $review = $reviews[$confirm] ?? null;
        unset($reviews[$confirm]);
        $_SESSION['assistantReviews'] = $reviews;
        // Consume under the session lock before any billable I/O, including failed requests.
        if (!session_write_close() || !$review) {
            throw new RuntimeException('Review expired or already used. Preview the request again.',409);
        }
        return $assistant->request($mode,$prompt,$selection,$review['digest']);
    }

    private static function handle(): array
    {
        $store = new AssistantStore();
        $assistant = new Assistant($store);
        $action = self::field('action');
        $confirm = self::field('confirm');
        $id = self::field('id');
        if (in_array($action,['configure','remove','task'],true) && $confirm !== StageLocation::id()) {
            throw new RuntimeException('Confirm the selected workspace.',400);
        }
        $tasks = [];
        if (!\defined('FM_PACKAGED')) {
            if ($action === 'task') return \FileMagician\Modules\Assistant\Services\LocalTasks::run($id);
            if ($action === 'status') $tasks = \FileMagician\Modules\Assistant\Services\LocalTasks::available();
        }
        return match ($action) {
            'status'=>['settings'=>$store->settings(),'history'=>$store->history(),'tasks'=>$tasks],
            'configure','remove'=>$store->configure(self::field('version'),self::field('provider'),
                trim(self::field('model')),trim(self::field('key')),$action==='remove'),
            'browse'=>(new Context())->browse(workspace(),self::field('folder')),
            'preview','send'=>self::review($assistant,$action,$confirm),
            'details'=>$store->get($id),
            'apply'=>$confirm === $id ? $assistant->apply(workspace(),$id,self::items('approved'))
                : throw new RuntimeException('Confirm the selected proposal.',400),
            'task'=>throw new RuntimeException('Local task unavailable.',403),
            default=>throw new RuntimeException('Unknown assistant action.',400),
        };
    }
}
