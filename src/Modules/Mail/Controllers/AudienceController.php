<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Controllers;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Modules\Mail\DTOs\FormSite;
use FileMagician\Modules\Mail\Services\Subscribers;
use RuntimeException;

/** Handle the audience view of the authenticated form inbox. */
final class AudienceController
{
    public static function handle(FormSite $form): array
    {
        // A write also returns the filtered page. Validate both before changing storage.
        $status = $_GET['status'] ?? '';
        $query = $_GET['q'] ?? '';
        $filter = $_GET['list'] ?? '';
        $page = $_GET['page'] ?? '1';
        $sort = $_GET['sort'] ?? 'updated';
        $direction = $_GET['direction'] ?? 'desc';
        $export = $_GET['export'] ?? '';
        $write = $_SERVER['REQUEST_METHOD'] === 'POST';
        if (($status !== '' && !in_array($status, Subscribers::STATES, true))
            || !in_array($sort, ['email','list','status','tags','updated'], true)
            || !in_array($direction, ['asc','desc'], true)
            || !is_string($query) || !preg_match('/^.{0,256}$/usD', $query)
            || !is_string($filter) || strlen($filter) > 40 || !preg_match('//u', $filter)
            || !is_string($page) || !preg_match('/^[0-9]+$/D', $page)
            || !in_array($export, ['', '0', '1'], true) || ($write && $export === '1')) {
            throw new RuntimeException('Check the subscriber filters and page.', 400);
        }
        $filter = trim($filter);
        $subscribers = new Subscribers($form->directory);
        if ($export === '1') {
            return ['records'=>$subscribers->list($status, $query, $filter, static fn($item) => [
                'email'=>$item['email'],'list'=>$item['list'],'status'=>$item['status'],'tags'=>implode(', ', $item['tags']),
                'consent'=>json_encode($item['consent'], JSON_THROW_ON_ERROR),
            ], $sort, $direction)];
        }
        $notice = $write ? self::save($subscribers) : '';
        return $subscribers->page($status, $query, $filter, (int)$page, $sort, $direction)
            + ['notice'=>$notice, 'writable'=>Projects::mode() !== 'readonly'];
    }

    private static function save(Subscribers $subscribers): string
    {
        $action = $_POST['action'] ?? 'update';
        if ($action === 'import') {
            $list = $_POST['list'] ?? null;
            $csv = $_POST['csv'] ?? null;
            if (!is_string($list) || !is_string($csv) || strlen($csv) > 130000) {
                throw new RuntimeException('Choose a subscriber list and a small CSV file.', 400);
            }
            $result = $subscribers->import($list, self::addresses($csv));
            return 'Imported ' . $result['added'] . ' pending subscribers. Skipped ' . $result['skipped'] . '.';
        }
        $id = $_POST['id'] ?? null;
        $next = $_POST['status'] ?? null;
        $tags = $_POST['tags'] ?? '';
        if ($action !== 'update' || !is_string($id) || !is_string($next)
            || !is_string($tags) || strlen($tags) > 800 || !preg_match('//u', $tags)) {
            throw new RuntimeException('Choose a subscriber and status.', 400);
        }
        $subscribers->update($id, $next, array_filter(array_map('trim', explode(',', $tags)), 'strlen'));
        return 'Subscriber saved.';
    }

    private static function addresses(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) $csv = substr($csv, 3);
        $csv = str_replace(["\r\n", "\r"], "\n", $csv);
        $stream = fopen('php://memory', 'w+');
        if (!$stream) throw new RuntimeException('Cannot read the subscriber CSV.', 500);
        try {
            if (fwrite($stream, $csv) !== strlen($csv) || !rewind($stream)) {
                throw new RuntimeException('Cannot read the subscriber CSV.', 500);
            }
            $emails = [];
            while (($row = fgetcsv($stream, escape:'')) !== false) {
                $email = trim($row[0] ?? '');
                if ($email === '' || in_array(strtolower($email), ['email','email address'], true)) continue;
                if (count($emails) >= Subscribers::IMPORT_LIMIT) {
                    throw new RuntimeException('Import up to ' . Subscribers::IMPORT_LIMIT . ' addresses.', 400);
                }
                $emails[] = $email;
            }
            return $emails;
        } finally {
            fclose($stream);
        }
    }
}
