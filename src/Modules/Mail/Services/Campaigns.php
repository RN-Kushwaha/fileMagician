<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Repositories\TemplateStore;
use RuntimeException;

final class Campaigns
{
    public function __construct(private readonly string $dir) {}

    private function path(string $id): string
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new RuntimeException('Choose a campaign.', 400);
        return $this->dir . '/campaign-' . $id . '.state';
    }

    public function preview(string $list, string $tag, string $template, string $reference): array
    {
        if (!Connections::reference($list) || strlen($tag) > 80) throw new RuntimeException('Choose a list and optional tag.', 400);
        $settings = Connections::load($this->dir);
        $connection = $settings['connections'][$reference] ?? null;
        $mode = Connections::mode($connection);
        if (!$connection || !in_array($connection['mode'], ['smtp','capture'], true) || !in_array($mode, ['smtp','capture'], true) || $settings['publicUrl'] === '') {
            throw new RuntimeException('Choose a Capture or SMTP connection and set the public site URL.', 400);
        }
        $design = (new TemplateStore($this->dir))->get($template);
        if ($design['template']['subject'] === '' || !$design['template']['blocks']) {
            throw new RuntimeException('Choose a template with a subject and content.', 400);
        }
        $members = [];
        foreach ((new Subscribers($this->dir))->matching('active','',$list) as $member) {
            if ($tag !== '' && !in_array($tag, $member['tags'], true)) continue;
            $members[$member['id']] = $member['email'];
        }
        ksort($members);
        $from = $connection['from'];
        $subject = $design['template']['subject'];
        $version = $design['version'];
        $revision = hash('sha256', json_encode([$list,$tag,$template,$version,$reference,$mode,$from,$members,$settings['publicUrl']], JSON_THROW_ON_ERROR));
        return compact('list','tag','template','version','reference','mode','from','subject','members','revision');
    }

    public function schedule(array $preview, string $revision, int $start, int $interval, bool $confirmed): string
    {
        $count = count($preview['members']);
        if (!$confirmed || !hash_equals($preview['revision'], $revision)) {
            throw new RuntimeException('Preview the current audience and confirm the campaign.', 409);
        }
        if (!$count || $count > 100 || $interval < 10 || $interval > 3600 || $start <= time() || $start > time() + 31536000) {
            throw new RuntimeException('Schedule 1–100 recipients within a year, with 10–3600 seconds between messages.', 400);
        }
        $settings = Connections::load($this->dir);
        Connections::requireScheduler($this->dir,$settings,$preview['mode'] === 'smtp');
        $design = (new TemplateStore($this->dir))->get($preview['template']);
        if ($design['version'] !== $preview['version']) throw new RuntimeException('The template changed. Preview again.',409);
        $id = substr(hash('sha256', $revision . '/' . $start), 0, 32);
        $path = $this->path($id);
        $record = ['id'=>$id,'list'=>$preview['list'],'subject'=>$preview['subject'],'start'=>$start,'interval'=>$interval,
            'count'=>$count,'mode'=>$preview['mode'],'from'=>$preview['from'],'publicUrl'=>$settings['publicUrl'],'state'=>'preparing','next'=>0];
        FormStorage::locked($this->dir, 'mail.lock', function () use ($path,$record) {
            if (is_file($path)) throw new RuntimeException('This schedule already exists.', 409);
            if (count(glob($this->dir . '/campaign-*.state') ?: []) >= 100) {
                $before = time() - (Connections::load($this->dir)['retention'] ?? 30) * 86400;
                $removed = false;
                foreach (array_reverse($this->list()) as $item) {
                    if ($item['pending'] || !in_array($item['state'],['cancelled','finished'],true) || $item['start'] >= $before) continue;
                    $removed = unlink($this->path($item['id']));
                    break;
                }
                if (!$removed) throw new RuntimeException('Campaign history is full. Wait for finished campaigns to reach the mail retention limit.',507);
            }
            FormStorage::save($path, $record);
        });
        $queue = new DeliveryQueue($this->dir);
        $subscribers = new Subscribers($this->dir);
        try {
            foreach ($preview['members'] as $member=>$email) {
                $link = $subscribers->campaignLink($member);
                $check = EmailTemplate::render($design['template'], ['site.name'=>$link['siteName'],'site.logo'=>$link['siteLogo'],'unsubscribe_url'=>$link['url']]);
                if (!$check['subject'] || $check['warnings'] || strlen($check['html']) > 64000 || strlen($check['text']) > 64000) {
                    throw new RuntimeException('Resolve missing fields, invalid links or oversized content in this newsletter.',400);
                }
                $message = EmailTemplate::subscription($design['template'], $link['siteName'], false, $link['url'], logo:$link['siteLogo']);
                if ($message['subject'] === '' || strlen($message['html']) > 65536 || strlen($message['text']) > 65536) {
                    throw new RuntimeException('Check the campaign message length and subject.', 400);
                }
                $capture = $preview['mode'] === 'capture';
                $queue->enqueue($email, $message['subject'], $message['text'], $message['html'], $preview['reference'],
                    !$capture, submission:$link['submission'], action:'campaign-' . $id . '-' . $member,
                    captureOnly:$capture, subscriber:$member, notBefore:$start, campaign:$id);
            }
            $this->change($id, 'scheduled', true);
        } catch (\Throwable $error) {
            $this->change($id, 'cancelled', true);
            throw $error;
        }
        return $id;
    }

    public function change(string $id, string $state, bool $preparing = false): void
    {
        FormStorage::locked($this->dir, 'mail.lock', function () use ($id,$state,$preparing) {
            $path = $this->path($id);
            $record = FormStorage::read($path);
            $allowed = match ($record['state'] ?? '') {
                'preparing' => $preparing ? ['scheduled','cancelled'] : ['cancelled'],
                'scheduled' => ['paused','cancelled'],
                'paused' => ['scheduled','cancelled'],
                default => [],
            };
            if (!in_array($state,$allowed,true)) throw new RuntimeException('Refresh the campaign before changing it.',409);
            $record['state'] = $state;
            FormStorage::save($path, $record);
        });
    }

    public function list(): array
    {
        $result = [];
        foreach (glob($this->dir . '/campaign-*.state') ?: [] as $file) {
            $record = FormStorage::read($file);
            if ($record) $result[$record['id']] = $record + ['pending'=>0,'finished'=>0];
        }
        foreach ((new DeliveryQueue($this->dir))->summary()['jobs'] as $job) {
            $id = $job['campaign'] ?? '';
            if (!isset($result[$id])) continue;
            $key = in_array($job['state'],['queued','retry','attempting'],true) ? 'pending' : 'finished';
            ++$result[$id][$key];
        }
        foreach ($result as &$item) {
            if ($item['state'] === 'scheduled' && !$item['pending']) $item['state'] = 'finished';
        }
        unset($item);
        usort($result, static fn($a,$b) => $b['start'] <=> $a['start']);
        return $result;
    }
}
