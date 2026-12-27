<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Mail\Providers\ProviderTransport;
use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class ProviderEvents
{
    public function __construct(private readonly string $dir, private readonly string $provider)
    {
        if (!ProviderTransport::supports($provider)) throw new RuntimeException('Unknown event provider.',400);
    }

    public function authorized(array $server): bool
    {
        $secret = Connections::load($this->dir)[$this->provider . 'SecretHash'] ?? '';
        $password = $server['PHP_AUTH_PW'] ?? '';
        return $secret !== '' && ($server['REQUEST_METHOD'] ?? '') === 'POST'
            && in_array($server['HTTPS'] ?? '', ['on','1'], true)
            && ($server['PHP_AUTH_USER'] ?? '') === $this->provider
            && is_string($password) && hash_equals($secret, hash('sha256', $password));
    }

    public function receive(array $data): void
    {
        if ($this->provider === 'brevo') {
            $reference = $data['message-id'] ?? null;
            $email = $data['email'] ?? null;
            $event = match ($data['event'] ?? '') {
                'delivered'=>'delivered',
                'hard_bounce'=>'bounced',
                'soft_bounce'=>'soft-bounce',
                'spam'=>'complained',
                default=>'',
            };
            if (!is_string($reference) || !preg_match('/^(?:<[^<>\s]{1,198}>|[^<>\s]{1,200})$/D',$reference)
                || !is_string($email) || !Connections::address($email) || $event === '') {
                throw new RuntimeException('Invalid delivery event.',400);
            }
            (new DeliveryQueue($this->dir))->providerEvent($this->provider,trim($reference,'<>'),$email,$event);
            return;
        }
        $reference = $data['MessageID'] ?? '';
        if (!is_string($reference) || !preg_match('/^[a-z0-9-]{1,150}$/iD', $reference)) {
            throw new RuntimeException('Invalid event reference.',400);
        }
        $kind = $data['RecordType'] ?? 'Inbound';
        if ($kind === 'Inbound') {
            $headers = $data['Headers'] ?? [];
            $sender = $data['FromFull']['Email'] ?? null;
            $subject = $data['Subject'] ?? '';
            $date = $data['Date'] ?? '';
            $text = $data['StrippedTextReply'] ?? $data['TextBody'] ?? '';
            if (!is_array($headers) || !is_string($sender) || !Connections::address($sender)
                || !is_string($subject) || !is_string($date) || !is_string($text)) throw new RuntimeException('Invalid reply.',400);
            $parents = $ids = [];
            foreach ($headers as $header) {
                if (!is_string($header['Name'] ?? null) || !is_string($header['Value'] ?? null)) continue;
                if (strcasecmp($header['Name'],'In-Reply-To') === 0) $parents[] = trim($header['Value']);
                if (strcasecmp($header['Name'],'Message-ID') === 0) $ids[] = trim($header['Value']);
            }
            if (count($parents) !== 1 || count($ids) > 1) return;
            $text = substr($text, 0, 8192);
            while (!preg_match('//u',$text)) $text = substr($text,0,-1);
            (new Threads($this->dir))->associate([[
                'from'=>$sender,'date'=>$date,'subject'=>$subject,'text'=>$text,
                'message-id'=>$ids[0] ?? '<' . $reference . '>','in-reply-to'=>$parents[0],
            ]],'Postmark');
            return;
        }
        $email = $kind === 'Delivery' ? ($data['Recipient'] ?? '') : ($data['Email'] ?? '');
        $event = match ($kind) {
            'Delivery'=>'delivered',
            'SpamComplaint'=>'complained',
            'Bounce'=>($data['TypeCode'] ?? null) === 1 ? 'bounced' : 'soft-bounce',
            default=>'',
        };
        if ($event === '' || !is_string($email) || !Connections::address($email)) {
            throw new RuntimeException('Invalid delivery event.',400);
        }
        (new DeliveryQueue($this->dir))->providerEvent($this->provider,$reference,$email,$event);
    }
}
