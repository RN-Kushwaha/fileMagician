<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Mail\DTOs\FormSite;
use FileMagician\Modules\Mail\Repositories\TemplateStore;
use FileMagician\Modules\Mail\Services\Campaigns;
use RuntimeException;

/** Handle the campaign view of the authenticated form inbox. */
final class CampaignController
{
    public static function handle(FormSite $form): array
    {
        if (Projects::mode() === 'readonly') throw new RuntimeException('This workspace is read-only.', 403);
        $dir = $form->directory;
        $campaigns = new Campaigns($dir);
        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            return ['items'=>$campaigns->list(),'templates'=>(new TemplateStore($dir))->list()];
        }
        $field = static function (string $name): string {
            $value = $_POST[$name] ?? '';
            if (!is_string($value) || strlen($value) > 256) throw new RuntimeException('Check the campaign fields.',400);
            return trim($value);
        };
        $action = $field('action');
        if ($action === 'change') {
            $campaigns->change($field('id'), $field('state'));
            return ['notice'=>'Campaign updated.'];
        }
        $preview = $campaigns->preview($field('list'),$field('tag'),$field('template'),$field('reference'));
        if ($action === 'preview') {
            $preview['members'] = array_values($preview['members']);
            return $preview;
        }
        if ($action !== 'schedule') throw new RuntimeException('Choose a campaign action.',400);
        $campaigns->schedule($preview, $field('revision'), (int)$field('start'), (int)$field('interval'), $field('confirm') === '1');
        return ['notice'=>'Campaign scheduled.'];
    }
}
