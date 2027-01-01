<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Receiver;

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\Providers\ImapMailbox;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Services\Threads;
use RuntimeException;
use Throwable;

/** Run a bounded cron pass or poll the deployed site's queue until stopped. */
final class Worker
{
    public static function run(string $site, array $argv): int
    {
        try {
            if (!in_array($argv[1] ?? '', ['cron','worker'], true) || !isset($argv[2]) || !is_dir($argv[2])) {
                throw new RuntimeException('Usage: php forms.php cron|worker /absolute/document/root');
            }
            if (($argv[3] ?? '') !== '--allow-live') define('FM_MAIL_FORCE_CAPTURE', true);
            $_SERVER['DOCUMENT_ROOT'] = $argv[2];
            $directory = FormStorage::directory($site);
            $queue = new DeliveryQueue($directory);
            // Keep one scheduler per deployment, including during cleanup and IMAP sync.
            $path = $directory . '/scheduler.lock';
            if (is_link($path) || !($lock = @fopen($path, 'c+b'))) throw new RuntimeException('Cannot open scheduler lock.');
            if (!flock($lock, LOCK_EX | LOCK_NB, $blocked)) {
                if ($blocked) return 0;
                throw new RuntimeException('Cannot lock the mail scheduler.');
            }
            $nextCleanup = 0;
            $method = $argv[1];
            do {
                if (Connections::load($directory)['execution'] !== $method) {
                    throw new RuntimeException('Select this processing method in Mail settings first.');
                }
                // Stop taking new work after 30 seconds. Never interrupt a provider handoff.
                $deadline = hrtime(true) + 30_000_000_000;
                for ($i = 0; $i < 5 && hrtime(true) < $deadline; ++$i) {
                    $intake = $queue->materializeIntake();
                    if (hrtime(true) >= $deadline || !$queue->run($method, $intake)) break;
                }
                if (time() >= $nextCleanup) {
                    $queue->prune(daily:true);
                    (new Threads($directory))->purgeTrash();
                    $nextCleanup = time() + 3600;
                }
                try {
                    (new ImapMailbox($directory))->syncDue();
                } catch (Throwable) {
                    error_log('Mailbox sync failed. Check the connection in Mail. The next scheduled pass will retry.');
                }
                if ($method === 'worker') sleep(5);
            } while ($method === 'worker');
            return 0;
        } catch (Throwable $error) {
            fwrite(STDERR, $error instanceof RuntimeException ? $error->getMessage() . "\n" : "Mail worker could not process the queue.\n");
            return 1;
        }
    }
}
