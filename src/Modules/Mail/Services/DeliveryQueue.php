<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Forms\Services\FormActions;
use FileMagician\Modules\Mail\Providers\FormWebhook;
use FileMagician\Modules\Mail\Providers\Transport;
use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class DeliveryQueue
{
    private const TERMINAL = ['disabled','captured','accepted','failed','uncertain','cancelled'];

    public function __construct(private readonly string $dir) {}

    private function path(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Invalid mail job.', 400);
        return $this->dir . '/mail-' . $id . '.job';
    }

    private function contentPath(string $id): string
    {
        return $this->path($id) . '.content';
    }

    public function get(string $id, bool $withContent = false): array
    {
        $job = FormStorage::read($this->path($id)) ?? throw new RuntimeException('Mail job no longer exists.', 404);
        if ($withContent) {
            $content = FormStorage::read($this->contentPath($id));
            if (!$content) throw new RuntimeException('Mail content is unavailable.', 503);
            $job += $content;
        }
        return $job;
    }

    private function remove(array $job): bool
    {
        if (!@unlink($this->path($job['id']))) return false;
        @unlink($this->contentPath($job['id']));
        return true;
    }

    private function jobs(): iterable
    {
        foreach (glob($this->dir . '/mail-*.job', GLOB_NOSORT) ?: [] as $file) {
            $job = FormStorage::read($file);
            if ($job) yield $job;
        }
    }

    private function save(array $job): void
    {
        FormStorage::save($this->path($job['id']), $job);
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
        bool $live, string $simulation = '', string $submission = '', string $action = 'test', array $attachment = [], bool $captureOnly = false, string $replyTo = '', string $subscriber = '', int $notBefore = 0, string $rawMime = '', string $campaign = ''): string
    {
        if (!Connections::address($to) || $subject === '' || strlen($subject) > 256 || preg_match('/[\x00-\x1f\x7f]/', $subject)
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
        return FormStorage::locked($this->dir, 'mail.lock', function () use ($campaign, $rawMime, $notBefore, $subscriber, $replyTo, $captureOnly, $attachment, $to, $subject, $text, $html, $reference, $live, $simulation, $submission, $action) {
            $id = $submission === '' ? bin2hex(random_bytes(16)) : substr(hash('sha256', $submission . "\0" . $action), 0, 32);
            if (is_file($this->path($id))) return $id;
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
                throw new RuntimeException('Confirm live delivery before sending to this address.', 400);
            }
            if ($notBefore && (str_starts_with($action, 'compose-') || str_starts_with($action, 'reply-'))) {
                if ($mode === 'disabled') throw new RuntimeException('Choose an enabled connection before scheduling.',409);
                Connections::requireScheduler($this->dir,$settings,Connections::liveMode($mode));
            }
            if ($mode !== 'capture' && $simulation !== '') throw new RuntimeException('Simulations require capture mode.', 400);
            $count = 0;
            foreach ($this->jobs() as $existing) {
                if (in_array($existing['state'], self::TERMINAL, true) && $existing['created'] < time() - ($settings['retention'] ?? 30) * 86400) {
                    if ($this->remove($existing)) continue;
                }
                ++$count;
            }
            if ($count >= 500) throw new RuntimeException('Mail history is full. Clear captures or shorten retention.', 507);
            $state = $mode === 'disabled' ? 'disabled' : 'queued';
            $detail = $state === 'queued' ? 'Waiting to run.' : ($connection ? 'Connection disabled.' : 'Set up the named connection on this host.');
            FormStorage::save($this->contentPath($id), compact('text','html','attachment','rawMime'));
            try {
                $this->save(compact('id','to','subject','reference','mode','simulation','submission','action','state','detail','campaign')
                    + ['created'=>time(),'next'=>max(time(), $notBefore),'history'=>[], 'target'=>$reference, 'attempts'=>0, 'replyTo'=>$replyTo, 'subscriber'=>$subscriber]);
            } catch (\Throwable $error) {
                @unlink($this->contentPath($id));
                throw $error;
            }
            return $id;
        });
    }

    private function claim(?string $id, string $method): ?array
    {
        $settings = Connections::load($this->dir);
        $now = time();
        $candidates = $id ? [$this->get($id)] : iterator_to_array($this->jobs(), false);
        if (!$id) usort($candidates, static fn($a,$b) => [$a['next'],$a['created']] <=> [$b['next'],$b['created']]);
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
                $path = $this->dir . '/campaign-' . $job['campaign'] . '.state';
                $campaign = FormStorage::read($path);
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
                $path = $this->dir . '/mail-quota.state';
                $day = gmdate('Y-m-d');
                $quota = FormStorage::read($path);
                if (($quota['day'] ?? '') !== $day) $quota = ['day'=>$day,'counts'=>[]];
                $count = $quota['counts'][$job['target']] ?? 0;
                if ($count >= $connection['daily']) {
                    $job['state'] = 'retry';
                    $job['detail'] = 'Daily sending limit reached. Waiting until midnight UTC.';
                    $job['next'] = strtotime('tomorrow midnight UTC');
                    $this->save($job);
                    continue;
                }
                $quota['counts'][$job['target']] = $count + 1;
                FormStorage::save($path, $quota);
            }
            if ($campaign) {
                $campaign['next'] = $now + $campaign['interval'];
                FormStorage::save($this->dir . '/campaign-' . $job['campaign'] . '.state', $campaign);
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
        $claimed = FormStorage::locked($this->dir, 'mail.lock', function () use ($method, $only) {
            $result = $this->claim($only, $method);
            if (in_array($method, ['cron','worker'], true)) {
                FormStorage::save($this->dir . '/mail-scheduler.state', ['method'=>$method,'at'=>time(),'live'=>!Connections::local()]);
            }
            FormStorage::save($this->dir . '/mail-run.state', ['method'=>$method,'at'=>time()]);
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
        return FormStorage::locked($this->dir, 'mail.lock', function () use ($job, $connection, $mode, $result) {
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
                $content = FormStorage::read($this->contentPath($job['id']));
                FormStorage::save($this->contentPath($job['id']), $content + ['mime'=>$result['mime']]);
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
        FormStorage::locked($this->dir, 'mail.lock', function () use ($provider,$reference,$email,$event) {
            $matches = [];
            foreach ($this->jobs() as $job) {
                if (($job['provider'] ?? '') === $provider && trim($job['providerId'] ?? '', '<>') === $reference
                    && $job['state'] === 'accepted' && strcasecmp($email,$job['to']) === 0) $matches[] = $job;
            }
            if (count($matches) !== 1) return;
            $job = $matches[0];
            if (isset($job['events'][$event])) return;
            if (in_array($event,['complained','bounced'],true)) {
                (new Subscribers($this->dir))->suppress($email,$event,ucfirst($provider));
            }
            $at = time();
            $job['events'][$event] = $at;
            $detail = ucfirst($provider) . ' reported ' . $event . '.';
            $job['history'][] = ['state'=>$event,'at'=>$at,'detail'=>$detail];
            $job['detail'] = $detail;
            $this->save($job);
        });
    }

    public function change(string $id, string $action): void
    {
        FormStorage::locked($this->dir, 'mail.lock', function () use ($id, $action) {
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
        foreach ($this->jobs() as $job) {
            $jobs[] = $job;
        }
        usort($jobs, static fn($a,$b) => $b['created'] <=> $a['created']);
        return ['jobs'=>$jobs,'lastRun'=>FormStorage::read($this->dir . '/mail-run.state'),
            'scheduler'=>FormStorage::read($this->dir . '/mail-scheduler.state')];
    }

    public function clear(bool $finished = false): void
    {
        FormStorage::locked($this->dir, 'mail.lock', function () use ($finished) {
            $states = $finished ? ['accepted','cancelled','disabled','failed'] : ['captured'];
            foreach ($this->jobs() as $job) {
                if (in_array($job['state'], $states, true) && !$this->remove($job)) {
                    throw new RuntimeException('Could not clear mail history.', 503);
                }
            }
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
        $paths = $only === null ? (glob($this->dir . '/mail-intake-*.intent') ?: [])
            : [$this->dir . '/mail-intake-' . $only . '.intent'];
        foreach (array_slice($paths, 0, 5) as $path) {
            if (!is_file($path)) continue;
            $job = FormStorage::locked($this->dir, 'limits', function () use ($path) {
                $intent = FormStorage::read($path);
                if ($intent === null) return null;
                $id = substr(basename($path), strlen('mail-intake-'), -strlen('.intent'));
                $entries = new FormEntries($this->dir);
                $entry = $entries->read($id) ?? $entries->read($id . '-read');
                if (!$entry) {
                    // Receipt was interrupted before commit or the owner removed it.
                    @unlink($path);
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
                        if ($intent['actions']) FormStorage::save($path, $intent);
                        else @unlink($path);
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
                @unlink($path);
                return $job;
            });
            if ($job !== null) return $job;
        }
        return null;
    }
}
