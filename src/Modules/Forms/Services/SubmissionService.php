<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Services;

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Services\Subscribers;
use Throwable;

/** Store the submission even when subsequent mail or newsletter processing fails. */
final class SubmissionService
{
    /** @return array{id:string, receipt:string} */
    public static function capture(string $site, array $form, array $answers, string $signupEmail): array
    {
        $replyAddresses = [];
        foreach ($answers as $answer) {
            if ($form['fields'][$answer['name']]['type'] === 'email' && Connections::address($answer['value'])) {
                $replyAddresses[] = $answer['value'];
            }
        }
        $entry = ['form'=>$form['title'], 'page'=>$form['page'], 'kind'=>$form['kind'],
            'received'=>gmdate('c'), 'answers'=>$answers, 'signupField'=>$form['email'],
            'replyAddress'=>count($replyAddresses) === 1 ? $replyAddresses[0] : '',
            'site'=>['name'=>$form['siteName'] ?? '', 'logo'=>$form['siteLogo'] ?? '']];
        $intent = null;
        $directory = FormStorage::directory($site);
        try {
            $intent = FormActions::prepare($directory, $form, $entry);
        } catch (Throwable) {
            error_log('Form mail settings could not be read. Continuing with submission capture.');
        }
        $id = FormStorage::receive($site, $entry, $intent);
        $newsletter = $form['newsletter'] ?? null;
        if ($newsletter) {
            try {
                (new Subscribers($directory))->register($newsletter, $entry, $id, $signupEmail);
            } catch (Throwable) {
                error_log('Could not process newsletter signup for form submission ' . $id);
            }
        }
        try {
            $queue = new DeliveryQueue($directory);
            if ($intent !== null) {
                for ($i = 0; $i < 8 && ($job = $queue->materializeIntake($id)) !== null; ++$i) $queue->run('immediate', $job);
            }
            if (Connections::load($directory)['execution'] === 'request') {
                $queue->run('request', $queue->materializeIntake());
            }
            $queue->prune(daily:true);
        } catch (Throwable) {
            error_log('Mail processing could not complete for form submission ' . $id);
        }
        $receipt = !empty($entry['downloadReceipt']) ? $entry['form'] . "\n" . $entry['received'] . "\nReference: " . $id : '';
        return ['id'=>$id, 'receipt'=>$receipt];
    }
}
