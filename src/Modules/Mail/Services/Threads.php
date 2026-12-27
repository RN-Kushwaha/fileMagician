<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\FormStorage;
use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class Threads
{
    public function __construct(private readonly string $directory) {}

    private function path(string $id): string
    {
        if ($id === 'compose') return $this->directory . '/mail-compose.state';
        $id = FormEntries::reference($id);
        if (!preg_match('/^\d{10}-[a-f0-9]{24}$/D', $id)) throw new RuntimeException('Choose a conversation.', 400);
        return $this->directory . '/mail-thread-' . $id . '.state';
    }

    private function metadata(string $id): array
    {
        return (FormStorage::read($this->path($id)) ?? []) + [
            'folder'=>'inbox','starred'=>false,'notes'=>'','draft'=>'','priority'=>'normal',
            'envelope'=>[], 'trashedAt'=>0, 'status'=>'open','labels'=>'','assignee'=>'','incoming'=>[],
        ];
    }

    public function find(string $id): array
    {
        $metadata = $this->metadata($id);
        $id = FormEntries::reference($id);
        $entries = new FormEntries($this->directory);
        $record = $id === 'compose' ? ['form'=>'New message','answers'=>[],'page'=>'','received'=>'']
            : ($entries->read($id) ?? $entries->read($id . '-read'));
        if (!$record) throw new RuntimeException('The submission is no longer available.', 404);
        $jobs = (new DeliveryQueue($this->directory))->summary()['jobs'];
        return ['id'=>$id, 'record'=>$record, 'metadata'=>$metadata, 'jobs'=>array_values(array_filter($jobs,
            static fn($job) => $id === 'compose' ? str_starts_with($job['action'],'compose-') : $job['submission'] === $id))];
    }

    public function list(string $folder, string $query, int $offset): array
    {
        $entries = new FormEntries($this->directory);
        $items = [];
        foreach ($entries->ids() as $id) {
            $metadata = $this->metadata($id);
            if (!match ($folder) {
                'starred' => $metadata['starred'],
                'drafts' => $metadata['draft'] !== '',
                'unread' => !str_ends_with($id, '-read') && $metadata['folder'] === 'inbox',
                default => $folder === $metadata['folder'],
            }) continue;
            $record = $entries->read($id);
            if (!$record) continue;
            if ($query !== '' && stripos($record['form'] . ' ' . $id . ' ' . ($record['department'] ?? '') . ' '
                . $metadata['labels'] . ' ' . $metadata['assignee'] . ' ' . $metadata['status'] . ' '
                . $metadata['priority'] . ' ' . implode(' ', $record['tags'] ?? []) . ' ' . implode(' ', array_column($record['answers'], 'value')), $query) === false) continue;
            if ($offset > 0) {
                --$offset;
                continue;
            }
            if (count($items) === 25) return ['items'=>$items,'more'=>true];
            $items[] = ['id'=>FormEntries::reference($id), 'form'=>$record['form'], 'received'=>$record['received'],
                'status'=>$metadata['status'], 'priority'=>$metadata['priority'], 'starred'=>$metadata['starred'], 'read'=>str_ends_with($id, '-read')];
        }
        return ['items'=>$items,'more'=>false];
    }

    public function save(string $id, array $change): array
    {
        return FormStorage::locked($this->directory, 'limits', function () use ($id, $change) {
            $thread = $this->find($id);
            $metadata = $thread['metadata'];
            $folder = $change['folder'] ?? $metadata['folder'];
            $notes = $change['notes'] ?? $metadata['notes'];
            $draft = $change['draft'] ?? $metadata['draft'];
            if (!in_array($folder, ['inbox','archive','spam','trash'], true) || !is_string($notes) || strlen($notes) > 12000
                || !is_string($draft) || strlen($draft) > 32000) {
                throw new RuntimeException('Check the folder, notes and draft length.', 400);
            }
            $starred = isset($change['starred']) ? $change['starred'] === '1' : $metadata['starred'];
            $priority = $change['priority'] ?? $metadata['priority'];
            $status = $change['status'] ?? $metadata['status'];
            $labels = $change['labels'] ?? $metadata['labels'];
            $assignee = $change['assignee'] ?? $metadata['assignee'];
            if (!in_array($priority, ['low','normal','high'], true) || !in_array($status, ['open','waiting','resolved'], true)
                || !is_string($labels) || strlen($labels) > 400 || !is_string($assignee) || strlen($assignee) > 120) {
                throw new RuntimeException('Check the priority, status, labels and assignee.', 400);
            }
            if ($folder !== $metadata['folder']) $metadata['trashedAt'] = $folder === 'trash' ? time() : 0;
            if (array_key_exists('draft',$change)) {
                $metadata['envelope'] = [];
                foreach (['to'=>254,'subject'=>256,'signature'=>2000,'reference'=>40,'format'=>4] as $key=>$limit) {
                    if (!isset($change[$key])) continue;
                    if (!is_string($change[$key]) || strlen($change[$key]) > $limit) throw new RuntimeException('Check the draft fields.',400);
                    $metadata['envelope'][$key] = $change[$key];
                }
            }
            $metadata = compact('folder','starred','notes','draft','priority','status','labels','assignee') + $metadata;
            FormStorage::save($this->path($id), $metadata);
            return $metadata;
        });
    }

    public function move(array $ids, string $folder): void
    {
        if (!$ids || count($ids) > 25 || !in_array($folder, ['inbox','archive','spam','trash'], true)) {
            throw new RuntimeException('Choose up to 25 conversations and a destination.', 400);
        }
        FormStorage::locked($this->directory, 'limits', function () use ($ids, $folder) {
            $entries = new FormEntries($this->directory);
            $changes = [];
            foreach ($ids as $id) {
                if (!is_string($id) || (!$entries->read($id) && !$entries->read($id . '-read'))) {
                    throw new RuntimeException('A conversation changed. Refresh the list and try again.', 409);
                }
                $metadata = $this->metadata($id);
                if ($folder !== $metadata['folder']) $metadata['trashedAt'] = $folder === 'trash' ? time() : 0;
                $changes[$this->path($id)] = ['folder'=>$folder] + $metadata;
            }
            foreach ($changes as $path=>$change) FormStorage::save($path, $change);
        });
    }

    // Called only by manual queue processing or a configured scheduler. Keep work bounded per run.
    public function purgeTrash(): int
    {
        $days = Connections::load($this->directory)['trashDays'] ?? 0;
        if (!$days) return 0;
        return FormStorage::locked($this->directory, 'limits', function () use ($days) {
            $cutoff = time() - $days * 86400;
            $entries = new FormEntries($this->directory);
            $pending = [];
            foreach ((new DeliveryQueue($this->directory))->summary()['jobs'] as $job) {
                if (in_array($job['state'],['attempting','queued','retry','uncertain'],true)) $pending[$job['submission']] = true;
            }
            $removed = 0;
            foreach ($entries->ids() as $id) {
                $ref = FormEntries::reference($id);
                $metadata = FormStorage::read($this->path($ref));
                if (!$metadata || $metadata['folder'] !== 'trash' || empty($metadata['trashedAt']) || $metadata['trashedAt'] > $cutoff
                    || isset($pending[$ref]) || is_file($this->directory . '/mail-intake-' . $ref . '.intent')) continue;
                $entries->change($id,'delete');
                if (!unlink($this->path($ref))) throw new RuntimeException('Could not remove conversation metadata.',503);
                if (++$removed === 25) break;
            }
            return $removed;
        });
    }

    // Never infer a match from a subject line or sender alone. Header matches do not authenticate the sender.
    public function associate(array $messages, string $account): array
    {
        $references = [];
        foreach ((new DeliveryQueue($this->directory))->summary()['jobs'] as $job) {
            if ($job['state'] !== 'accepted' || !$job['submission']) continue;
            // A provider's delivery reference may differ from the RFC Message-ID seen by the recipient.
            $ref = ($job['provider'] ?? '') === 'brevo' ? ($job['providerId'] ?? '') : ($job['messageId'] ?? '');
            if ($ref !== '') $references[$ref][] = $job;
        }
        return FormStorage::locked($this->directory, 'limits', function () use ($references, $messages, $account) {
            $entries = new FormEntries($this->directory);
            foreach ($messages as &$item) {
                $matches = $references[$item['in-reply-to']] ?? [];
                if (count($matches) !== 1 || !preg_match('/^<[^<>\s]{1,250}>$/D', $item['message-id'])) continue;
                $source = $item['from'];
                if (preg_match('/^[^<>,]*<([^<>]+)>$/D', $source, $match)) $source = $match[1];
                if (strcasecmp($source, $matches[0]['to']) !== 0 || strlen($item['subject']) > 512 || strlen($item['date']) > 120) continue;
                $id = $matches[0]['submission'];
                if (!$entries->read($id) && !$entries->read($id . '-read')) continue;
                $item['submission'] = $id;
                $metadata = $this->metadata($id);
                $key = hash('sha256', $item['message-id']);
                $existing = $metadata['incoming'][$key] ?? null;
                if ($existing && ($existing['text'] !== '' || empty($item['text']) || strcasecmp($existing['from'],$source) !== 0)) continue;
                $metadata['incoming'][$key] = ['account'=>$account,'from'=>$source,'subject'=>$item['subject'],'date'=>$item['date'],'text'=>$item['text'] ?? ''];
                $metadata['incoming'] = array_slice($metadata['incoming'], -40, null, true);
                FormStorage::save($this->path($id), $metadata);
            }
            return $messages;
        });
    }
}
