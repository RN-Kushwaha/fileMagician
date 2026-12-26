<?php
declare(strict_types=1);

/** Run inside the disposable PHP-FPM container prepared by the test command. */
function record(int $type, string $data): string
{
    $padding = (8 - strlen($data) % 8) % 8;
    return pack('CCnnCC', 1, $type, 1, strlen($data), $padding, 0) . $data . str_repeat("\0", $padding);
}
function lengthBytes(int $length): string
{
    return $length < 128 ? chr($length) : pack('N', $length | 0x80000000);
}
function exchange(string $query, array $post = [], string $cookie = ''): array
{
    $body = http_build_query($post);
    $params = [
        'GATEWAY_INTERFACE'=>'CGI/1.1', 'SERVER_PROTOCOL'=>'HTTP/1.1', 'REQUEST_METHOD'=>$post ? 'POST' : 'GET',
        'SCRIPT_FILENAME'=>'/tmp/fm-site/public/index.php', 'SCRIPT_NAME'=>'/index.php',
        'DOCUMENT_ROOT'=>'/tmp/fm-site/public', 'REQUEST_URI'=>'/?' . $query, 'QUERY_STRING'=>$query,
        'REMOTE_ADDR'=>'127.0.0.1', 'SERVER_NAME'=>'localhost', 'SERVER_PORT'=>'443', 'HTTPS'=>'on',
        'CONTENT_TYPE'=>'application/x-www-form-urlencoded', 'CONTENT_LENGTH'=>(string)strlen($body),
        'HTTP_COOKIE'=>$cookie,
    ];
    $encoded = '';
    foreach ($params as $key=>$value) $encoded .= lengthBytes(strlen($key)) . lengthBytes(strlen($value)) . $key . $value;
    $socket = stream_socket_client('tcp://127.0.0.1:19090', $errno, $error, 5);
    if (!$socket) throw new RuntimeException($error);
    fwrite($socket, record(1, pack('nCxxxxx', 1, 0)) . record(4, $encoded) . record(4, '') . record(5, $body) . record(5, ''));
    $output = '';
    while (!feof($socket)) {
        $header = fread($socket, 8);
        if (strlen($header) !== 8) break;
        $fields = unpack('Cversion/Ctype/nrequest/nlength/Cpadding/Creserved', $header);
        $remaining = $fields['length'] + $fields['padding'];
        $data = '';
        while (strlen($data) < $remaining && !feof($socket)) $data .= fread($socket, $remaining - strlen($data));
        if ($fields['type'] === 6) $output .= substr($data, 0, $fields['length']);
        if ($fields['type'] === 7 && trim($data)) throw new RuntimeException($data);
        if ($fields['type'] === 3) break;
    }
    fclose($socket);
    [$headers,$html] = explode("\r\n\r\n", $output, 2);
    return [$headers,$html];
}
function ensure(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
[$headers,$html] = exchange('route=login');
preg_match('/Set-Cookie:\s*([^;]+)/i', $headers, $cookie);
preg_match('/name="loginCsrf" value="([a-f0-9]+)"/', $html, $loginToken);
ensure(isset($cookie[1], $loginToken[1]), 'No sign-in challenge');
[$headers] = exchange('route=login', [
    'signin'=>'y','email'=>'dev@example.test','password'=>'integration-password','loginCsrf'=>$loginToken[1],
], $cookie[1]);
ensure(str_contains($headers, '302'), 'Sign-in failed');
preg_match('/Set-Cookie:\s*([^;]+)/i', $headers, $cookie);
ensure(isset($cookie[1]), 'No session cookie');
[$headers,$html] = exchange('route=server&q=memory_limit', [], $cookie[1]);
ensure(str_contains($html, 'fpm-fcgi') || str_contains($html, 'Value for memory_limit'), 'Settings page unavailable');
preg_match('/name="csrf" value="([a-f0-9]+)"/', $html, $token);
ensure(isset($token[1]), 'No CSRF token');
$post = ['csrf'=>$token[1], 'directive'=>'memory_limit', 'value'=>'192M', 'action'=>'save'];
$invalid = $post;
$invalid['csrf'] = 'invalid';
[$headers] = exchange('route=server&q=memory_limit', $invalid, $cookie[1]);
ensure(str_contains($headers, '403'), 'Invalid CSRF token was accepted');
$invalid = $post;
$invalid['value'] = "192M\nauto_prepend_file = /tmp/evil";
[$headers] = exchange('route=server&q=memory_limit', $invalid, $cookie[1]);
ensure(str_contains($headers, '400'), 'Injected directive was accepted');
ensure(file_get_contents('/tmp/fm-site/public/.user.ini') === "; Existing host setting\nmax_input_time = 60\n", 'Invalid request altered host configuration');
[$headers,$html] = exchange('route=server&q=memory_limit', $post, $cookie[1]);
ensure(str_contains($html, 'Saved. PHP may take'), 'Settings save failed');
ensure(str_contains(file_get_contents('/tmp/fm-site/public/.user.ini'), 'memory_limit = "192M"'), 'Override missing');
ensure(str_contains(file_get_contents('/tmp/fm-site/public/.user.ini'), "max_input_time = 60\n"), 'Host configuration was not preserved');
clearstatcache();
sleep(2);
[$headers,$html] = exchange('route=server&q=memory_limit', [], $cookie[1]);
ensure((bool)preg_match('~<th scope="row">memory_limit</th><td>192M</td>~', $html), 'Effective value did not change');
$post['action'] = 'reset';
[$headers,$html] = exchange('route=server&q=memory_limit', $post, $cookie[1]);
ensure(str_contains($html, 'Saved. PHP may take'), 'Override removal failed');
sleep(2);
[$headers,$html] = exchange('route=server&q=memory_limit', [], $cookie[1]);
ensure(!preg_match('~<th scope="row">memory_limit</th><td>192M</td>~', $html), 'Effective override was not removed');
ensure(str_contains(file_get_contents('/tmp/fm-site/public/.user.ini'), "max_input_time = 60\n"), 'Host setting was lost on removal');
echo "FastCGI sign-in, save, effective value and reset passed.\n";
