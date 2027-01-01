<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

use FileMagician\Modules\Forms\Repositories\FormEntries;
use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\Repositories\Connections;
use RuntimeException;

final class Threads
{
    private const DEFAULT_METADATA = [
        'folder'=>'inbox','starred'=>false,'notes'=>'','draft'=>'','priority'=>'normal',
        'envelope'=>[], 'trashedAt'=>0, 'status'=>'open','labels'=>'','assignee'=>'','incoming'=>[],
    ];
    private readonly SiteDatabase $db;

    public function __construct(private readonly string $directory)
    {
        $this->db = SiteDatabase::open($directory);
    }

    private function reference(string $id): string
    {
        if ($id === 'compose') return 'compose';
        $id = FormEntries::reference($id);
        if (!preg_match('/^\d{10}-[a-f0-9]{24}$/D', $id)) throw new RuntimeException('Choose a conversation.', 400);
        return $id;
    }

    private function metadata(string $id): array
    {
        return ($this->db->get('mail_threads', $this->reference($id)) ?? []) + self::DEFAULT_METADATA;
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

    public function list(string $folder, string $query, int $offset, string $sort = 'received', string $direction = 'desc'): array
    {
        $items = $keys = [];
        // Stream in timestamp order and stop at the first match beyond a chronological page.
        $sql = 'SELECT e.id,e.read,e.payload,t.payload AS metadata FROM entries e
            LEFT JOIN mail_threads t ON t.id=e.id';
        $where = $folder === 'unread' ? ' WHERE e.read=0' : '';
        $order = $sort === 'received' && $direction === 'asc' ? ' ORDER BY e.id ASC' : ' ORDER BY e.id DESC';
        // Filter before OFFSET so sparse folders never return a short or misleading page.
        if ($sort === 'received' && $query === '' && $this->db->supportsJson()) {
            $condition = match ($folder) {
                'starred' => "json_extract(t.payload,'$.starred')=1",
                'drafts' => "json_extract(t.payload,'$.draft')<>''",
                default => "coalesce(json_extract(t.payload,'$.folder'),'inbox')=?",
            };
            $args = in_array($folder,['starred','drafts'],true) ? [] : [$folder === 'unread' ? 'inbox' : $folder];
            $where .= ($where ? ' AND ' : ' WHERE ') . $condition;
            $rows = $this->db->run($sql . $where . $order . ' LIMIT 26 OFFSET ?', [...$args,$offset]);
            foreach ($rows as $row) {
                if (count($items) === 25) return ['items'=>$items,'more'=>true];
                $items[] = self::rowSummary($row);
            }
            return ['items'=>$items,'more'=>false];
        }
        foreach ($this->db->run($sql . $where . $order) as $row) {
            $id = $row['id'] . ($row['read'] ? '-read' : '');
            $metadata = $row['metadata'] === null ? self::DEFAULT_METADATA
                : json_decode($row['metadata'], true, 24, JSON_THROW_ON_ERROR) + self::DEFAULT_METADATA;
            if (!match ($folder) {
                'starred' => $metadata['starred'],
                'drafts' => $metadata['draft'] !== '',
                'unread' => $metadata['folder'] === 'inbox',
                default => $folder === $metadata['folder'],
            }) continue;
            $record = json_decode($row['payload'], true, 24, JSON_THROW_ON_ERROR);
            if ($query !== '' && stripos($record['form'] . ' ' . $id . ' ' . ($record['replyAddress'] ?? '') . ' ' . ($record['department'] ?? '') . ' '
                . $metadata['labels'] . ' ' . $metadata['assignee'] . ' ' . $metadata['status'] . ' '
                . $metadata['priority'] . ' ' . implode(' ', $record['tags'] ?? []) . ' ' . implode(' ', array_column($record['answers'], 'value')), $query) === false) continue;
            if ($sort !== 'received') {
                $keys[$id] = match ($sort) {
                    'form' => $record['form'],
                    'status', 'priority' => $metadata[$sort],
                    'sender' => self::sender(array_column($record['answers'], 'value', 'name'), $record['replyAddress'] ?? ''),
                    default => self::summary($id, $record, $metadata)[$sort],
                };
                continue;
            }
            if ($offset > 0) {
                --$offset;
                continue;
            }
            if (count($items) === 25) return ['items'=>$items,'more'=>true];
            $items[] = self::summary($id, $record, $metadata);
        }
        if ($sort === 'received') return ['items'=>$items,'more'=>false];
        if ($direction === 'asc') asort($keys, SORT_NATURAL | SORT_FLAG_CASE);
        else arsort($keys, SORT_NATURAL | SORT_FLAG_CASE);
        $page = array_keys(array_slice($keys, $offset, 25, true));
        if ($page) {
            $marks = implode(',', array_fill(0,count($page),'?'));
            $rows = $this->db->run($sql . " WHERE e.id IN ($marks)", array_map(FormEntries::reference(...), $page));
            $summaries = [];
            foreach ($rows as $row) $summaries[$row['id']] = self::rowSummary($row);
            foreach ($page as $id) {
                $key = FormEntries::reference($id);
                if (isset($summaries[$key])) $items[] = $summaries[$key];
            }
        }
        return ['items'=>$items,'more'=>count($keys) > $offset + 25];
    }

    private static function rowSummary(array $row): array
    {
        $metadata = $row['metadata'] === null ? [] : json_decode($row['metadata'], true, 24, JSON_THROW_ON_ERROR);
        return self::summary($row['id'] . ($row['read'] ? '-read' : ''),
            json_decode($row['payload'], true, 24, JSON_THROW_ON_ERROR), $metadata + self::DEFAULT_METADATA);
    }

    private static function sender(array $fields, string $address): string
    {
        preg_match('/^.{0,100}/us', $fields['name'] ?? $fields['full_name'] ?? '', $sender);
        return trim($sender[0] ?? '') ?: ($address ?: 'Site visitor');
    }

    private static function summary(string $id, array $record, array $metadata): array
    {
        $fields = array_column($record['answers'], 'value', 'name');
        $address = $record['replyAddress'] ?? '';
        $excerpt = $fields['message'] ?? $fields['comments'] ?? $fields['description'] ?? '';
        preg_match('/^.{0,160}/us', $excerpt, $preview);
        return ['id'=>FormEntries::reference($id), 'form'=>$record['form'], 'received'=>$record['received'],
            'sender'=>self::sender($fields, $address), 'address'=>$address,
            'subject'=>$fields['subject'] ?? $record['form'], 'preview'=>$preview[0] ?? '', 'folder'=>$metadata['folder'],
            'status'=>$metadata['status'], 'priority'=>$metadata['priority'], 'starred'=>$metadata['starred'], 'read'=>str_ends_with($id, '-read')];
    }

    public function save(string $id, array $change): array
    {
        return $this->db->transaction(function () use ($id, $change) {
            $id = $this->reference($id);
            if ($id !== 'compose' && !$this->db->value('SELECT 1 FROM entries WHERE id=?', [$id])) {
                throw new RuntimeException('The submission is no longer available.', 404);
            }
            $metadata = $this->metadata($id);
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
                foreach (['to'=>Recipients::FIELD_BYTES,'cc'=>Recipients::FIELD_BYTES,'bcc'=>Recipients::FIELD_BYTES,
                    'subject'=>256,'signature'=>2000,'reference'=>40,'format'=>4] as $key=>$limit) {
                    if (!isset($change[$key])) continue;
                    if (!is_string($change[$key]) || strlen($change[$key]) > $limit) throw new RuntimeException('Check the draft fields.',400);
                    $metadata['envelope'][$key] = $change[$key];
                }
            }
            $metadata = compact('folder','starred','notes','draft','priority','status','labels','assignee') + $metadata;
            $this->db->put('mail_threads', $id, $metadata);
            return $metadata;
        });
    }

