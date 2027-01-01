<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Forms\Services\FormActions;
use FileMagician\Modules\Mail\Providers\FormWebhook;
use FileMagician\Modules\Mail\Providers\Transport;
use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class DeliveryQueue
{
    private readonly SiteDatabase $db;

    public function __construct(private readonly string $dir)
    {
        $this->db = SiteDatabase::open($dir);
    }

    public function get(string $id, bool $withContent = false): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Invalid mail job.', 400);
        $job = $this->db->get('mail_jobs', $id) ?? throw new RuntimeException('Mail job no longer exists.', 404);
        if ($withContent) {
            $content = $this->db->get('mail_content', $id);
            if (!$content) throw new RuntimeException('Mail content is unavailable.', 503);
            $job += $content;
        }
        return $job;
    }

    private function save(array $job): void
    {
        $this->db->put('mail_jobs', $job['id'], $job);
    }

    public function replay(string $id, string $to, string $reference, bool $confirmed): string
    {
        $job = $this->get($id,true);
        if (!empty($job['subscriber']) || str_starts_with($job['action'],'form-hook-')) {
            throw new RuntimeException('Subscriber links and webhook payloads cannot be replayed to another address.',409);
        }
        $settings = Connections::load($this->dir);
        $target = Connections::mode($settings['connections'][$reference] ?? null);
        if ($job['state'] !== 'captured' || !$confirmed || !Connections::liveMode($target)) {
            throw new RuntimeException('Select and confirm a live connection on a hosted site before replaying.',400);
        }
        return $this->enqueue($to,$job['subject'],$job['text'],$job['html'],$reference,true,attachment:$job['attachment'] ?? []);
    }

    public function enqueue(string $to, string $subject, string $text, string $html, string $reference,
        bool $live, string $simulation = '', string $submission = '', string $action = 'test', array $attachment = [], bool $captureOnly = false, string $replyTo = '', string $subscriber = '', int $notBefore = 0, string $rawMime = '', string $campaign = '',
        string $cc = '', string $bcc = ''): string
    {
        $recipientCount = 1;
        $group = str_starts_with($action,'compose-') || str_starts_with($action,'reply-');
        if ($group) {
            ['to'=>$to,'cc'=>$cc,'bcc'=>$bcc,'recipientCount'=>$recipientCount] = Recipients::normalize($to,$cc,$bcc);
        }
        if ((!$group && (!Connections::address($to) || $cc !== '' || $bcc !== ''))
            || $subject === '' || strlen($subject) > 256 || preg_match('/[\x00-\x1f\x7f]/', $subject)
            || strlen($rawMime) > 349528 || ($rawMime !== '' && !$captureOnly)
            || strlen($text) > (str_starts_with($action, 'form-hook-') ? 1048576 : 65536) || strlen($html) > 65536 || trim($text . $html) === ''
            || !preg_match('//u', $subject . $text . $html)
            || ($replyTo !== '' && !Connections::address($replyTo))
            || !in_array($simulation, ['', 'temporary', 'failed'], true)) {
            throw new RuntimeException('Check the recipient, subject, message length and simulation.', 400);
        }
        if ($attachment && (!is_string($attachment['name'] ?? null) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_. -]{0,119}$/D', $attachment['name'])
            || !is_string($attachment['bytes'] ?? null) || strlen($attachment['bytes']) > 87384
            || ($decoded = base64_decode($attachment['bytes'], true)) === false || strlen($decoded) > 65536)) {
            throw new RuntimeException('Use an attachment up to 64 KiB with a simple filename.', 400);
        }
        return $this->db->transaction(function () use (
            $cc, $bcc, $recipientCount, $campaign, $rawMime, $notBefore, $subscriber, $replyTo, $captureOnly,
            $attachment, $to, $subject, $text, $html, $reference, $live, $simulation, $submission, $action
        ) {
            $id = $submission === '' ? bin2hex(random_bytes(16)) : substr(hash('sha256', $submission . "\0" . $action), 0, 32);
            if ($this->db->has('mail_jobs', $id)) return $id;
            $settings = Connections::load($this->dir);
            if ($reference === '' && (!$captureOnly || str_starts_with($action, 'form-'))) $reference = $settings[Connections::local() ? 'local' : 'hosted'];
            $connection = $settings['connections'][$reference] ?? null;
            $mode = $reference !== '' && !$connection ? 'disabled' : Connections::mode($connection);
            if ($captureOnly) {
                $mode = ($reference === '' || ($connection && $connection['mode'] !== 'disabled')) ? 'capture' : 'disabled';
            }
            if (str_starts_with($action, 'form-hook-')) {
                $reference = 'site-webhook';
                $mode = $captureOnly || Connections::local() ? 'capture' : 'webhook';
            }
            if ((Connections::liveMode($mode) || $mode === 'webhook') && !$live) {
                throw new RuntimeException('Confirm live delivery before sending to these recipients.', 400);
            }
            if ($notBefore && (str_starts_with($action, 'compose-') || str_starts_with($action, 'reply-'))) {
                if ($mode === 'disabled') throw new RuntimeException('Choose an enabled connection before scheduling.',409);
                Connections::requireScheduler($this->dir,$settings,Connections::liveMode($mode));
            }
            if ($mode !== 'capture' && $simulation !== '') throw new RuntimeException('Simulations require capture mode.', 400);
            $this->pruneJobs($settings);
            if ($this->db->count('mail_jobs') >= 500) throw new RuntimeException('Mail history is full. Clear captures or shorten retention.', 507);
            $state = $mode === 'disabled' ? 'disabled' : 'queued';
            $detail = $state === 'queued' ? 'Waiting to run.' : ($connection ? 'Connection disabled.' : 'Set up the named connection on this host.');
            // Blind recipients belong to the private transport envelope, never the job summary or MIME.
            $content = compact('text','html','attachment','rawMime');
            if ($bcc !== '') $content['bcc'] = $bcc;
            $this->save(compact('id','to','cc','recipientCount','subject','reference','mode','simulation','submission','action','state','detail','campaign')
                + ['created'=>time(),'next'=>max(time(), $notBefore),'history'=>[], 'target'=>$reference, 'attempts'=>0, 'replyTo'=>$replyTo, 'subscriber'=>$subscriber]);
            $this->db->put('mail_content', $id, $content);
            return $id;
        });
    }

    private function claim(?string $id, string $method): ?array
    {
        $settings = Connections::load($this->dir);
        $now = time();
        $candidates = $id ? [$this->get($id)] : array_map(
            static fn($payload) => json_decode($payload, true, 24, JSON_THROW_ON_ERROR),
            $this->db->run("SELECT payload FROM mail_jobs WHERE state IN ('queued','retry','attempting') ORDER BY next,created,id")
                ->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($candidates as $job) {
            if ($job['state'] === 'attempting' && $job['lease'] < $now) {
                $job['state'] = 'uncertain';
                $job['detail'] = 'Processing stopped during an attempt. Check the destination before sending again.';
                $job['history'][] = ['state'=>'uncertain','at'=>$now,'detail'=>$job['detail']];
                $this->save($job);
                continue;
            }
            if (!in_array($job['state'], ['queued','retry'], true)) continue;
            $campaign = null;
            if (!empty($job['campaign'])) {
                $campaign = $this->db->get('campaigns', $job['campaign']);
                if (!$campaign || $campaign['state'] === 'cancelled') {
                    $job['state'] = 'cancelled';
                    $job['detail'] = 'Campaign cancelled.';
                    $this->save($job);
                    continue;
                }
                if ($campaign['state'] !== 'scheduled' || $campaign['next'] > $now || $method !== $settings['execution']
                    || !in_array($method, ['cron','worker'], true)) continue;
            }
            if ($job['next'] > $now) continue;
            if (($job['subscriber'] ?? '') !== '' && !(new Subscribers($this->dir))->allows($job['subscriber'], $job['action'])) {
                $job['state'] = 'cancelled';
                $job['detail'] = 'The subscriber is ineligible for this message.';
                $job['history'][] = ['state'=>'cancelled','at'=>$now,'detail'=>$job['detail']];
                $this->save($job);
                continue;
            }
            $connection = $settings['connections'][$job['target']] ?? null;
            $mode = Connections::mode($connection);
            if ($campaign && $job['mode'] !== 'capture' && (($connection['from'] ?? '') !== $campaign['from']
                || $settings['publicUrl'] !== $campaign['publicUrl'])) {
                $job['state'] = 'failed';
                $job['detail'] = 'The reviewed campaign sender or public URL changed. Restore the settings before retrying.';
                $job['history'][] = ['state'=>'failed','at'=>$now,'detail'=>$job['detail']];
                $this->save($job);
                continue;
            }
            if ($job['mode'] === 'capture') {
                // A capture job stays local even if the saved connection changes.
                $mode = 'capture';
                $connection = $connection ?? self::captureIdentity();
            } elseif (Connections::local()) {
                continue;
            } elseif (str_starts_with($job['action'], 'form-') && ($settings['formActions'] ?? 'disabled') !== 'live') {
                $job['state'] = 'failed';
                $job['detail'] = 'Live form actions are disabled on this host.';
                $job['history'][] = ['state'=>'failed','at'=>$now,'detail'=>$job['detail']];
                $this->save($job);
                continue;
            } elseif ($job['mode'] === 'webhook') {
                $mode = 'webhook';
                $connection = self::captureIdentity() + ['daily'=>100,'webhook'=>$settings['webhook'] ?? ''];
            } elseif (!Connections::liveMode($mode) || ($campaign && $mode !== 'smtp')) {
                $job['state'] = 'failed';
                $job['detail'] = 'The live connection is missing or disabled. Restore the binding before retrying.';
                $job['history'][] = ['state'=>'failed','at'=>$now,'detail'=>$job['detail']];
                $this->save($job);
                continue;
            }
            if ($mode !== 'capture') {
                $day = gmdate('Y-m-d');
                $quota = $this->db->get('settings', 'quota');
                if (($quota['day'] ?? '') !== $day) $quota = ['day'=>$day,'counts'=>[]];
                $count = $quota['counts'][$job['target']] ?? 0;
                $cost = $job['recipientCount'] ?? 1;
                if ($cost > $connection['daily']) {
                    $job['state'] = 'failed';
                    $job['detail'] = 'The number of recipients exceeds this connection’s daily limit.';
                    $this->save($job);
                    continue;
                }
                if ($count + $cost > $connection['daily']) {
                    $job['state'] = 'retry';
                    $job['detail'] = 'Daily sending limit reached. Waiting until midnight UTC.';
                    $job['next'] = strtotime('tomorrow midnight UTC');
                    $this->save($job);
                    continue;
                }
                $quota['counts'][$job['target']] = $count + $cost;
                $this->db->put('settings', 'quota', $quota);
            }
            if ($campaign) {
                $campaign['next'] = $now + $campaign['interval'];
                $this->db->put('campaigns', $job['campaign'], $campaign);
            }
            if ($mode !== 'webhook' && $mode !== 'brevo') {
                $domain = substr($connection['from'], strrpos($connection['from'], '@') + 1);
                $job['messageId'] = '<' . $job['id'] . '.' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
            }
            $job['state'] = 'attempting';
            $job['lease'] = $now + 900;
            ++$job['attempts'];
            $job['history'][] = ['state'=>'attempting','at'=>$now,'detail'=>'Attempt started using ' . ($job['target'] ?: 'local capture') . '.'];
            $this->save($job);
            return [$job, $connection, $mode];
        }
        return null;
    }

    private static function captureIdentity(): array
    {
        return ['from'=>'capture@example.invalid','sender'=>'fileMagician Capture','replyTo'=>'',
            'attempts'=>3,'interval'=>300,'fallback'=>''];
    }

    public function run(string $method, ?string $only = null): ?array
    {
        $claimed = $this->db->transaction(function () use ($method, $only) {
            $result = $this->claim($only, $method);
            if (in_array($method, ['cron','worker'], true)) {
                $this->db->put('settings', 'scheduler', ['method'=>$method,'at'=>time(),'live'=>!Connections::local()]);
            }
            $this->db->put('settings', 'run', ['method'=>$method,'at'=>time()]);
            return $result;
        });
        if (!$claimed) return $only ? $this->get($only) : null;
        [$job, $connection, $mode] = $claimed;
        try {
            $content = $this->get($job['id'], true);
            $result = $mode === 'webhook' ? FormWebhook::send($content,$connection['webhook'])
                : Transport::send($content, $connection, $mode);
        } catch (\Throwable) {
            $result = ['state'=>'uncertain','detail'=>'The transport ended unexpectedly. Review the attempt before sending again.'];
        }
        return $this->db->transaction(function () use ($job, $connection, $mode, $result) {
            $current = $this->get($job['id']);
            if ($current['state'] !== 'attempting' || $current['lease'] !== $job['lease']) return $current;
            $at = time();
            $job['history'][] = ['state'=>$result['state'],'at'=>$at,'detail'=>$result['detail']];
            $job['state'] = $result['state'];
            $job['detail'] = $result['detail'];
            if (isset($result['providerId'])) {
                $job['providerId'] = $result['providerId'];
                $job['provider'] = $mode;
            }
            if (isset($result['mime'])) {
                $content = $this->db->get('mail_content', $job['id']);
                $this->db->put('mail_content', $job['id'], $content + ['mime'=>$result['mime']]);
            }
            $settings = Connections::load($this->dir);
            $fallback = $connection['fallback'];
            if ($result['state'] === 'temporary' && $job['attempts'] < $connection['attempts']) {
                $job['state'] = 'retry';
                $job['next'] = $at + $connection['interval'];
            } elseif (in_array($result['state'], ['failed','temporary'], true)) {
                if (empty($job['campaign']) && $mode !== 'capture' && $job['target'] === $job['reference']
                    && $fallback !== '' && Connections::liveMode(Connections::mode($settings['connections'][$fallback] ?? null))) {
                    $job['target'] = $fallback;
                    $job['state'] = 'retry';
                    $job['next'] = $at + $connection['interval'];
                    $job['detail'] .= ' Confirmed failure. Trying the configured fallback on the next run.';
                    $job['attempts'] = 0;
                } else {
                    $job['state'] = 'failed';
                }
            }
            $this->save($job);
            return $job + (isset($result['mime']) ? ['mime'=>$result['mime']] : []);
        });
    }

    public function providerEvent(string $provider, string $reference, string $email, string $event): void
    {
        $this->db->transaction(function () use ($provider,$reference,$email,$event) {
            $matches = [];
            foreach ($this->db->records('mail_jobs') as $job) {
                if (($job['provider'] ?? '') === $provider && trim($job['providerId'] ?? '', '<>') === $reference
                    && $job['state'] === 'accepted') {
                    $envelope = ($job['recipientCount'] ?? 1) > 1 ? $this->get($job['id'],true) : $job;
                    if (Recipients::includes($envelope,$email)) $matches[] = $job;
                }
            }
            if (count($matches) !== 1) return;
            $job = $matches[0];
            $key = ($job['recipientCount'] ?? 1) > 1 ? $event . '-' . hash('sha256',strtolower($email)) : $event;
            if (isset($job['events'][$key])) return;
            if (in_array($event,['complained','bounced'],true)) {
                (new Subscribers($this->dir))->suppress($email,$event,ucfirst($provider));
            }
            $at = time();
            $job['events'][$key] = $at;
            $detail = ucfirst($provider) . ' reported ' . $event . '.';
            $job['history'][] = ['state'=>$event,'at'=>$at,'detail'=>$detail];
            $job['detail'] = $detail;
            $this->save($job);
        });
    }

    public function change(string $id, string $action): void
    {
        $this->db->transaction(function () use ($id, $action) {
            $job = $this->get($id);
            if ($action === 'cancel' && in_array($job['state'], ['queued','retry'], true)) {
                $job['state'] = 'cancelled';
                $job['detail'] = 'Cancelled before dispatch.';
            } elseif ($action === 'retry' && in_array($job['state'], ['failed','retry','disabled'], true) && count($job['history']) < 60) {
                if ($job['state'] === 'disabled') {
                    $connection = Connections::load($this->dir)['connections'][$job['target']] ?? null;
                    if (($job['target'] !== '' && !$connection) || Connections::mode($connection) !== 'capture') throw new RuntimeException('Bind this job to capture before retrying.', 409);
                    $job['mode'] = 'capture';
                }
                $job['state'] = 'retry';
                $job['simulation'] = '';
                $job['next'] = time();
                $job['attempts'] = 0;
                $job['detail'] = 'Retry requested.';
            } else {
                throw new RuntimeException('This job cannot be changed in its current state.', 409);
            }
            $job['history'][] = ['state'=>$job['state'],'at'=>time(),'detail'=>$job['detail']];
            $this->save($job);
        });
    }

    public function summary(): array
    {
        $jobs = [];
        foreach ($this->db->run('SELECT payload FROM mail_jobs ORDER BY created DESC,id') as $row) {
            $jobs[] = json_decode($row['payload'], true, 24, JSON_THROW_ON_ERROR);
        }
        return ['jobs'=>$jobs,'lastRun'=>$this->db->get('settings', 'run'),
            'scheduler'=>$this->db->get('settings', 'scheduler')];
    }

    public function clear(bool $finished = false): void
    {
        $states = $finished ? ['accepted','cancelled','disabled','failed'] : ['captured'];
        $placeholders = implode(',', array_fill(0, count($states), '?'));
        $this->db->run("DELETE FROM mail_jobs WHERE state IN ($placeholders)", $states);
    }

    private function pruneJobs(array $settings): int
    {
        // Never expire an in-flight or uncertain delivery. Bodies cascade from deleted jobs.
        return $this->db->run("DELETE FROM mail_jobs WHERE (state='captured' AND created<?)
            OR (state IN ('disabled','accepted','failed','cancelled') AND created<?)",
            [time()-86400*($settings['captureDays'] ?? 7),time()-86400*($settings['retention'] ?? 30)])->rowCount();
    }

    public function prune(bool $daily = false): int
    {
        if ($daily && ($this->db->get('settings','cleanup')['at'] ?? 0) > time()-86400) return 0;
        return $this->db->transaction(function () use ($daily) {
            $now = time();
            $last = $this->db->get('settings','cleanup');
            if ($daily && ($last['at'] ?? 0) > $now-86400) return 0;
            $settings = $this->db->get('settings','settings') ?? [];
            $removed = $this->pruneJobs($settings);
            $removed += $this->db->run('DELETE FROM submission_limits WHERE expires<=?', [$now])->rowCount();
            $removed += $this->db->run('DELETE FROM reply_limits WHERE expires<=?', [$now])->rowCount();

            // Walk a bounded page of links per pass. Campaign unsubscribe links never expire.
            $links = $this->db->run('SELECT id,payload FROM subscription_links WHERE id>? ORDER BY id LIMIT 1000',
                [$last['cursor'] ?? ''])->fetchAll();
            foreach ($links as $link) {
                $record = json_decode($link['payload'], true, 24, JSON_THROW_ON_ERROR);
                if ($record['kind'] === 'verify' && $record['expires'] > 0 && $record['expires'] <= $now) {
                    $removed += (int)$this->db->remove('subscription_links', $link['id']);
                }
            }
            if (!empty($settings['submissionDays'])) {
                $pending = [];
                foreach ($this->db->records('mail_jobs') as $job) {
                    if (in_array($job['state'], ['queued','retry','attempting','uncertain'], true)) $pending[$job['submission']] = true;
                }
                $before = sprintf('%010d-', $now-86400*$settings['submissionDays']);
                $ids = $this->db->run('SELECT id FROM entries WHERE read=1 AND id<? AND NOT EXISTS
                    (SELECT 1 FROM intake WHERE intake.id=entries.id) ORDER BY id', [$before])->fetchAll(\PDO::FETCH_COLUMN);
                $entries = new FormEntries($this->dir);
                foreach ($ids as $id) {
                    if (isset($pending[$id]) || !empty($this->db->get('mail_threads', $id)['draft'])) continue;
                    $entries->change($id . '-read', 'delete');
                    ++$removed;
                }
            }
            $this->db->put('settings','cleanup',['at'=>$now, 'cursor'=>count($links) === 1000 ? end($links)['id'] : '']);
            return $removed;
        });
    }

    public static function intakeIntent(string $dir, string $reference): ?array
    {
        $settings = Connections::load($dir);
        $recipient = $settings['captureTo'] ?: (Connections::local() ? 'inbox@example.invalid' : '');
        $reference = $reference ?: $settings[Connections::local() ? 'local' : 'hosted'];
        $connection = $settings['connections'][$reference] ?? null;
        $missing = $reference !== '' && !$connection;
        if ($missing) $recipient = $recipient ?: 'inbox@example.invalid';
        if ($recipient === '' || (!$missing && Connections::mode($connection) !== 'capture')) return null;
        return ['to'=>$recipient,'reference'=>$reference];
    }

    public function materializeIntake(?string $only = null): ?string
    {
        if ($only !== null && !preg_match('/^\d{10}-[a-f0-9]{24}$/D', $only)) return null;
        $ids = $only === null ? $this->db->run('SELECT id FROM intake ORDER BY id LIMIT 5')->fetchAll(\PDO::FETCH_COLUMN) : [$only];
        foreach ($ids as $id) {
            $job = $this->db->transaction(function () use ($id) {
                $intent = $this->db->get('intake', $id);
                if ($intent === null) return null;
                $entries = new FormEntries($this->dir);
                $entry = $entries->read($id) ?? $entries->read($id . '-read');
                if (!$entry) {
                    // Receipt was interrupted before commit or the owner removed it.
                    $this->db->remove('intake', $id);
                    return null;
                }
                if (isset($intent['actions'])) {
                    $job = null;
                    while ($intent['actions'] && $job === null) {
                        $action = array_shift($intent['actions']);
                        try {
                            $job = FormActions::enqueue($this->dir, $this, $id, $entry, $action);
                        } catch (RuntimeException $error) {
                            if ($error->getCode() === 507) return null;
                            throw $error;
                        }
                        if ($intent['actions']) $this->db->put('intake', $id, $intent);
                        else $this->db->remove('intake', $id);
                    }
                    return $job;
                }
                $values = array_map(static fn($answer) => $answer['label'] . ': ' . $answer['value'], $entry['answers']);
                $body = implode("\n\n", $values);
                if (strlen($body) > 65536) {
                    $body = substr($body, 0, 65536);
                    while (!preg_match('//u', $body)) $body = substr($body, 0, -1);
                }
                try {
                    $job = $this->enqueue($intent['to'], 'Form submission ' . $id, $body, '', $intent['reference'],
                        false, '', $id, 'intake-preview', captureOnly:true);
                } catch (RuntimeException $error) {
                    if ($error->getCode() === 507) return null; // Free queue capacity before importing more intake work.
                    throw $error;
                }
                $this->db->remove('intake', $id);
                return $job;
            });
            if ($job !== null) return $job;
        }
        return null;
    }
}
