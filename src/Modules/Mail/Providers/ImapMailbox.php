<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Providers;

use FileMagician\Modules\Forms\Repositories\SiteDatabase;
use FileMagician\Modules\Mail\Repositories\Connections;
use FileMagician\Modules\Mail\Services\Threads;
use RuntimeException;

final class ImapMailbox
{
    private readonly SiteDatabase $db;

    public function __construct(private readonly string $dir)
    {
        $this->db = SiteDatabase::open($dir);
    }

    public function list(): array
    {
        return array_map(static function (array $connection) {
            $connection['hasPassword'] = true;
            unset($connection['username'], $connection['password'], $connection['nextSync']);
            return $connection;
        }, $this->connections());
    }

    private function connections(): array
    {
        return $this->db->get('settings', 'mailboxes') ?? [];
    }

    public function save(array $input): void
    {
        $id = $input['reference'] ?? null;
        $name = $input['name'] ?? null;
        $host = $input['host'] ?? null;
        $user = $input['username'] ?? '';
        $password = $input['password'] ?? '';
        $scheduled = ($input['scheduled'] ?? '') === '1';
        $keyword = $input['keyword'] ?? '';
        $label = $input['label'] ?? '';
        if (!is_string($keyword) || !is_string($label) || strlen($keyword) > 100 || strlen($label) > 40
            || (trim($keyword) === '') !== (trim($label) === '')) throw new RuntimeException('Provide both the mailbox keyword and its label.',400);
        $port = filter_var($input['port'] ?? 993, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>65535]]);
        if (!Connections::reference($id) || !is_string($name) || $name === '' || strlen($name) > 120
            || !is_string($host) || strlen($host) > 253
            || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/iD', $host)
            || !is_string($user) || strlen($user) > 512 || !is_string($password) || strlen($password) > 2048
            || preg_match('/[\x00-\x1f\x7f]/', $user . $password) || $port === false) {
            throw new RuntimeException('Check the mailbox name, reference, public hostname and TLS port.', 400);
        }
        $this->db->transaction(function () use ($id,$name,$host,$port,$user,$password,$keyword,$label,$scheduled) {
            $all = $this->connections();
            if (!isset($all[$id]) && count($all) >= 12) throw new RuntimeException('This site has reached its mailbox limit.', 409);
            $match = isset($all[$id]) && $all[$id]['host'] === strtolower($host) && $all[$id]['port'] === $port;
            $username = $user === '' && $match ? $all[$id]['username'] : $user;
            $secret = $password === '' && $match && ($user === '' || $user === $all[$id]['username']) ? $all[$id]['password'] : $password;
            if ($username === '' || $secret === '') throw new RuntimeException('Enter the mailbox username and password.', 400);
            $all[$id] = ['name'=>$name,'host'=>strtolower($host),'port'=>$port,'username'=>$username,'password'=>$secret,
                'keyword'=>trim($keyword),'label'=>trim($label),'scheduled'=>$scheduled,'revision'=>bin2hex(random_bytes(12))];
            $this->db->put('settings', 'mailboxes', $all);
        });
    }

    public function remove(string $id): void
    {
        $this->db->transaction(function () use ($id) {
            $all = $this->connections();
            unset($all[$id]);
            $this->db->put('settings', 'mailboxes', $all);
        });
    }

    private function open(string $id, ?string $revision = null): array
    {
        $connection = $this->connections()[$id] ?? throw new RuntimeException('Choose a connected mailbox.', 404);
        if ($revision !== null && ($connection['revision'] ?? '') !== $revision) {
            throw new RuntimeException('Mailbox settings changed. Reload the account before continuing.',409);
        }
        if (!function_exists('curl_init') || !defined('FILTER_FLAG_GLOBAL_RANGE') || !in_array('imaps', curl_version()['protocols'], true)) {
            throw new RuntimeException('Mailbox access requires PHP 8.2 or newer with IMAPS support in cURL.', 503);
        }
        $host = $connection['host'];
        $ip = '';
        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $address) {
            $value = $address['ip'] ?? $address['ipv6'] ?? '';
            if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                $ip = str_contains($value, ':') ? '[' . $value . ']' : $value;
                break;
            }
        }
        if ($ip === '') throw new RuntimeException('The mailbox hostname must resolve to a public address.', 503);
        $port = $connection['port'];
        $curl = curl_init();
        $deadline = microtime(true) + 15;
        if (!$curl || !curl_setopt_array($curl, [
            CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false, CURLOPT_RESOLVE=>["$host:$port:$ip"],
            CURLOPT_USERNAME=>$connection['username'], CURLOPT_PASSWORD=>$connection['password'],
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_TIMEOUT=>8,CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_NOPROGRESS=>false, CURLOPT_PROGRESSFUNCTION=>static fn() => microtime(true) > $deadline ? 1 : 0,
        ])) throw new RuntimeException('Could not initialize IMAPS.',503);
        return [$curl, "imaps://$host:$port/"];
    }

    private static function request(\CurlHandle $curl, string $url, ?string $command = null, int $limit = 65536): string
    {
        $bytes = '';
        if (!curl_setopt_array($curl, [
            CURLOPT_URL=>$url, CURLOPT_CUSTOMREQUEST=>$command,
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$bytes, $limit): int {
                if (strlen($bytes) + strlen($chunk) > $limit) return 0;
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ]) || curl_exec($curl) === false) {
            throw new RuntimeException('The mailbox request failed. Check TLS, credentials, folder name or message size.', 503);
        }
        return $bytes;
    }

    private static function validFolder(string $name): bool
    {
        return preg_match('~^[a-zA-Z0-9\[][a-zA-Z0-9 ._/\[\]-]{0,100}$~D', $name) && !preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $name);
    }

    public static function folderNames(string $response): array
    {
        $names = [];
        foreach (preg_split('/\r?\n/', $response) as $line) {
            if (!preg_match('/^\* LIST \(([^)]*)\) (?:"."|NIL) (?:"([^"]+)"|(\S+))$/iD',$line,$parts)
                || stripos($parts[1],'\\Noselect') !== false) continue;
            $name = $parts[2] !== '' ? $parts[2] : $parts[3];
            if (self::validFolder($name)) $names[] = $name;
            if (count($names) >= 100) break;
        }
        return array_values(array_unique($names));
    }

    public function folders(string $id): array
    {
        [$curl,$url] = $this->open($id);
        return self::folderNames(self::request($curl,$url,'LIST "" "*"'));
    }

    public function editFolder(string $id, string $revision, string $name, string $previous = ''): void
    {
        if (!self::validFolder($name) || strcasecmp($name,'INBOX') === 0 ||
            ($previous !== '' && (!self::validFolder($previous) || strcasecmp($previous,'INBOX') === 0 || $previous === $name))) {
            throw new RuntimeException('Choose a different folder name. INBOX is reserved.',400);
        }
        [$curl,$url] = $this->open($id,$revision);
        self::request($curl,$url,$previous === '' ? 'CREATE "' . $name . '"' : 'RENAME "' . $previous . '" "' . $name . '"');
    }

    private static function mailboxUrl(\CurlHandle $curl, string $url, string $folder, string $expected = ''): array
    {
        $status = self::request($curl,$url,'STATUS "' . $folder . '" (UIDVALIDITY)');
        if (!preg_match('/\bUIDVALIDITY ([1-9][0-9]{0,9})\b/i',$status,$match)) {
            throw new RuntimeException('The server did not identify the mailbox. Refresh to try again.',503);
        }
        if ($expected !== '' && $expected !== $match[1]) throw new RuntimeException('The mailbox changed. Refresh the folder.',409);
        return [$url . rawurlencode($folder) . ';UIDVALIDITY=' . $match[1],$match[1]];
    }

    // Publish only complete snapshots. A failed refresh leaves the last good INBOX available for retry.
    public function refresh(string $id, string $folder, string $revision): array
    {
        if (!self::validFolder($folder)) throw new RuntimeException('Choose a folder.',400);
        [$curl,$url] = $this->open($id,$revision);
        [$url,$validity] = self::mailboxUrl($curl,$url,$folder);
        // libcurl fetches BODY[HEADER]. EXAMINE keeps the selected mailbox read-only.
        self::request($curl,$url,'EXAMINE "' . $folder . '"');
        $search = self::request($curl,$url,'UID SEARCH SINCE ' . gmdate('d-M-Y',time() - 30 * 86400));
        $ids = self::uids($search);
        $unseen = $ids ? self::uids(self::request($curl,$url,'UID SEARCH UNSEEN UID ' . implode(',',$ids))) : [];
        $account = $this->connections()[$id] ?? [];
        $messages = [];
        foreach ($ids as $uid) {
            $raw = self::request($curl,$url . '/;UID=' . $uid . '/;SECTION=HEADER');
            $headers = self::mailHeaders($raw);
            $label = !empty($account['keyword']) && stripos($headers['subject'] . ' ' . $headers['from'],$account['keyword']) !== false
                ? $account['label'] : '';
            $messages[] = ['uid'=>$uid,'unread'=>in_array($uid,$unseen,true),'label'=>$label] + $headers;
        }
        return $this->db->transaction(function () use ($id,$folder,$revision,$validity,$messages) {
            $all = $this->connections();
            if (($all[$id]['revision'] ?? null) !== $revision) throw new RuntimeException('Mailbox changed during refresh.',409);
            $snapshot = ['at'=>time(),'validity'=>$validity,'items'=>(new Threads($this->dir))->associate($messages,$id)];
            if (strcasecmp($folder,'INBOX') === 0) {
                $all[$id]['snapshot'] = $snapshot;
                $all[$id]['nextSync'] = time() + 300;
                $this->db->put('settings', 'mailboxes', $all);
            }
            return $snapshot;
        });
    }

    // Reserve one due account per pass. A crashed worker leaves a bounded delay, never a permanent lock.
    public function syncDue(): void
    {
        if (Connections::local() || !$this->db->has('settings', 'mailboxes')) return;
        $due = $this->db->transaction(function () {
            $all = $this->connections();
            $due = array_filter($all,static fn($item) => !empty($item['scheduled']) && ($item['nextSync'] ?? 0) <= time());
            if (!$due) return null;
            uasort($due,static fn($a,$b) => ($a['nextSync'] ?? 0) <=> ($b['nextSync'] ?? 0));
            $id = array_key_first($due);
            $all[$id]['nextSync'] = time() + 300;
            $this->db->put('settings', 'mailboxes', $all);
            return [$id,$all[$id]['revision']];
        });
        if ($due) $this->refresh($due[0],'INBOX',$due[1]);
    }

    public static function uids(string $bytes): array
    {
        if (!preg_match('/^(?:\* )?SEARCH(?: ([0-9 ]+))?\r?$/m', $bytes, $matches)) throw new RuntimeException('Invalid IMAP search response.',503);
        $ids = array_filter(explode(' ', trim($matches[1] ?? '')), static fn($id) => preg_match('/^[1-9][0-9]{0,9}$/D', $id));
        rsort($ids, SORT_NUMERIC);
        return array_slice(array_values(array_unique($ids)),0,10);
    }

    public static function mailHeaders(string $raw): array
    {
        $header = preg_split('/\r?\n\r?\n/', $raw, 2)[0];
        $header = preg_replace('/\r?\n[ \t]+/', ' ', $header);
        $fields = ['subject'=>'','from'=>'','date'=>'','message-id'=>'','in-reply-to'=>''];
        $seen = [];
        foreach (preg_split('/\r?\n/', $header) as $line) {
            [$key,$value] = array_pad(explode(':',$line,2),2,'');
            $key = strtolower($key);
            if (!array_key_exists($key,$fields)) continue;
            if (isset($seen[$key])) {
                // Never link a message with ambiguous sender or reply headers.
                if (in_array($key,['from','message-id','in-reply-to'],true)) $fields[$key] = '';
                continue;
            }
            $seen[$key] = true;
            $value = trim($value);
            if (function_exists('iconv_mime_decode')) $value = @iconv_mime_decode($value,ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8') ?: $value;
            $fields[$key] = strlen($value) <= 1024 && preg_match('//u',$value) ? $value : '';
        }
        return $fields;
    }

    /** Extract one readable body, without loading external resources or copying attachments. */
    public static function bodyText(string $raw, int $depth = 0): string
    {
        if ($depth > 4 || strlen($raw) > 524288) return '';
        $parts = preg_split('/\r?\n\r?\n/', $raw, 2);
        if (count($parts) !== 2) return '';
        [$headers,$body] = $parts;
        $headers = preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        if (preg_match('/^Content-Disposition:\h*attachment/im', $headers)) return '';
        preg_match('/^Content-Type:\h*([^\r\n]+)/im', $headers, $type);
        $content = $type[1] ?? 'text/plain';
        $mime = strtolower(trim(explode(';', $content, 2)[0]));
        if (str_starts_with($mime,'multipart/')) {
            if (!preg_match('/;\h*boundary\h*=\h*(?:"([^"]{1,70})"|([^;\s]{1,70}))/i', $content, $boundary)) return '';
            $delimiter = preg_quote($boundary[1] ?: $boundary[2], '/');
            $parts = preg_split('/^--' . $delimiter . '(?:--)?\h*\r?$/m', $body, 34);
            foreach (array_slice($parts,1,-1) as $part) {
                $text = self::bodyText(ltrim($part,"\r\n"), $depth + 1);
                if ($text !== '') return $text;
            }
            return '';
        }
        if (!in_array($mime,['text/plain','text/html'],true)) return '';
        preg_match('/^Content-Transfer-Encoding:\h*(\S+)/im', $headers, $encoding);
        $text = match (strtolower($encoding[1] ?? '')) {
            'base64' => base64_decode($body,true),
            'quoted-printable' => quoted_printable_decode($body),
            '','7bit','8bit' => $body,
            default => false,
        };
        if ($text === false || !preg_match('//u',$text)) return '';
        if ($mime === 'text/html') {
            $text = preg_replace('~<(style|script)\b[^>]*>.*?</\1>~is', '', $text) ?? '';
            $text = preg_replace('~<(?:br\b[^>]*|/p|/div|/li)>~i', "\n", $text);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim($text);
    }

    /** Only move a specific UID. Never expunge other messages or guess a destination. */
    public function trash(string $id, string $folder, string $uid, string $revision, string $validity): void
    {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D',$uid) || !self::validFolder($folder) || $validity === '') {
            throw new RuntimeException('Refresh the mailbox and choose a message.',400);
        }
        [$curl,$url] = $this->open($id,$revision);
        $trash = [];
        foreach (explode("\n",self::request($curl,$url,'LIST "" "*"')) as $line) {
            if (!preg_match('/^\* LIST \(([^)]*)\)/i',$line,$parts)) continue;
            $name = self::folderNames(trim($line))[0] ?? '';
            if ($name !== '' && in_array('\trash', explode(' ',strtolower($parts[1])),true)) $trash[] = $name;
        }
        if (count($trash) !== 1 || strcasecmp($folder,$trash[0]) === 0) {
            throw new RuntimeException('No distinct Trash folder was identified. Move the message in your email provider.',409);
        }
        [$url] = self::mailboxUrl($curl,$url,$folder,$validity);
        self::request($curl,$url,'UID MOVE ' . $uid . ' "' . $trash[0] . '"');
        if (in_array($uid,self::uids(self::request($curl,$url,'UID SEARCH UID ' . $uid)),true)) {
            throw new RuntimeException('Move was not confirmed. Refresh the mailbox.',409);
        }
        if (strcasecmp($folder,'INBOX') !== 0) return;
        $this->db->transaction(function () use ($id,$revision,$validity,$uid) {
            $all = $this->connections();
            if (($all[$id]['revision'] ?? null) !== $revision || ($all[$id]['snapshot']['validity'] ?? null) !== $validity) return;
            $items = $all[$id]['snapshot']['items'];
            $all[$id]['snapshot']['items'] = array_values(array_filter($items,static fn($item) => $item['uid'] !== $uid));
            $this->db->put('settings', 'mailboxes', $all);
        });
    }

    public function message(string $id, string $folder, string $uid, string $revision, string $validity, ?bool $read = null): array
    {
        if (!preg_match('/^[1-9][0-9]{0,9}$/D',$uid) || !self::validFolder($folder) || $validity === '') {
            throw new RuntimeException('Refresh the mailbox and choose a message.',400);
        }
        [$curl,$url] = $this->open($id,$revision);
        [$url] = self::mailboxUrl($curl,$url,$folder,$validity);
        $result = [];
        if ($read !== null) {
            self::request($curl,$url,'UID STORE ' . $uid . ($read ? ' +' : ' -') . 'FLAGS.SILENT (\Seen)');
        } else {
            $raw = self::request($curl,$url . '/;UID=' . $uid,limit:524288);
            $result = self::mailHeaders($raw) + ['eml'=>base64_encode($raw),'text'=>self::bodyText($raw)];
        }
        $unseen = self::uids(self::request($curl,$url,'UID SEARCH UNSEEN UID ' . $uid));
        $unread = in_array($uid,$unseen,true);
        if ($read !== null && $unread === $read) throw new RuntimeException('Read state changed. Refresh the mailbox.',409);
        if (strcasecmp($folder,'INBOX') === 0) {
            $this->db->transaction(function () use ($id,$revision,$validity,$uid,$unread) {
                $all = $this->connections();
                if (($all[$id]['revision'] ?? null) !== $revision || ($all[$id]['snapshot']['validity'] ?? null) !== $validity) return;
                foreach ($all[$id]['snapshot']['items'] as &$item) {
                    if ($item['uid'] === $uid) $item['unread'] = $unread;
                }
                $this->db->put('settings', 'mailboxes', $all);
            });
        }
        return $result + ['unread'=>$unread];
    }
}
