<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Services;

use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\DeliveryQueue;
use FileMagician\Modules\Mail\Services\EmailTemplate;

final class FormActions
{
    public static function prepare(string $dir, array $form, array &$entry): ?array
    {
        $settings = Connections::load($dir);
        $mode = Connections::local() ? 'capture' : ($settings['formActions'] ?? 'disabled');
        $fields = array_column($entry['answers'], 'value', 'name');
        $jobs = [];
        foreach (array_slice($form['actions'] ?? [], 0, 8) as $action) {
            $condition = $action['when'] === '' || ((($fields[$action['when']] ?? '') === $action['equals']) !== $action['otherwise']);
            if (!$action['enabled'] || !$condition) continue;
            if ($action['type'] === 'tag') {
                $entry['tags'] = array_values(array_unique([...($entry['tags'] ?? []), $action['value']]));
                continue;
            }
            if ($action['type'] === 'receipt') {
                $entry['downloadReceipt'] = true;
                continue;
            }
            if ($action['type'] === 'assign') {
                $entry['department'] = $action['value'];
                continue;
            }
            if ($mode === 'disabled') continue;
            if ($action['type'] === 'webhook') {
                $jobs[] = ['id'=>$action['id'],'type'=>'webhook','mode'=>$mode];
                continue;
            }
            if (!in_array($action['type'], ['notify','reply','appointment'], true)) continue;
            $visitor = ($form['fields'][$action['field']]['type'] ?? '') === 'email' ? ($fields[$action['field']] ?? '') : '';
            if (!Connections::address($visitor)) $visitor = '';
            $to = $action['type'] === 'notify' ? $action['to'] : $visitor;
            if (!Connections::address($to)) continue;
            $jobs[] = [
                'id'=>$action['id'],'type'=>$action['type'],'to'=>$to, 'mode'=>$mode,
                'reference'=>$action['connection'] ?: ($form['connection'] ?? ''),
                'replyTo'=>$action['type'] === 'notify' ? $visitor : '',
                'template'=>$action['template'] ?? null,
                'site'=>['name'=>$form['siteName'] ?? '', 'logo'=>$form['siteLogo'] ?? ''],
            ];
        }
        return $jobs ? ['actions'=>$jobs] : DeliveryQueue::intakeIntent($dir, $form['connection'] ?? '');
    }

    public static function enqueue(string $dir, DeliveryQueue $queue, string $id, array $entry, array $action): ?string
    {
        $mode = $action['mode'];
        if ($mode === 'live' && (Connections::load($dir)['formActions'] ?? 'disabled') !== 'live') return null;
        if ($action['type'] === 'webhook') {
            $payload = json_encode(['submission'=>$id,'form'=>$entry['form'],'page'=>$entry['page'],'received'=>$entry['received'],
                'answers'=>$entry['answers'],'tags'=>$entry['tags'] ?? [],'department'=>$entry['department'] ?? ''], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            return $queue->enqueue('webhook@example.invalid','Form webhook ' . $id,$payload,'','',$mode === 'live',
                submission:$id, action:'form-hook-' . $action['id'], captureOnly:$mode === 'capture');
        }
        $fields = EmailTemplate::fields($entry, $id, $action['site']);
        if (in_array($action['type'], ['reply','appointment'],true)) {
            $settings = Connections::load($dir);
            foreach ($settings['connections'] as $sender) {
                if (strcasecmp($sender['from'],$action['to']) === 0 || strcasecmp($sender['replyTo'],$action['to']) === 0) return null;
            }
            if (!self::reserveReply($dir, $action['to'], $id, $action['id'])) return null;
            // Replies to visitor-supplied addresses get only non-message metadata and a bounded name.
            $name = $fields['name'] ?? '';
            $fields = array_intersect_key($fields, array_flip(['form.name','submission.id','submission.date','site.name','site.logo']));
            if (strlen($name) <= 100 && preg_match('/^[\p{L}\p{M}\p{Zs}\x27-]+$/uD', $name)) $fields['name'] = $name;
        }
        $template = $action['template'] ?? self::defaultTemplate($action['type']);
        $message = EmailTemplate::render($template, $fields);
        if (!$message['subject'] || in_array('Add message content.', $message['warnings'], true)
            || strlen($message['html']) > 65400 || strlen($message['text']) > 65400) {
            $message = EmailTemplate::render(self::defaultTemplate($action['type']), $fields);
            if (strlen($message['html']) > 65400 || strlen($message['text']) > 65400) {
                // The inbox retains full answers. Keep very large submissions out of email.
                $fields['submission.answers'] = 'Open the form inbox to read the submission.';
                $message = EmailTemplate::render(self::defaultTemplate($action['type']), $fields);
            }
        }
        if ($action['type'] === 'notify') {
            $reference = 'Reference ' . $id;
            if (!str_contains($message['text'], $id)) $message['text'] .= "\n\n" . $reference;
            if (!str_contains($message['html'], $id)) {
                $message['html'] = str_replace('</body>', '<p>' . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . '</p></body>', $message['html']);
            }
        }
        return $queue->enqueue($action['to'], $message['subject'], $message['text'], $message['html'], $action['reference'],
            $mode === 'live', '', $id, 'form-' . $action['id'], captureOnly:$mode === 'capture', replyTo:$action['replyTo']);
    }

    private static function reserveReply(string $dir, string $to, string $id, string $action): bool
    {
        $db = SiteDatabase::open($dir);
        return $db->transaction(static function () use ($db, $to, $id, $action) {
            $now = time();
            $db->run('DELETE FROM reply_limits WHERE expires<=?', [$now]);
            $key = hash('sha256', strtolower($to));
            $claim = $id . '/' . $action;
            $existing = $db->run('SELECT claim FROM reply_limits WHERE recipient=?', [$key])->fetchColumn();
            if ($existing !== false) return $existing === $claim;
            if ((int)$db->run('SELECT count(*) FROM reply_limits')->fetchColumn() >= 4096) return false;
            $db->run('INSERT INTO reply_limits(recipient,claim,expires) VALUES (?,?,?)', [$key,$claim,$now + 900]);
            return true;
        });
    }

    private static function defaultTemplate(string $type): array
    {
        if ($type === 'appointment') {
            return ['subject'=>'We received your appointment request','blocks'=>[
                ['type'=>'text','text'=>'Hi {{name | there}}, we will contact you to confirm availability. Your request reference is {{submission.id}}.'],
            ]];
        }
        return $type === 'reply'
            ? ['subject'=>'We received your message', 'blocks'=>[['type'=>'text','text'=>"Hi {{name | there}},\n\nThank you for writing. Your reference is {{submission.id}}."]]]
            : ['subject'=>'New {{form.name | form}} submission', 'blocks'=>[['type'=>'text','text'=>"Reference {{submission.id}}\n\n{{submission.answers}}"]]];
    }
}
