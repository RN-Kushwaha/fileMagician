<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Controllers;

use Closure;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Services\FieldValidator;
use FileMagician\Modules\Forms\Services\SubmissionService;
use FileMagician\Modules\Mail\Services\ProviderEvents;
use FileMagician\Modules\Mail\Services\Subscribers;
use RuntimeException;
use Throwable;

/** Public HTTP endpoint for the exported site, independent of the manager session. */
final class SubmissionController
{
    public static function dispatch(string $site, Closure $schema): never
    {
        ini_set('display_errors', '0');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

        try {
            if (isset($_GET['postmark']) || isset($_GET['brevo'])) {
                self::providerEvent($site, isset($_GET['brevo']) ? 'brevo' : 'postmark');
            }
            if (isset($_GET['subscription'])) self::subscription($site);
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                header('Allow: POST');
                self::reply(405, 'Use the form on the site.');
            }
            self::submit($site, $schema());
        } catch (Throwable $error) {
            if ($error->getCode() === 429) self::reply(429, 'Too many submissions. Please try again in a minute.');
            error_log('Form submission could not be stored. Check private storage permissions and capacity.');
            self::reply(503, 'We could not save your submission. Please try again later.');
        }
    }

    private static function providerEvent(string $site, string $provider): never
    {
        $events = new ProviderEvents(FormStorage::directory($site), $provider);
        if (!$events->authorized($_SERVER)) self::reply(403, 'Access denied.');
        $raw = file_get_contents('php://input', false, null, 0, 524289);
        if ($raw === false || strlen($raw) > 524288) self::reply(413, 'Event too large.');
        $event = json_decode($raw, true, 16);
        if (!is_array($event)) self::reply(400, 'Invalid event.');
        try {
            $events->receive($event);
        } catch (RuntimeException $error) {
            if ($error->getCode() === 400) self::reply(400, 'Invalid event.');
            throw $error;
        }
        http_response_code(200);
        exit;
    }

    private static function subscription(string $site): never
    {
        $token = is_string($_GET['subscription']) ? $_GET['subscription'] : '';
        $confirm = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['confirm_subscription'] ?? '') === '1';
        $redirect = '';
        $kind = (new Subscribers(FormStorage::directory($site)))->visit($token, $confirm, $redirect);
        if (!$kind) self::reply(410, 'This subscription link is no longer available.');
        if ($confirm) self::reply(200, $kind === 'verify' ? 'Your subscription is confirmed.' : 'You have unsubscribed.', $redirect);
        $label = $kind === 'verify' ? 'Confirm subscription' : 'Unsubscribe';
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $label . '</title><main><h1>' . $label . '</h1>'
            . '<form method="post" action="?subscription=' . $token . '"><button name="confirm_subscription" value="1">' . $label . '</button></form></main>';
        exit;
    }

    private static function submit(string $site, array $forms): never
    {
        $key = $_GET['form'] ?? null;
        if (!is_string($key) || !isset($forms[$key])) self::reply(404, 'Unknown form.');
        $form = $forms[$key];
        if (($_SERVER['CONTENT_LENGTH'] ?? 0) > 131072) self::reply(413, 'Your submission is too large.');
        $newsletter = $form['newsletter'] ?? null;
        $reserved = $newsletter ? ['_fm_check'=>true,'_fm_consent'=>true] : ['_fm_check'=>true];
        if (($_POST['_fm_check'] ?? null) !== '' || $_FILES || array_diff_key($_POST, $form['fields'], $reserved)) {
            self::reply(400, 'Please reload the page and try again.');
        }
        $values = [];
        foreach ($form['fields'] as $name => $field) {
            $value = $_POST[$name] ?? '';
            if (!is_string($value) || strlen($value) > 32768 || !preg_match('//u', $value) || str_contains($value, "\0")) {
                self::reply(400, 'Invalid field value.');
            }
            $values[$name] = str_replace("\r\n", "\n", trim($value));
        }
        $answers = [];
        foreach ($form['fields'] as $name => $field) {
            if ($field['when'] !== '' && $values[$field['when']] !== $field['equals']) continue;
            if (!FieldValidator::accepts($field, $values[$name])) self::reply(422, 'Please check ' . $field['label'] . '.');
            if ($values[$name] !== '') $answers[] = ['name'=>$name, 'label'=>$field['label'], 'value'=>$values[$name]];
        }
        if (!$answers) self::reply(422, 'Fill in at least one field.');
        if ($newsletter && ($_POST['_fm_consent'] ?? '') !== '1') self::reply(422, 'Please confirm your newsletter consent.');

        $signupEmail = $newsletter && isset($form['email']) ? ($values[$form['email']] ?? '') : '';
        $result = SubmissionService::capture($site, $form, $answers, $signupEmail);
        header('X-Submission-Reference: ' . $result['id']);
        self::reply(200, $form['success'], $form['thanks'] ?? '', $result['receipt']);
    }

    private static function reply(int $status, string $message, string $thanks = '', string $receipt = ''): never
    {
        $json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
        if ($thanks !== '' && !preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_-]+\.html$~D', $thanks)) $thanks = '';
        if (!$json && $status === 200 && $thanks !== '' && $receipt === '') {
            header('Location: ./' . $thanks, true, 303);
            exit;
        }
        http_response_code($status);
        if ($json) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['message'=>$message, 'thanks'=>$thanks, 'receipt'=>$receipt], JSON_THROW_ON_ERROR);
        } else {
            header('Content-Type: text/html; charset=UTF-8');
            echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>Form submission</title><main><h1>' . ($status === 200 ? 'Thank you' : 'Submission failed') . '</h1><p>'
                . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE) . '</p>';
            if ($receipt !== '') echo '<p><a download="submission-receipt.txt" href="data:text/plain;charset=utf-8,' . rawurlencode($receipt) . '">Download receipt</a></p>';
            if ($thanks !== '') echo '<p><a href="./' . htmlspecialchars($thanks, ENT_QUOTES | ENT_SUBSTITUTE) . '">Continue</a></p>';
            echo '<a href="./">Return home</a></main>';
        }
        exit;
    }
}
