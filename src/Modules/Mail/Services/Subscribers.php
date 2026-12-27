<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class Subscribers
{
    public const STATES = ['pending','active','unsubscribed','bounced','complained','blocked'];

    public const IMPORT_LIMIT = 500;

    public function __construct(private readonly string $dir) {}

    private function path(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) throw new RuntimeException('Choose a subscriber.', 400);
        return $this->dir . '/subscriber-' . $id . '.state';
    }

    private function tokenPath(string $digest): string
    {
        return $this->dir . '/subscription-link-' . $digest . '.state';
    }

    public function matching(string $status, string $query, string $list): \Generator
    {
        foreach (glob($this->dir . '/subscriber-*.state') ?: [] as $file) {
            $record = $this->readMatch($file, $status, $query, $list);
            if ($record !== null) yield $file => $record;
        }
    }

    private function readMatch(string $file, string $status, string $query, string $list): ?array
    {
        $record = FormStorage::read($file);
        if (!$record || ($list !== '' && $record['list'] !== $list)) return null;
        if ($query !== '' && stripos($record['email'] . ' ' . $record['list'] . ' ' . implode(' ', $record['tags']), $query) === false) {
            return null;
        }
        if (in_array($record['status'], ['pending','active'], true)) {
            $suppression = FormStorage::read($this->suppressionPath($record['email']));
            if ($suppression) $record['status'] = $suppression['status'];
        }
        if ($status !== '' && $status !== $record['status']) return null;
        unset($record['verify'], $record['unsubscribe'], $record['policy']);
        return $record;
    }

    public function page(string $status, string $query, string $list, int $page): array
    {
        // Keep only sort keys across the full scan. Recheck the selected rows in case
        // a subscription or suppression changed while the directory was being read.
        $updated = [];
        foreach ($this->matching($status, $query, $list) as $file => $record) {
            $updated[$file] = $record['updated'];
        }
        arsort($updated, SORT_NUMERIC);
        $total = count($updated);
        $page = max(1, min($page, (int)ceil($total / 25)));
        $records = [];
        foreach (array_slice($updated, ($page - 1) * 25, 25, true) as $file => $time) {
            $record = $this->readMatch($file, $status, $query, $list);
            if ($record !== null) $records[] = $record;
        }
        return compact('records', 'total', 'page');
    }

    public function list(string $status = '', string $query = '', string $list = '', ?callable $project = null): array
    {
        $items = $updated = [];
        foreach ($this->matching($status, $query, $list) as $record) {
            $updated[] = $record['updated'];
            $items[] = $project ? $project($record) : $record;
        }
        arsort($updated, SORT_NUMERIC);
        return array_map(static fn($index) => $items[$index], array_keys($updated));
    }

    private static function memberId(string $list, string $email): string
    {
        return hash('sha256', $list . "\0" . strtolower($email));
    }

    public function register(array $policy, array $entry, string $submission, string $email): void
    {
        if (!Connections::address($email)) return;
        $result = FormStorage::locked($this->dir, 'subscribers.lock', function () use ($policy, $entry, $submission, $email) {
            if ($this->suppressed($email)) return null;
            $id = self::memberId($policy['list'], $email);
            $record = FormStorage::read($this->path($id));
            if ($record && $record['status'] !== 'pending') return null;
            if (!$record && count(glob($this->dir . '/subscriber-*.state') ?: []) >= 5000) return null;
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
            $file = $this->dir . '/signup-policy-' . $digest . '.state';
            if (!is_file($file)) FormStorage::save($file, $policy);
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
            FormStorage::save($this->path($id), $record);
            if ($previous !== '' && $previous !== ($record['verify'] ?? '')) @unlink($this->tokenPath($previous));
            return $mail;
        });
        if ($result) $this->send(...$result);
    }

    private function link(array &$record, string $kind, int $expires): string
    {
        $token = bin2hex(random_bytes(32));
        $digest = hash('sha256', $token);
        $record[$kind] = $digest;
        FormStorage::save($this->tokenPath($digest), ['member'=>$record['id'],'kind'=>$kind,'expires'=>$expires]);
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
        return FormStorage::locked($this->dir, 'subscribers.lock', function () use ($id) {
            $member = FormStorage::read($this->path($id));
            $base = Connections::load($this->dir)['publicUrl'];
            if (!$member || $member['status'] !== 'active' || $this->suppressed($member['email']) || !$base) {
                throw new RuntimeException('The audience changed. Preview again.', 409);
            }
            // Each campaign has its own opt-out link. Sending it must not invalidate a previous link.
            $token = bin2hex(random_bytes(32));
            FormStorage::save($this->tokenPath(hash('sha256', $token)), [
                'member'=>$id,'kind'=>'unsubscribe','expires'=>0,'campaign'=>true,'submission'=>$member['submission'],
            ]);
            $policy = $this->policy($member);
            return ['url'=>$base . '/forms.php?subscription=' . $token,'submission'=>$member['submission'],
                'siteName'=>$policy['siteName'] ?? '', 'siteLogo'=>$policy['siteLogo'] ?? ''];
        });
    }

    public function allows(string $id, string $action): bool
    {
        $record = FormStorage::read($this->path($id));
        if (!$record || $this->suppressed($record['email'])) return false;
        if (str_starts_with($action, 'campaign-')) return $record['status'] === 'active' && str_ends_with($action, '-' . $id);
        if (str_starts_with($action, 'form-newsletter-verify-')) {
            if ($record['status'] !== 'pending' || empty($record['verify']) || 'form-newsletter-verify-' . $record['verify'] !== $action) return false;
            $link = FormStorage::read($this->tokenPath($record['verify']));
            return $link && $link['member'] === $id && $link['expires'] > time();
        }
        return $record['status'] === 'active' && 'form-newsletter-welcome-' . ($record['unsubscribe'] ?? '') === $action;
    }

    private function policy(array $record): array
    {
        return FormStorage::read($this->dir . '/signup-policy-' . $record['policy']['snapshot'] . '.state') ?? [];
    }

    public function visit(string $token, bool $confirm, string &$redirect = ''): ?string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) || !is_dir($this->dir)) return null;
        $digest = hash('sha256', $token);
        $result = FormStorage::locked($this->dir, 'subscribers.lock', function () use ($digest, $confirm, &$redirect) {
            $link = FormStorage::read($this->tokenPath($digest));
            if (!$link || ($link['expires'] && $link['expires'] <= time())) return null;
            $record = FormStorage::read($this->path($link['member']));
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
            FormStorage::save($this->path($record['id']), $record);
            @unlink($this->tokenPath($digest));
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
        return FormStorage::locked($this->dir, 'subscribers.lock', function () use ($list, $emails) {
            $pending = [];
            $skipped = 0;
            foreach ($emails as $email) {
                if (!is_string($email) || !Connections::address(trim($email))) {
                    ++$skipped;
                    continue;
                }
                $email = trim($email);
                $id = self::memberId($list, $email);
                if ($this->suppressed($email) || is_file($this->path($id)) || isset($pending[$id])) {
                    ++$skipped;
                    continue;
                }
                $pending[$id] = ['id'=>$id,'email'=>$email,'list'=>$list,'status'=>'pending','tags'=>[],
                    'consent'=>[['event'=>'imported','source'=>'CSV import','at'=>time()]], 'updated'=>time()];
            }
            if (count(glob($this->dir . '/subscriber-*.state') ?: []) + count($pending) > 5000) {
                throw new RuntimeException('The import would exceed the subscriber limit.', 409);
            }
            foreach ($pending as $id=>$record) FormStorage::save($this->path($id), $record);
            return ['added'=>count($pending),'skipped'=>$skipped];
        });
    }

    private function suppressionPath(string $email): string
    {
        return $this->dir . '/suppressed-' . hash('sha256', strtolower($email)) . '.state';
    }

    private function suppressed(string $email): bool
    {
        return is_file($this->suppressionPath($email));
    }

    public function suppress(string $email, string $status, string $source): void
    {
        FormStorage::locked($this->dir, 'subscribers.lock', function () use ($email,$status,$source) {
            FormStorage::save($this->suppressionPath($email), ['status'=>$status,'at'=>time()]);
            foreach (glob($this->dir . '/subscriber-*.state') ?: [] as $path) {
                $record = FormStorage::read($path);
                if (!$record || strcasecmp($record['email'],$email) !== 0 || !in_array($record['status'], ['pending','active'],true)) continue;
                $record['updated'] = time();
                $record['status'] = $status;
                $record['consent'][] = ['event'=>$status,'at'=>time(),'source'=>$source];
                FormStorage::save($path, $record);
            }
        });
    }

    public function update(string $id, string $status, array $tags): void
    {
        if (!in_array($status, self::STATES, true)) throw new RuntimeException('Choose a subscriber status.', 400);
        FormStorage::locked($this->dir, 'subscribers.lock', function () use ($id, $status, $tags) {
            $record = FormStorage::read($this->path($id)) ?? throw new RuntimeException('The subscriber no longer exists.', 404);
            if ($status === 'active' && $record['status'] !== 'active' || $status === 'pending' && $record['status'] !== 'pending') {
                throw new RuntimeException('Subscription status requires a new signup and its consent flow.', 409);
            }
            if ($record['status'] !== $status) $record['consent'][] = ['event'=>$status,'at'=>time(),'source'=>'Mail workspace'];
            if (in_array($status, ['bounced','complained','blocked'], true)) {
                FormStorage::save($this->suppressionPath($record['email']), ['status'=>$status,'at'=>time()]);
            }
            $record['status'] = $status;
            $record['tags'] = array_values(array_unique(array_slice($tags, 0, 20)));
            $record['updated'] = time();
            FormStorage::save($this->path($id), $record);
        });
    }
}
