<?php
declare(strict_types=1);

use Tests\SiteTest;

final class UpdateEndpointTest extends SiteTest
{
    public function testOnlySignedInPostsWithCsrfCanCheckAndRecentFailuresPreserveResults(): void
    {
        $site = $this->server();
        $url = '?route=updates';
        $site->request($url, null, 405);
        $site->request($url, [], 302);
        $site->login($this->password);
        $token = $site->csrf;
        $site->csrf = 'invalid';
        $site->request($url, [], 403);
        $site->csrf = $token;
        $file = $this->env['FM_STATE'] . '/update-check.json';
        self::assertFileDoesNotExist($file);

        $now = time();
        $cache = ['tag'=>'v0.1.10', 'checkedAt'=>$now - 86400, 'attemptedAt'=>$now];
        file_put_contents($file, json_encode($cache));
        $result = json_decode($site->request($url, []), true, flags:JSON_THROW_ON_ERROR);
        self::assertTrue($result['failed']);
        self::assertTrue($result['cached']);
        self::assertFalse($result['hasZip']);
        self::assertFalse($result['due']);
        self::assertSame($cache['tag'], $result['tag']);
        self::assertSame($cache['checkedAt'], $result['checkedAt']);
        self::assertSame($cache, json_decode(file_get_contents($file), true));
    }
}
