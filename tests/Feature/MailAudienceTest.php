<?php
declare(strict_types=1);

use Tests\SiteTest;

final class MailAudienceTest extends SiteTest
{
    private const URL = '?route=formInbox&view=audience&folder=scratch';
    private const IMPORT = ['action'=>'import', 'list'=>'news', 'csv'=>'reader@example.test'];

    public function testSubscriberWritesRequireTheSessionToken(): void
    {
        $site = $this->server(['FM_FORM_ROOT'=>$this->workspace]);
        $site->login($this->password);
        $token = $site->csrf;
        foreach (['', 'wrong'] as $invalid) {
            $site->csrf = $invalid;
            $site->request(self::URL, self::IMPORT, 403);
            self::assertSame(0, json_decode($site->request(self::URL), true)['total']);
        }
        $site->csrf = $token;
        $record = json_decode($site->request(self::URL, self::IMPORT), true)['records'][0];
        $update = ['id'=>$record['id'], 'status'=>'blocked', 'tags'=>'archived'];
        $site->csrf = '';
        $site->request(self::URL, $update, 403);
        self::assertSame([$record], json_decode($site->request(self::URL), true)['records']);
        $site->csrf = $token;
        $site->request(self::URL, ['action'=>'unknown'] + $update, 400);
        self::assertSame([$record], json_decode($site->request(self::URL), true)['records']);
        $site->request(self::URL, $update);
        $export = json_decode($site->request(self::URL . '&export=1&status=blocked&q=archived'), true);
        self::assertSame(['reader@example.test'], array_column($export['records'], 'email'));
        self::assertSame(['email','list','status','tags','consent'], array_keys($export['records'][0]));
    }

    public function testReadOnlyProjectCannotImportEvenWithAValidToken(): void
    {
        $site = $this->server([
            'FM_FORM_ROOT'=>$this->workspace,
            'FM_PROJECTS'=>json_encode(['Locked'=>['root'=>$this->workspace . '/scratch', 'mode'=>'readonly']], JSON_THROW_ON_ERROR),
        ]);
        $site->signIn($this->password);
        $home = $site->request('?project=locked');
        self::assertSame(1, preg_match('/name="csrf-token" content="([a-f0-9]+)"/', $home, $match));
        $site->csrf = $match[1];
        $url = '?route=formInbox&view=audience&project=locked';
        self::assertFalse(json_decode($site->request($url), true)['writable']);
        self::assertStringContainsString('read-only', $site->request($url, self::IMPORT, 403));
        self::assertSame(0, json_decode($site->request($url), true)['total']);
    }

    public function testInvalidFiltersAreRejectedBeforeAnyImport(): void
    {
        $site = $this->server(['FM_FORM_ROOT'=>$this->workspace]);
        $site->login($this->password);
        foreach (['list=' . str_repeat('a', 41), 'q[]=x', 'status=invalid', 'page[]=1', 'export=1', 'sort[]=email', 'sort=consent', 'direction=invalid'] as $filter) {
            $site->request(self::URL . '&' . $filter, self::IMPORT, 400);
            self::assertSame(0, json_decode($site->request(self::URL), true)['total'], $filter);
        }
        $site->request(self::URL, ['csv'=>str_repeat("reader@example.test\n", 501)] + self::IMPORT, 400);
        self::assertSame(0, json_decode($site->request(self::URL), true)['total']);
    }

    public function testFilteredPagesCoverExactlyTheMatchingSubscribers(): void
    {
        $site = $this->server(['FM_FORM_ROOT'=>$this->workspace]);
        $site->login($this->password);
        $site->request(self::URL, ['list'=>'other'] + self::IMPORT);
        $emails = array_map(static fn($i) => "reader$i@example.test", range(1, 26));
        $csv = "\xEF\xBB\xBFEmail,Name\r\n" . implode("\r\n", $emails) . ",\"First\nLast\"";
        $url = self::URL . '&list=news&status=pending&q=reader';
        $first = json_decode($site->request($url, ['csv'=>$csv] + self::IMPORT), true);
        self::assertSame(26, $first['total']);
        self::assertStringContainsString('Skipped 0.', $first['notice']);
        self::assertCount(25, $first['records']);
        $last = json_decode($site->request($url . '&page=999'), true);
        self::assertSame(2, $last['page']);
        self::assertCount(1, $last['records']);
        self::assertEqualsCanonicalizing($emails, array_column([...$first['records'], ...$last['records']], 'email'));

        foreach (['asc'=>$emails, 'desc'=>array_reverse($emails)] as $direction => $expected) {
            $ordered = $url . '&sort=email&direction=' . $direction;
            $first = json_decode($site->request($ordered), true);
            $last = json_decode($site->request($ordered . '&page=2'), true);
            self::assertSame($expected, array_column([...$first['records'], ...$last['records']], 'email'));
            self::assertSame($expected, array_column(json_decode($site->request($ordered . '&export=1'), true)['records'], 'email'));
        }
    }
}
