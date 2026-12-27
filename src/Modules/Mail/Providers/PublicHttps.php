<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Providers;

final class PublicHttps
{
    public static function valid(string $url): bool
    {
        return strlen($url) <= 1500 && filter_var($url,FILTER_VALIDATE_URL)
            && preg_match('~^https://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}(?:/[^#\\\\\s]*)?$~iD', $url) === 1;
    }

    public static function open(string $url): ?\CurlHandle
    {
        if (!self::valid($url) || !function_exists('curl_init') || !defined('FILTER_FLAG_GLOBAL_RANGE')) return null;
        $host = parse_url($url,PHP_URL_HOST);
        // Resolve once and pin the IP. No redirects, alternate ports or environment proxies.
        $ip = '';
        foreach (@dns_get_record($host, DNS_A) ?: [] as $record) {
            $candidate = $record['ip'] ?? '';
            if (filter_var($candidate,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                $ip = $candidate;
                break;
            }
        }
        if (!$ip) return null;
        $curl = curl_init($url);
        if (!$curl || !curl_setopt_array($curl, [
            CURLOPT_PROXY=>'', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_RESOLVE=>["$host:443:$ip"],
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>6,
        ])) return null;
        return $curl;
    }
}
