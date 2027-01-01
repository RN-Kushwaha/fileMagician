<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class Subscribers
{
    public const STATES = ['pending','active','unsubscribed','bounced','complained','blocked'];

    public const IMPORT_LIMIT = 500;

    private readonly SiteDatabase $db;

    public function __construct(private readonly string $dir)
    {
        $this->db = SiteDatabase::open($dir);
    }

    private function member(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) throw new RuntimeException('Choose a subscriber.', 400);
        return $this->db->get('subscribers', $id);
    }

    public function matching(string $status, string $query, string $list): \Generator
    {
        foreach ($this->db->records('subscribers') as $id=>$row) {
            $record = $this->readMatch($row, $status, $query, $list);
            if ($record !== null) yield $id => $record;
        }
    }

    private function readMatch(?array $record, string $status, string $query, string $list): ?array
    {
        if (!$record || ($list !== '' && $record['list'] !== $list)) return null;
        if ($query !== '' && stripos($record['email'] . ' ' . $record['list'] . ' ' . implode(' ', $record['tags']), $query) === false) {
            return null;
        }
        if (in_array($record['status'], ['pending','active'], true)) {
            $suppression = $this->db->get('suppressions', $this->suppressionId($record['email']));
            if ($suppression) $record['status'] = $suppression['status'];
        }
        if ($status !== '' && $status !== $record['status']) return null;
        unset($record['verify'], $record['unsubscribe'], $record['policy']);
        return $record;
    }

    private static function sortKey(array $record, string $sort): string|int
    {
        return $sort === 'tags' ? implode(', ', $record['tags']) : $record[$sort];
    }

    private static function order(array &$keys, string $sort, string $direction): void
    {
        $flags = $sort === 'updated' ? SORT_NUMERIC : SORT_NATURAL | SORT_FLAG_CASE;
        if ($direction === 'asc') asort($keys, $flags);
        else arsort($keys, $flags);
    }

    public function page(string $status, string $query, string $list, int $page, string $sort = 'updated', string $direction = 'desc'): array
    {
        // Keep only sort keys across the full scan. Recheck the selected rows in case
        // a subscription or suppression changed during pagination.
        $keys = [];
        foreach ($this->matching($status, $query, $list) as $id => $record) {
            $keys[$id] = self::sortKey($record, $sort);
        }
        self::order($keys, $sort, $direction);
        $total = count($keys);
        $page = max(1, min($page, (int)ceil($total / 25)));
        $records = [];
        foreach (array_slice($keys, ($page - 1) * 25, 25, true) as $id => $_) {
            $record = $this->readMatch($this->member($id), $status, $query, $list);
            if ($record !== null) $records[] = $record;
        }
        return compact('records', 'total', 'page');
    }

    public function list(string $status = '', string $query = '', string $list = '', ?callable $project = null,
        string $sort = 'updated', string $direction = 'desc'): array
    {
        $items = $keys = [];
        foreach ($this->matching($status, $query, $list) as $record) {
            $keys[] = self::sortKey($record, $sort);
            $items[] = $project ? $project($record) : $record;
        }
        self::order($keys, $sort, $direction);
        return array_map(static fn($index) => $items[$index], array_keys($keys));
    }

    private static function memberId(string $list, string $email): string
    {
        return hash('sha256', $list . "\0" . strtolower($email));
    }

    public function register(array $policy, array $entry, string $submission, string $email): void
    {
        if (!Connections::address($email)) return;
        $result = $this->db->transaction(function () use ($policy, $entry, $submission, $email) {
            if ($this->suppressed($email)) return null;
            $id = self::memberId($policy['list'], $email);
            $record = $this->member($id);
            if ($record && $record['status'] !== 'pending') return null;
            if (!$record && $this->db->count('subscribers') >= 5000) return null;
            $now = time();
            if ($record && ($record['lastVerification'] ?? 0) > $now - 900) return null;
            $record ??= ['id'=>$id,'email'=>$email,'list'=>$policy['list'],'status'=>'pending','tags'=>[],
                'consent'=>[], 'updated'=>$now];
            $record['tags'] = array_values(array_unique([...$record['tags'], ...($entry['tags'] ?? [])]));
            $record['consent'][] = ['event'=>'signup','at'=>$now,'wording'=>$policy['consent'],
                'source'=>$entry['page'], 'submission'=>$submission];
            $record['consent'] = array_slice($record['consent'], -24);
            $record['updated'] = $now;
            $record['disclosed'] = true;
            $record['submission'] = $submission;
            // Store one private copy per deployed policy, regardless of the list size.
            $digest = hash('sha256', json_encode($policy, JSON_THROW_ON_ERROR));
            if (!$this->db->has('signup_policies', $digest)) $this->db->put('signup_policies', $digest, $policy);
            $record['policy'] = ['snapshot'=>$digest,'connection'=>$policy['connection'],'expiry'=>$policy['expiry']];
            $previous = $record['verify'] ?? '';
            if ($policy['optIn'] === 'single') {
                unset($record['verify']);
                $record['status'] = 'active';
                $record['consent'][] = ['event'=>'activated','at'=>$now,'source'=>'single opt-in'];
                $mail = $this->makeWelcome($record);
            } else {
                $mail = $this->makeVerification($record);
            }
            $this->db->put('subscribers', $id, $record);
            if ($previous !== '' && $previous !== ($record['verify'] ?? '')) $this->db->remove('subscription_links', $previous);
            return $mail;
        });
        if ($result) $this->send(...$result);
    }

    private function link(array &$record, string $kind, int $expires): string
    {
        $token = bin2hex(random_bytes(32));
        $digest = hash('sha256', $token);
        $record[$kind] = $digest;
        $this->db->put('subscription_links', $digest, ['member'=>$record['id'],'kind'=>$kind,'expires'=>$expires]);
        $base = Connections::load($this->dir)['publicUrl'] ?? '';
        return rtrim($base, '/') . '/forms.php?subscription=' . $token;
    }

    private function makeVerification(array &$record): ?array
    {
        if (!$this->canSend()) return null;
        $record['lastVerification'] = time();
        $url = $this->link($record, 'verify', time() + 3600 * $record['policy']['expiry']);
        return [$record, 'verify', $url];
    }

    private function makeWelcome(array &$record): ?array
    {
        if (!$this->canSend()) return null;
        $url = $this->link($record, 'unsubscribe', 0);
        return [$record, 'welcome', $url];
    }

    private function canSend(): bool
    {
        $settings = Connections::load($this->dir);
        return ($settings['publicUrl'] ?? '') !== '' && (Connections::local() || ($settings['formActions'] ?? 'disabled') !== 'disabled');
    }

    private function send(array $record, string $kind, string $url): void
    {
        $capture = Connections::local() || (Connections::load($this->dir)['formActions'] ?? 'disabled') !== 'live';
        $verify = $kind === 'verify';
        $policy = $this->policy($record);
        $template = $policy[$verify ? 'verification' : 'welcome'] ?? [];
        $message = EmailTemplate::subscription($template, $policy['siteName'] ?? '', $verify, $url, $record['submission'], $policy['siteLogo'] ?? '');
        $queue = new DeliveryQueue($this->dir);
        $id = $queue->enqueue($record['email'], $message['subject'], $message['text'], $message['html'], $record['policy']['connection'],
            !$capture, submission:$record['submission'], action:'form-newsletter-' . $kind . '-' . $record[$verify ? 'verify' : 'unsubscribe'],
            captureOnly:$capture, subscriber:$record['id']);
        $queue->run('immediate', $id);
    }

    public function campaignLink(string $id): array
    {
        return $this->db->transaction(function () use ($id) {
            $member = $this->member($id);
            $base = Connections::load($this->dir)['publicUrl'];
            if (!$member || $member['status'] !== 'active' || $this->suppressed($member['email']) || !$base) {
                throw new RuntimeException('The audience changed. Preview again.', 409);
            }
            // Each campaign has its own opt-out link. Sending it must not invalidate a previous link.
            $token = bin2hex(random_bytes(32));
            $this->db->put('subscription_links', hash('sha256', $token), [
                'member'=>$id,'kind'=>'unsubscribe','expires'=>0,'campaign'=>true,'submission'=>$member['submission'],
            ]);
            $policy = $this->policy($member);
            return ['url'=>$base . '/forms.php?subscription=' . $token,'submission'=>$member['submission'],
                'siteName'=>$policy['siteName'] ?? '', 'siteLogo'=>$policy['siteLogo'] ?? ''];
        });
    }

    public function allows(string $id, string $action): bool
    {
        $record = $this->member($id);
        if (!$record || $this->suppressed($record['email'])) return false;
        if (str_starts_with($action, 'campaign-')) return $record['status'] === 'active' && str_ends_with($action, '-' . $id);
        if (str_starts_with($action, 'form-newsletter-verify-')) {
            if ($record['status'] !== 'pending' || empty($record['verify']) || 'form-newsletter-verify-' . $record['verify'] !== $action) return false;
            $link = $this->db->get('subscription_links', $record['verify']);
            return $link && $link['member'] === $id && $link['expires'] > time();
        }
        return $record['status'] === 'active' && 'form-newsletter-welcome-' . ($record['unsubscribe'] ?? '') === $action;
    }

    private function policy(array $record): array
    {
        return $this->db->get('signup_policies', $record['policy']['snapshot']) ?? [];
    }

    public function visit(string $token, bool $confirm, string &$redirect = ''): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
        $digest = hash('sha256', $token);
        $result = $this->db->transaction(function () use ($digest, $confirm, &$redirect) {
            $link = $this->db->get('subscription_links', $digest);
            if (!$link || ($link['expires'] && $link['expires'] <= time())) return null;
            $record = $this->member($link['member']);
            $kind = $link['kind'];
            $expected = $kind === 'verify' ? 'pending' : 'active';
            $campaign = !empty($link['campaign']) && $kind === 'unsubscribe' && ($record['submission'] ?? '') === $link['submission'];
            if (!$record || $record['status'] !== $expected || (!$campaign && ($record[$kind] ?? '') !== $digest)
                || $kind === 'verify' && $this->suppressed($record['email'])) return null;
            if (!$confirm) return [$kind, null];
            $redirect = $this->policy($record)[$kind === 'verify' ? 'confirmedPage' : 'unsubscribedPage'] ?? '';
            $record['status'] = $kind === 'verify' ? 'active' : 'unsubscribed';
            $record['updated'] = time();
            $record['consent'][] = ['event'=>$record['status'],'at'=>time(),'source'=>'email link'];
            unset($record[$kind]);
            $mail = $kind === 'verify' ? $this->makeWelcome($record) : null;
            $this->db->put('subscribers', $record['id'], $record);
            $this->db->remove('subscription_links', $digest);
            return [$kind, $mail];
        });
        if (!$result) return null;
        [$kind,$mail] = $result;
        if ($mail) {
            try { $this->send(...$mail); }
            catch (\Throwable) { error_log('Could not queue subscriber welcome email.'); }
        }
        return $kind;
    }

    public function import(string $list, array $emails): array
    {
        if (!preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $list) || count($emails) > self::IMPORT_LIMIT) {
            throw new RuntimeException('Choose a list reference and import up to 500 addresses.', 400);
        }
        return $this->db->transaction(function () use ($list, $emails) {
            $pending = [];
            $skipped = 0;
            foreach ($emails as $email) {
                if (!is_string($email) || !Connections::address(trim($email))) {
                    ++$skipped;
                    continue;
                }
                $email = trim($email);
                $id = self::memberId($list, $email);
                if ($this->suppressed($email) || $this->db->has('subscribers', $id) || isset($pending[$id])) {
                    ++$skipped;
                    continue;
                }
                $pending[$id] = ['id'=>$id,'email'=>$email,'list'=>$list,'status'=>'pending','tags'=>[],
                    'consent'=>[['event'=>'imported','source'=>'CSV import','at'=>time()]], 'updated'=>time()];
            }
            if ($this->db->count('subscribers') + count($pending) > 5000) {
                throw new RuntimeException('The import would exceed the subscriber limit.', 409);
            }
            foreach ($pending as $id=>$record) $this->db->put('subscribers', $id, $record);
            return ['added'=>count($pending),'skipped'=>$skipped];
        });
    }

    private function suppressionId(string $email): string
    {
        return hash('sha256', strtolower($email));
    }

    private function suppressed(string $email): bool
    {
        return $this->db->has('suppressions', $this->suppressionId($email));
    }

    public function suppress(string $email, string $status, string $source): void
    {
        $this->db->transaction(function () use ($email,$status,$source) {
            $this->db->put('suppressions', $this->suppressionId($email), ['status'=>$status,'at'=>time()]);
            $ids = $this->db->run('SELECT id FROM subscribers WHERE email=?', [$email])->fetchAll(\PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                $record = $this->member($id);
                if (!in_array($record['status'], ['pending','active'],true)) continue;
                $record['updated'] = time();
                $record['status'] = $status;
                $record['consent'][] = ['event'=>$status,'at'=>time(),'source'=>$source];
                $this->db->put('subscribers', $id, $record);
            }
        });
    }

    public function update(string $id, string $status, array $tags): void
    {
        if (!in_array($status, self::STATES, true)) throw new RuntimeException('Choose a subscriber status.', 400);
        $this->db->transaction(function () use ($id, $status, $tags) {
            $record = $this->member($id) ?? throw new RuntimeException('The subscriber no longer exists.', 404);
            if ($status === 'active' && $record['status'] !== 'active' || $status === 'pending' && $record['status'] !== 'pending') {
                throw new RuntimeException('Subscription status requires a new signup and its consent flow.', 409);
            }
            if ($record['status'] !== $status) $record['consent'][] = ['event'=>$status,'at'=>time(),'source'=>'Mail workspace'];
            if (in_array($status, ['bounced','complained','blocked'], true)) {
                $this->db->put('suppressions', $this->suppressionId($record['email']), ['status'=>$status,'at'=>time()]);
            }
            $record['status'] = $status;
            $record['tags'] = array_values(array_unique(array_slice($tags, 0, 20)));
            $record['updated'] = time();
            $this->db->put('subscribers', $id, $record);
        });
    }
}
