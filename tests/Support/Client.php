<?php
declare(strict_types=1);

/**
 * Exercise the application over loopback HTTP with an isolated session cookie and CSRF
 * token. Parallel requests allow tests to check conflicting writes.
 */
namespace Tests;

use CurlHandle;
use PHPUnit\Framework\Assert;

final class Client
{
    public string $cookie = '';
    public string $csrf = '';
    public array $headers = [];

    public function __construct(public readonly string $url) {}

    public function request(string $path = '', ?array $form = null, int|array $status = 200): string
    {
        $handle = $this->prepare($path, $form);
        $body = curl_exec($handle);
        Assert::assertNotFalse($body, curl_error($handle));
        Assert::assertContains(curl_getinfo($handle, CURLINFO_RESPONSE_CODE), (array) $status, $path . ' ' . substr($body, 0, 120));
        return $body;
    }

    public function prepare(string $path, ?array $form): CurlHandle
    {
        $this->headers = [];
        $handle = curl_init($this->url . $path);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_PROXY => '',
            CURLOPT_COOKIE => $this->cookie, CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . $this->csrf],
            CURLOPT_HEADERFUNCTION => function ($handle, string $line): int {
                if (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $this->headers[strtolower($key)] = trim($value);
                    if (strtolower($key) === 'set-cookie') $this->cookie = trim(explode(';', $value)[0]);
                }
                return strlen($line);
            },
        ]);
        if ($form !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, $form ?: '');
        return $handle;
    }

    public static function race(CurlHandle ...$handles): array
    {
        $batch = curl_multi_init();
        foreach ($handles as $handle) curl_multi_add_handle($batch, $handle);
        do {
            $result = curl_multi_exec($batch, $running);
            if ($result !== CURLM_OK) Assert::fail(curl_multi_strerror($result));
            if ($running) curl_multi_select($batch, 0.2);
        } while ($running);
        $codes = array_map(fn($h) => curl_getinfo($h, CURLINFO_RESPONSE_CODE), $handles);
        sort($codes);
        return $codes;
    }

    public function login(string $password, string $path = '?route=login'): string
    {
        $this->signIn($password, path:$path);
        Assert::assertSame('./', $this->headers['location']);
        $home = $this->request();
        Assert::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $home, $match));
        $this->csrf = $match[1];
        return $home;
    }

    public function signIn(string $password, array $fields = [], string $path = '?route=login', int $status = 302): string
    {
        $page = $this->request($path, status:$status === 302 ? [200, 302] : 200);
        if (isset($this->headers['location'])) return $page;
        Assert::assertSame(1, preg_match('/name="loginCsrf" value="([a-f0-9]+)"/', $page, $match));
        return $this->request($path, $fields + [
            'signin'=>'y', 'email'=>SiteTest::EMAIL, 'password'=>$password, 'loginCsrf'=>$match[1],
        ], $status);
    }
    public function files(string $operation, array $data, int $status = 200): array
    {
        $url = '?route=files&operation=' . $operation;
        $get = str_starts_with($operation, 'get_');
        $body = $this->request($get ? $url . '&' . http_build_query($data) : $url, $get ? null : $data, $status);
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}