    public function mark(array $ids, bool $read): void
    {
        if (!$ids || count($ids) > 25) throw new RuntimeException('Choose up to 25 conversations.',400);
        $this->db->transaction(function () use ($ids, $read) {
            $entries = new FormEntries($this->directory);
            $changes = [];
            foreach (array_unique($ids) as $id) {
                if (!is_string($id) || $id !== FormEntries::reference($id)) throw new RuntimeException('Invalid conversation.',400);
                $current = $entries->read($id) ? $id : $id . '-read';
                if ($current !== $id && !$entries->read($current)) {
                    throw new RuntimeException('A conversation changed. Refresh the list and try again.',409);
                }
                if (($current !== $id) !== $read) $changes[] = $current;
            }
            foreach ($changes as $current) $entries->change($current, $read ? 'read' : 'unread');
        });
    }

    public function move(array $ids, string $folder): void
    {
        if (!$ids || count($ids) > 25 || !in_array($folder, ['inbox','archive','spam','trash'], true)) {
            throw new RuntimeException('Choose up to 25 conversations and a destination.', 400);
        }
        $this->db->transaction(function () use ($ids, $folder) {
            $entries = new FormEntries($this->directory);
            $changes = [];
            foreach ($ids as $id) {
                if (!is_string($id) || (!$entries->read($id) && !$entries->read($id . '-read'))) {
                    throw new RuntimeException('A conversation changed. Refresh the list and try again.', 409);
                }
                $metadata = $this->metadata($id);
                if ($folder !== $metadata['folder']) $metadata['trashedAt'] = $folder === 'trash' ? time() : 0;
                $changes[$this->reference($id)] = ['folder'=>$folder] + $metadata;
            }
            foreach ($changes as $ref=>$change) $this->db->put('mail_threads', $ref, $change);
        });
    }

