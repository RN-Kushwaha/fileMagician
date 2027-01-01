<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class Recipients
{
    public const LIMIT = 50;
    public const FIELD_BYTES = self::LIMIT * 256;

    /** Normalize once at the queue boundary. Never promote a blind copy into a visible field. */
    public static function normalize(string $to, string $cc, string $bcc): array
    {
        $seen = [];
        $result = [];
        foreach (compact('to','cc','bcc') as $field => $raw) {
            if (strlen($raw) > self::FIELD_BYTES || preg_match('/[\x00-\x1f\x7f]/', $raw)) {
                throw new RuntimeException('Check the recipient addresses.', 400);
            }
            $addresses = [];
            foreach (explode(',', $raw) as $part) {
                $address = trim($part);
                if ($address === '') continue;
                if (!Connections::address($address)) {
                    throw new RuntimeException('Enter valid email addresses in ' . ucfirst($field) . '.', 400);
                }
                $key = strtolower($address);
                if (isset($seen[$key]) && $seen[$key] !== $field) {
                    throw new RuntimeException('Use each address in only one of To, Cc or Bcc.', 400);
                }
                $seen[$key] = $field;
                if (count($seen) > self::LIMIT) {
                    throw new RuntimeException('Use at most ' . self::LIMIT . ' recipients per message.', 400);
                }
                $addresses[$key] ??= $address;
            }
            $result[$field] = implode(', ', $addresses);
        }
        if ($result['to'] === '') throw new RuntimeException('Add at least one To address.', 400);
        return $result + ['recipientCount'=>count($seen)];
    }

    /** Single-address jobs created before copy support have only a To string. */
    public static function lists(array $job): array
    {
        $lists = [];
        foreach (['to','cc','bcc'] as $field) {
            if (!empty($job[$field])) $lists[$field] = explode(', ', $job[$field]);
        }
        return $lists;
    }

    public static function includes(array $job, string $email): bool
    {
        foreach (self::lists($job) as $addresses) {
            foreach ($addresses as $address) {
                if (strcasecmp($email,$address) === 0) return true;
            }
        }
        return false;
    }
}
