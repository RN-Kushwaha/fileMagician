<?php
declare(strict_types=1);

use FileMagician\Modules\Mail\Services\EmailTemplate;
use FileMagician\Modules\Mail\Services\TemplateStarters;
use PHPUnit\Framework\TestCase;
use Playwright\Configuration\PlaywrightConfig;
use Playwright\PlaywrightFactory;

final class EmailTemplateLayoutTest extends TestCase
{
    public function testStartersFitPhoneAndDesktopWithLongPersonalizedContent(): void
    {
        $fields = TemplateStarters::examples() + [
            'site.name'=>'Studio North', 'name'=>'Alex Morgan', 'submission.answers'=>'Message: Hello',
            'submission.id'=>'REF-801', 'email'=>'alex@example.invalid', 'form.name'=>'Contact form',
            'verification_url'=>'https://example.invalid/verify', 'unsubscribe_url'=>'https://example.invalid/leave',
        ];
        $driver = PlaywrightFactory::create(new PlaywrightConfig(timeoutMs:10000));
        try {
            $page = $driver->chromium()->launch()->newPage();
            foreach (TemplateStarters::gallery($fields) as $starter) {
                $template = $starter['template'];
                $long = str_repeat('ABC123',30);
                $message = EmailTemplate::render($template, array_replace($fields, [
                    'name'=>$long, 'site.name'=>$long, 'email'=>$long, 'event'=>$long,
                    'balance'=>$long, 'submission.answers'=>$long, 'product'=>$long,
                ]));
                $page->setContent($message['html']);
                foreach ([320,375,520,521,768] as $width) {
                    $page->setViewportSize($width,850);
                    $label = $template['name'] . ' at ' . $width;
                    self::assertTrue($page->evaluate(<<<'JS'
                        () => document.documentElement.scrollWidth <= innerWidth
                            && [...document.querySelectorAll('td,h1,p,a')].every(el => el.scrollWidth <= el.clientWidth + 1)
                            && [...document.querySelectorAll('.cta')].every(el => el.getBoundingClientRect().height >= 44)
                        JS), $label);
                    $pair = $page->evaluate(<<<'JS'
                        () => {
                            const [a,b] = document.querySelectorAll('.stack');
                            if (!b) return null;
                            return a.getBoundingClientRect().bottom <= b.getBoundingClientRect().top;
                        }
                        JS);
                    if ($pair !== null) self::assertSame($width <= 520, $pair, $label);
                }
            }
        } finally {
            $driver->close();
        }
    }
}
