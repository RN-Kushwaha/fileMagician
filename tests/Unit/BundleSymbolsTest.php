<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/bundle.php';
require_once __DIR__ . '/../../tools/bundle-symbols.php';

final class BundleSymbolsTest extends TestCase
{
    private function runProgram(string $php): string
    {
        $process = proc_open([PHP_BINARY, '-n'], [['pipe','r'],['pipe','w'],['redirect',1]], $pipes);
        fwrite($pipes[0], '<?php declare(strict_types=1);' . $php);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process), $out);
        return $out;
    }

    public function testLinkedNamesKeepAliasesTypesAndPrivateCallsConsistent(): void
    {
        $blocks = [
            <<<'PHP'
            namespace FileMagician\Fixture\Services {
                use RuntimeException;
                final class Example {
                    private string $longProperty = 'X';
                    private static int $counter = 2;
                    public function __construct(private string $label) {}
                    private static function longHelper(int $number): int {return $number + self::$counter;}
                    private function longMethod(): string {return "{$this->longProperty}" . self::longHelper(number:3);}
                    public function run(): string {
                        $text = $this->label . $this->longMethod();
                        if (!$text) throw new RuntimeException();
                        try {throw new RuntimeException($text);}
                        catch (RuntimeException $error) {return $error->getMessage();}
                    }
                }
            }
            PHP,
            <<<'PHP'
            namespace FileMagician\Fixture\Controllers {
                use FileMagician\Fixture\Services\Example;
                use FileMagician\Fixture\Services\Example as Existing;
                final class A {
                    public function run(Example $value): string {
                        $a = strtolower(strtolower(strtolower(strtolower(strtolower('ABC')))));
                        return $a . $value->run() . (int)($value instanceof Existing) . strlen('ok');
                    }
                }
            }
            PHP,
            <<<'PHP'
            namespace {
                $class = FileMagician\Fixture\Controllers\A::class;
                echo (new $class)->run(new \FileMagician\Fixture\Services\Example(label:'OK'));
                echo ' RuntimeException strtolower longHelper literal';
            }
            PHP,
        ];
        $original = implode('', $blocks);
        $out = BundleSymbols::shorten($blocks);
        self::assertSame($out, BundleSymbols::shorten($blocks));
        self::assertLessThan(strlen($original), strlen($out));
        self::assertStringNotContainsString('FileMagician\Fixture', $out);
        self::assertStringContainsString('use RuntimeException as ', $out);
        self::assertStringContainsString('use function strtolower as ', $out);
        self::assertStringNotContainsString('use function strlen', $out);
        foreach (['longProperty','function longMethod','function longHelper','$counter'] as $name) {
            self::assertStringNotContainsString($name, $out);
        }
        self::assertSame($this->runProgram($original), $this->runProgram($out));
    }

    public function testSingleReferencesAndDefaultVisibilityKeepTheSameBehavior(): void
    {
        $block = <<<'PHP'
            namespace FileMagician\Fixture {
                use DateTimeImmutable;
                use DateTimeZone as Zone;
                final class Demo {
                    public const YEAR = '2025';
                    public function __construct(public string $name) {}
                    public static function date() { return new DateTimeImmutable('2025-01-01', new Zone('UTC')); }
                }
                echo (new Demo('ok'))->name, Demo::date()->format('Y'), Demo::YEAR;
            }
            PHP;
        $out = BundleSymbols::shorten([$block]);
        self::assertStringNotContainsString('use DateTimeImmutable;', $out);
        self::assertStringNotContainsString('public static function', $out);
        self::assertStringContainsString('public string $name', $out);
        self::assertSame('ok20252025', $this->runProgram($out));
    }

    public function testProviderTransportOverridesRetainTheirNamespaceAndFallback(): void
    {
        $fixture = 'namespace FileMagician\Fixture\Providers {function strtolower($text) {return "mock";}}';
        $provider = <<<'PHP'
            namespace FileMagician\Fixture\Providers {
                final class Client {
                    public static function run() {return strtolower(strtolower(strtolower(strtolower(strtolower('ABC')))));}
                }
            }
            PHP;
        $out = BundleSymbols::shorten([$provider, 'namespace {echo FileMagician\Fixture\Providers\Client::run();}']);
        self::assertStringNotContainsString('use function strtolower', $out);
        self::assertSame('mock', $this->runProgram($fixture . $out));
        self::assertSame('abc', $this->runProgram($out));
    }

    public function testReservedNamespacesImportsAndLiteralClassNames(): void
    {
        $blocks = [
            'namespace FM0 {final class External {}}',
            'namespace FileMagician\Fixture\Service {final class Entry {}}',
            'namespace FileMagician\Fixture\Literal {final class Example {}}',
            'namespace FileMagician\Fixture\Other {final class Consumer {}}',
            <<<'PHP'
            namespace {
                use FileMagician\Fixture\Service;
                use function strtoupper as strtolower;
                $class = 'FileMagician\Fixture\Literal\Example';
                echo get_class(new Service\Entry), get_class(new $class);
                echo strtolower(strtolower(strtolower(strtolower(strtolower('abc')))));
                echo (int) (new FileMagician\Fixture\Other\Consumer instanceof FileMagician\Fixture\Other\Consumer);
            }
            PHP
        ];
        $out = BundleSymbols::shorten($blocks);
        self::assertStringContainsString('namespace FM1', $out);
        self::assertSame($this->runProgram(implode('', $blocks)), $this->runProgram($out));
    }

    public function testIndirectAccessAndExternalDeclarationsStayIntact(): void
    {
        $vendor = 'namespace Vendor\Library {final class External {private string $externalField;}}';
        $blocks = [$vendor, <<<'PHP'
            namespace FileMagician\Fixture\Dynamic {
                final class Dynamic {
                    private function viaString(): string {return 'OK';}
                    public function run(string $method): string {return $this->$method();}
                }
                final class Callback {
                    private function callbackName(): string {return 'C';}
                    public function run(): string {return call_user_func([$this,'callbackName']);}
                }
                final class Child extends \Exception {
                    private function hidden(): void {}
                }
                final class ReadByName {private string $field; public function read($key){return $this->$key;}}
                function strtolower($v) {return 'custom';}
            }
            PHP, <<<'PHP'
            namespace FileMagician\Fixture\Dynamic {
                echo (new Dynamic)->run('viaString'), (new Callback)->run();
                echo strtolower(strtolower(strtolower(strtolower(strtolower('TEST')))));
            }
            PHP];
        $out = BundleSymbols::shorten($blocks);
        foreach ([$vendor,'function viaString','function callbackName','function hidden','$field'] as $kept) {
            self::assertStringContainsString($kept, $out);
        }
        self::assertStringNotContainsString('use function strtolower', $out);
        self::assertSame('OKCcustom', $this->runProgram($out));
    }
}