    // Called only by manual queue processing or a configured scheduler. Keep work bounded per run.
    public function purgeTrash(): int
    {
        $days = Connections::load($this->directory)['trashDays'] ?? 0;
        if (!$days) return 0;
        return $this->db->transaction(function () use ($days) {
            $cutoff = time() - $days * 86400;
            $entries = new FormEntries($this->directory);
            $pending = [];
            foreach ((new DeliveryQueue($this->directory))->summary()['jobs'] as $job) {
                if (in_array($job['state'],['attempting','queued','retry','uncertain'],true)) $pending[$job['submission']] = true;
            }
            $removed = 0;
            foreach ($entries->ids() as $id) {
                $ref = FormEntries::reference($id);
                $metadata = $this->db->get('mail_threads', $this->reference($ref));
                if (!$metadata || $metadata['folder'] !== 'trash' || empty($metadata['trashedAt']) || $metadata['trashedAt'] > $cutoff
                    || isset($pending[$ref]) || $this->db->has('intake', $ref)) continue;
                $entries->change($id,'delete');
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
        return $this->db->transaction(function () use ($references, $messages, $account) {
            $entries = new FormEntries($this->directory);
            foreach ($messages as &$item) {
                $matches = $references[$item['in-reply-to']] ?? [];
                if (count($matches) !== 1 || !preg_match('/^<[^<>\s]{1,250}>$/D', $item['message-id'])) continue;
                $source = $item['from'];
                if (preg_match('/^[^<>,]*<([^<>]+)>$/D', $source, $match)) $source = $match[1];
                if (!Recipients::includes($matches[0], $source) || strlen($item['subject']) > 512 || strlen($item['date']) > 120) continue;
                $id = $matches[0]['submission'];
                if (!$entries->read($id) && !$entries->read($id . '-read')) continue;
                $item['submission'] = $id;
                $metadata = $this->metadata($id);
                $key = hash('sha256', $item['message-id']);
                $existing = $metadata['incoming'][$key] ?? null;
                if ($existing && ($existing['text'] !== '' || empty($item['text']) || strcasecmp($existing['from'],$source) !== 0)) continue;
                $metadata['incoming'][$key] = ['account'=>$account,'from'=>$source,'subject'=>$item['subject'],'date'=>$item['date'],'text'=>$item['text'] ?? ''];
                $metadata['incoming'] = array_slice($metadata['incoming'], -40, null, true);
                $this->db->put('mail_threads', $this->reference($id), $metadata);
            }
            return $messages;
        });
    }
}
