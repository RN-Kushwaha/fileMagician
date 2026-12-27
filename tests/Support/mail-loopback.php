<?php
declare(strict_types=1);

// Loaded exclusively in the isolated transport test. Keep the TLS peer name and
// certificate validation intact, redirecting connections to the fixture ports.
namespace FileMagician\Modules\Mail\Providers;

function dns_get_record(string $host, int $type): array
{
    return $host === 'mail.example.invalid' ? [['ip'=>'93.184.216.34']] : [];
}

function curl_exec(\CurlHandle $handle): string|bool
{
    $url = \curl_getinfo($handle,CURLINFO_EFFECTIVE_URL);
    $port = str_starts_with($url,'imaps:') ? FIXTURE_PORTS['imap'] : FIXTURE_PORTS['web'];
    if (!\curl_setopt_array($handle, [
        CURLOPT_PROXY=>'', CURLOPT_CAINFO=>FIXTURE_CA,
        CURLOPT_CONNECT_TO=>["::127.0.0.1:$port"],
    ])) throw new \RuntimeException('Cannot route the test to loopback.');
    return \curl_exec($handle);
}

namespace PHPMailer\PHPMailer;

function stream_socket_client($address, &$errno, &$error, $timeout, $flags, $context)
{
    if ($address !== 'ssl://93.184.216.34:' . FIXTURE_PORTS['smtp']) throw new \RuntimeException('Unexpected SMTP destination.');
    stream_context_set_option($context,'ssl','cafile',FIXTURE_CA);
    return \stream_socket_client('ssl://127.0.0.1:' . FIXTURE_PORTS['smtp'],$errno,$error,$timeout,$flags,$context);
}
