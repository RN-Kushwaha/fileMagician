<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Providers;

use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\Recipients;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

final class Transport
{
    private static function message(array $job, array $connection): PHPMailer
    {
        $message = new PHPMailer(true);
        $message->CharSet = 'UTF-8';
        $message->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;
        $message->XMailer = ' ';
        $message->setFrom($connection['from'], $connection['sender'], false);
        $replyTo = $job['replyTo'] ?? '';
        if ($replyTo === '') $replyTo = $connection['replyTo'];
        if ($replyTo !== '') $message->addReplyTo($replyTo);
        foreach (Recipients::lists($job) as $field => $addresses) {
            foreach ($addresses as $address) {
                match ($field) {
                    'to' => $message->addAddress($address),
                    'cc' => $message->addCC($address),
                    'bcc' => $message->addBCC($address),
                };
            }
        }
        $message->MessageID = $job['messageId'] ?? '<' . $job['id'] . '.' . bin2hex(random_bytes(8)) . '@' . substr($connection['from'], strrpos($connection['from'], '@') + 1) . '>';
        if (str_starts_with($job['action'] ?? '', 'form-')) $message->addCustomHeader('Auto-Submitted','auto-generated');
        $message->Subject = $job['subject'];
        $message->Body = $job['text'];
        if ($job['html'] !== '') {
            $message->isHTML(true);
            $message->Body = $job['html'];
            $message->AltBody = $job['text'];
        }
        if ($job['attachment']) {
            $message->addStringAttachment(base64_decode($job['attachment']['bytes'], true), $job['attachment']['name'],
                PHPMailer::ENCODING_BASE64, 'application/octet-stream');
        }
        return $message;
    }

    public static function templateEml(array $content, string $to): string
    {
        $job = $content + ['id'=>bin2hex(random_bytes(16)), 'to'=>$to, 'attachment'=>[]];
        $message = self::message($job, ['from'=>'preview@example.invalid','sender'=>'Email template','replyTo'=>'']);
        $message->isSMTP();
        $message->preSend();
        return $message->getSentMIMEMessage();
    }

    private static function smtp(PHPMailer $message, array $connection): SmtpAttempt
    {
        if (!extension_loaded('openssl') || !function_exists('stream_socket_client')) {
            throw new RuntimeException('Enable OpenSSL and outbound socket connections on this host.', 503);
        }
        $addresses = @dns_get_record($connection['host'], DNS_A | DNS_AAAA) ?: [];
        $ip = '';
        foreach ($addresses as $address) {
            $candidate = $address['ip'] ?? $address['ipv6'] ?? '';
            // PHP 8.1 exports can capture mail. Live SMTP needs the stricter global-range filter.
            if (!defined('FILTER_FLAG_GLOBAL_RANGE')) {
                throw new RuntimeException('Live SMTP needs PHP 8.2 or later.', 503);
            }
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                $ip = isset($address['ipv6']) ? '[' . $candidate . ']' : $candidate;
                break;
            }
        }
        if ($ip === '') throw new RuntimeException('The SMTP hostname must resolve to a public address.', 503);
        $message->isSMTP();
        $message->Host = $ip;
        $message->Port = $connection['port'];
        $message->Timeout = $connection['timeout'];
        $message->SMTPAutoTLS = false;
        $message->SMTPSecure = $connection['tls'] === 'smtps' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $message->SMTPAuth = true;
        $message->Username = $connection['username'];
        $message->Password = $connection['password'];
        $message->SMTPOptions = ['ssl'=>['peer_name'=>$connection['host'], 'verify_peer'=>true, 'verify_peer_name'=>true]];
        $smtp = new SmtpAttempt();
        $smtp->Timelimit = $connection['timeout'];
        $message->setSMTPInstance($smtp);
        return $smtp;
    }

    public static function check(array $connection): string
    {
        $mode = Connections::mode($connection);
        if ($mode === 'disabled') return 'This connection is disabled.';
        if ($mode === 'capture') return 'Capture is ready. Test mail stays on this host.';
        if ($mode === 'mail') return function_exists('mail')
            ? 'PHP mail is available. Send a test to check local handoff.'
            : 'PHP mail is unavailable. Ask your host to enable it or use SMTP.';
        if (ProviderTransport::supports($mode)) return ProviderTransport::check($connection);
        $message = new PHPMailer(true);
        $smtp = self::smtp($message, $connection);
        try {
            $message->smtpConnect();
            return 'SMTP connected using TLS and authenticated.';
        } catch (\Throwable) {
            throw new RuntimeException(self::smtpFailure($smtp)['detail'], 503);
        } finally {
            $message->smtpClose();
        }
    }

    private static function smtpFailure(SmtpAttempt $smtp): array
    {
        $code = $smtp->responseCode;
        $stage = $smtp->stage;
        if ($smtp->accepted) return ['state'=>'accepted','detail'=>'The SMTP server accepted the message.'];
        if ($stage === 'DATA END' && ($code < 400 || $code >= 600)) {
            return ['state'=>'uncertain','detail'=>'The connection ended before the final SMTP response. Check with the provider before retrying.'];
        }
        if (in_array($stage, ['AUTH','Username','Password','User & Password','STARTTLS'], true)) {
            return ['state'=>'failed','detail'=>'SMTP authentication or TLS failed. Check the credentials, encryption and port.'];
        }
        $state = $code >= 500 && $code < 600 ? 'failed' : 'temporary';
        return ['state'=>$state,'detail'=>$code >= 400 && $code < 600
            ? 'The SMTP server rejected the request (SMTP ' . $code . '). Check the sender and provider settings.'
            : 'SMTP connection failed. Check DNS, port and hosting restrictions.'];
    }

    public static function send(array $job, array $connection, string $mode): array
    {
        if ($mode === 'capture' && $job['simulation'] !== '') {
            return ['state'=>$job['simulation'],'detail'=>'Simulated ' . $job['simulation'] . ' failure.'];
        }
        if ($mode === 'capture' && !empty($job['rawMime'])) {
            $source = base64_decode($job['rawMime'], true);
            $mime = json_decode(json_encode($source, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),true,16,JSON_THROW_ON_ERROR);
            return ['state'=>'captured','detail'=>'Captured by the local SMTP listener.','mime'=>$mime];
        }
        if (ProviderTransport::supports($mode)) return ProviderTransport::send($job,$connection);
        $message = self::message($job, $connection);
        if ($mode === 'capture') {
            $message->isSMTP();
            $message->preSend();
            return ['state'=>'captured','detail'=>'Captured on this host.','mime'=>$message->getSentMIMEMessage()];
        }
        if ($mode === 'mail') {
            if (!function_exists('mail')) return ['state'=>'failed','detail'=>'PHP mail is disabled on this host.'];
            try {
                $message->isMail();
                @$message->send();
                return ['state'=>'accepted','detail'=>'PHP mail accepted the handoff.'];
            } catch (\Throwable) {
                return ['state'=>'uncertain','detail'=>'PHP mail did not confirm the handoff. Check your host logs.'];
            }
        }
        try {
            $smtp = self::smtp($message, $connection);
        } catch (RuntimeException $error) {
            return ['state'=>'failed','detail'=>$error->getMessage()];
        }
        try {
            @$message->send();
            return ['state'=>'accepted','detail'=>'The SMTP server accepted the message.'];
        } catch (\Throwable) {
            return self::smtpFailure($smtp);
        } finally {
            @$message->smtpClose();
        }
    }
}
