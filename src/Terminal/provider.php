<?php
declare(strict_types=1);

/**
 * Opt in to one independently authenticated browser terminal. Only the operator
 * can configure this URL. Never put user input or saved browser links in CSP.
 */
use FileMagician\Storage\Config;
if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }

function terminalProvider(): ?array
{
    $url = Config::get('FILEMAGICIAN_TERMINAL_URL');
    if (!$url || strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)) return null;
    // Accept a literal host, optional port and simple path. Exclude userinfo,
    // query strings, fragments, wildcards and CSP/URL delimiter ambiguities.
    if (!preg_match('~\A(https?)://([a-z0-9.-]+)(:[0-9]{1,5})?(/[a-zA-Z0-9._/-]*)?\z~D', $url, $parts)) return null;
    [, $scheme, $host] = $parts;
    $port = $parts[3] ?? '';
    if ($port !== '' && (int) substr($port, 1) < 1) return null;
    $manager = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    // Cookies can be shared across ports. Require a different hostname.
    if (!$manager || rtrim($manager, '.') === $host || str_ends_with($host, '.')) return null;
    $local = ['localhost', '127.0.0.1'];
    // Reject noncanonical numeric hostnames that browsers normalize as IPv4.
    if (preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)$/', $host)
        && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return null;
    if ($scheme === 'http' || in_array($host, $local, true)) {
        if (PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'], ['127.0.0.1', '::1'], true)
            || !in_array($manager, $local, true) || !in_array($host, $local, true)) return null;
    }
    return ['url' => $url, 'origin' => $scheme . '://' . $host . $port];
}

$projectTerminal = FileMagician\Storage\Projects::id() !== null;
$localTerminalPort = !$projectTerminal && defined('FM_LOCAL_TERMINAL_PORT') && !defined('FM_PACKAGED') ? FM_LOCAL_TERMINAL_PORT : null;
$provider = $projectTerminal || $localTerminalPort ? null : terminalProvider();
fileMagicianPolicy($provider['origin'] ?? '', $localTerminalPort, httpsMedia:true);
