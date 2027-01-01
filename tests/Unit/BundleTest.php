<?php
declare(strict_types=1);

/** Exercise dependency discovery without registering or executing fixture classes. */
use Composer\Autoload\ClassLoader;
use FileMagician\Core\Http\Markup;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/bundle.php';
require_once __DIR__ . '/../../tools/bundle-classes.php';

final class BundleTest extends TestCase
{
    private string $root;
    private ClassLoader $loader;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/fm-bundle-' . bin2hex(random_bytes(8));
        mkdir($this->root,0700);
        $this->loader = new ClassLoader();
        $this->loader->addPsr4('Fixture\\',$this->root);
    }

    protected function tearDown(): void
    {
        foreach (new FilesystemIterator($this->root) as $file) unlink($file->getPathname());
        rmdir($this->root);
    }

    public function testDiscoversTransitiveTypesAndOrdersDeclarations(): void
    {
        $files = [
            'ChildClass'=>'class ChildClass extends ParentClass implements Contract { use Helper; public function value(): ?Result { return null; } }',
            'ParentClass'=>'class ParentClass { public function child(): ChildClass { return new ChildClass(); } }',
            'Contract'=>'interface Contract { public function value(): ?Result; }',
            'Helper'=>'trait Helper {}',
            'Result'=>'class Result {}',
            'Unused'=>'class Unused {}',
        ];
        foreach ($files as $name=>$body) file_put_contents("$this->root/$name.php","<?php namespace Fixture; $body");
        $entry = <<<'CODE'
            <?php
            use Fixture\ChildClass as Alias;
            use Fixture\Unused;
            new Alias();
            new \Fixture\ChildClass();
            echo 'new Fixture\Unused()';
            CODE;
        $graph = new BundleClasses($this->loader,[$this->root]);
        $paths = $graph->files($entry);
        self::assertSame($paths,$graph->files($entry));
        $names = array_map('basename',$paths);
        self::assertEqualsCanonicalizing(['ParentClass.php','Contract.php','Helper.php','ChildClass.php','Result.php'],$names);
        foreach (['ParentClass.php','Contract.php','Helper.php'] as $parent) {
            self::assertLessThan(array_search('ChildClass.php',$names,true),array_search($parent,$names,true));
        }
        self::assertFalse(class_exists('Fixture\ChildClass',false));
    }

    public function testMissingClassFailsAtBuildTime(): void
    {
        $this->expectExceptionMessage('Composer cannot resolve Fixture\Missing');
        (new BundleClasses($this->loader,[$this->root]))->files('<?php new \Fixture\Missing();');
    }

    public function testClassMapCannotEscapeApprovedRoot(): void
    {
        $this->loader->addClassMap(['Fixture\External'=>__FILE__]);
        $this->expectExceptionMessage('Class outside production source roots');
        (new BundleClasses($this->loader,[$this->root]))->files('<?php new \Fixture\External();');
    }

    public function testAllProductionRootsRequireComposerMappings(): void
    {
        $this->expectExceptionMessage('Missing production PSR-4 mapping');
        new BundleClasses($this->loader, [$this->root, __DIR__]);
    }

    public function testOptionalProbeCannotPullInADevelopmentPackage(): void
    {
        $this->loader->addClassMap(['Dev\Logger' => __FILE__]);
        $graph = new BundleClasses($this->loader, [$this->root]);
        $probe = '<?php $logger instanceof \Dev\Logger;';
        self::assertSame([], $graph->files($probe));
        $this->expectExceptionMessage('Class outside production source roots');
        $graph->files($probe . ' new \Dev\Logger();');
    }

    public function testRejectsIncorrectDeclarations(): void
    {
        file_put_contents("$this->root/Example.php", '<?php namespace Fixture; class Wrong {}');
        $this->expectExceptionMessage('Expected one declaration for Fixture\Example');
        (new BundleClasses($this->loader, [$this->root]))->files('<?php new \Fixture\Example();');
    }

    public function testCircularInheritanceFailsAtBuildTime(): void
    {
        file_put_contents("$this->root/A.php", '<?php namespace Fixture; class A extends B {}');
        file_put_contents("$this->root/B.php", '<?php namespace Fixture; class B extends A {}');
        $this->expectExceptionMessage('Circular declaration dependency');
        (new BundleClasses($this->loader, [$this->root]))->files('<?php new \Fixture\A();');
    }

    public function testPhpCompactionPreservesTokenBoundariesAndOutput(): void
    {
        $source = <<<'PHP'
            <?php declare(strict_types=1);
            namespace {
                $value = 2;
                $a = $value + ++$value - --$value;
                $b = 1 . 2 . '3' . 4.5;
                $s = "  spaces  $value  ";
                $raw = <<<'RAW'
                    Keep    this
                    RAW;
                echo __LINE__, $raw, $s;
                ?> <pre>  Preserve    markup </pre> <?= $value ?> <?php
            }
            PHP;
        $result = BundlePhp::compact($source);
        self::assertLessThan(strlen($source),strlen($result));
        self::assertSame($result,BundlePhp::compact($result));
        $tokens = static function (string $php): array {
            $result = [];
            foreach (PhpToken::tokenize($php,TOKEN_PARSE) as $token) {
                if ($token->id !== T_WHITESPACE) $result[] = [$token->id,$token->text,$token->line];
            }
            return $result;
        };
        self::assertSame($tokens($source),$tokens($result));
    }

    public function testOnlyExplicitStandaloneDevelopmentGuardsArePruned(): void
    {
        $source = <<<'PHP'
            <?php
            $literal = "if (!\defined('FM_PACKAGED')) { keep(); }";
            if (!\defined('FM_PACKAGED')) { if ($x) { development(); } }
            if (!\defined('FM_PACKAGED')) { first(); } else { second(); }
            if (!\defined('FM_PACKAGED') || $condition) { conditional(); }
            if (!defined('FM_PACKAGED')) { namespacedCall(); }
            if (!defined('FM_PUBLIC')) { http_response_code(404); exit; }
            if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) { header_remove('X-Powered-By'); http_response_code(404); exit; }
            if (!defined('FM_PUBLIC') || !$allowed) { forbidden(); }
            if (!defined('FM_PUBLIC')) { fallback(); } else { configured(); }
            PHP;
        $result = BundlePhp::withoutDevelopmentBlocks($source);
        self::assertStringNotContainsString('development();',$result);
        self::assertStringNotContainsString('http_response_code(404)', $result);
        foreach (['keep','first','second','conditional','namespacedCall','forbidden','fallback','configured'] as $call) {
            self::assertStringContainsString($call . '();',$result);
        }
    }

    public function testOnlyOrdinaryLocalVariablesAreShortened(): void
    {
        $source = <<<'PHP'
            <?php
            $globalValue = 'untouched';
            final class LocalFixture {
                public static $longValue = 3;
                public function sum(int $argument, int $a): string {
                    $longValue = $argument + $a + self::$longValue;
                    $b = 2;
                    return "$longValue:$b:" . $this->other(longValue: $longValue);
                }
                private function other(int $longValue): int { return $longValue; }
            }
            echo (new LocalFixture())->sum(a: 4, argument: 5);
            PHP;
        $result = BundleLocals::shorten($source);
        self::assertLessThan(strlen($source),strlen($result));
        self::assertSame($result,BundleLocals::shorten($result));
        foreach (['$globalValue','int $argument','self::$longValue','int $longValue','longValue:'] as $part) {
            self::assertStringContainsString($part,$result);
        }
        $file = $this->root . '/fixture.php';
        file_put_contents($file,$result);
        ob_start();
        try {
            require $file;
            self::assertSame('12:2:12',ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testNamesVisibleAtRuntimeArePreserved(): void
    {
        $php = <<<'PHP'
            <?php
            function one() { $secretValue = 1; return compact('secretValue'); }
            function two($name) { $longVariable = 1; return $$name; }
            function three() { global $longName; return $longName; }
            function four() { $outerValue = 1; return fn() => $outerValue; }
            function five() { $outerValue = 1; return function () use ($outerValue) { return $outerValue; }; }
            function six() { $localValue = 1; return get_defined_vars(); }
            function seven($data) { extract($data); return $longName; }
            function eight($func) { $privateValue = 1; return $func('privateValue'); }
            PHP;
        self::assertSame($php,BundleLocals::shorten($php));
    }

    public function testShorteningKeepsCapturedNamesAndLiteralCompactKeys(): void
    {
        $source = <<<'PHP'
            <?php
            function bundledClosureFixture($factor) {
                $longIntermediate = 2;
                $captured = $longIntermediate * $factor;
                $callback = function ($a) use (&$captured) {
                    $longCalculation = $a + $captured;
                    $captured++;
                    $answer = $longCalculation * 2;
                    return compact('answer', 'a');
                };
                $values = array_map($callback, [1, 2]);
                return [compact('values'), (fn() => $captured)()];
            }
            return bundledClosureFixture(factor: 3);
            PHP;
        $result = BundleLocals::shorten($source);
        foreach (['longIntermediate','longCalculation'] as $name) self::assertStringNotContainsString($name, $result);
        self::assertSame($result, BundleLocals::shorten($result));
        file_put_contents($this->root . '/fixture.php', $result);
        self::assertSame([['values'=>[['answer'=>14,'a'=>1],['answer'=>18,'a'=>2]]],8], require $this->root . '/fixture.php');

        foreach (['compact($key)', 'compact(["longValue"])', 'compact(...$keys)', 'get_defined_vars()'] as $call) {
            $unsafe = '<?php function fixture() { $longValue = 1; return ' . $call . '; }';
            self::assertSame($unsafe, BundleLocals::shorten($unsafe));
        }
    }

    public function testLargeStaticMarkupRoundTripsWithoutExecutingItsContent(): void
    {
        $html = str_repeat('<div title="é">Hello $name &amp; goodbye.</div>',100);
        $compiled = bundleTemplateFragment($html);
        self::assertLessThan(strlen($html),strlen($compiled));
        self::assertSame('<p>tiny</p>',bundleTemplateFragment('<p>tiny</p>'));
        $file = $this->root . '/view.php';
        file_put_contents($file,$compiled);
        ob_start();
        try {
            require $file;
            self::assertSame($html,ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public function testStaticMarkupLimitsAndFallbackDecoder(): void
    {
        $large = str_repeat('x',Markup::LIMIT + 1);
        self::assertSame($large,bundleTemplateFragment($large));
        $schema = str_repeat('a',512) . '__FORM_SCHEMA__';
        self::assertSame($schema,bundleTemplateFragment($schema));

        // Exercise the complete byte alphabet, overlapping runs and large distances.
        $plain = str_repeat(implode('',array_map(chr(...),range(0,255))),4);
        $plain .= str_repeat('z',20000) . $plain;
        $deflated = deflate_add(deflate_init(ZLIB_ENCODING_RAW,['strategy'=>ZLIB_FIXED]),$plain,ZLIB_FINISH);
        self::assertSame($plain,Markup::inflateFixed($deflated,strlen($plain)));
        foreach (['',"\x00",substr($deflated,0,-1)] as $invalid) {
            try {
                Markup::inflateFixed($invalid,strlen($plain));
                self::fail('Expected invalid or truncated template data to be rejected');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('template',$exception->getMessage());
            }
        }
        $this->expectException(RuntimeException::class);
        Markup::inflateFixed($deflated,100);
    }

    public function testMissingAssetInventoryReportsTheRequiredBuildStep(): void
    {
        $cwd = getcwd();
        chdir($this->root);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Run the frontend build first.');
            BundleAssets::paths();
        } finally {
            chdir($cwd);
        }
    }

    public function testOnlyLiteralAssetCallsAreLinked(): void
    {
        $paths = ['assets/js/demo.js'=>'assets/js/fm-demo.1234567890abcdef.js'];
        $template = <<<'PHP'
        assetUrl('ignored.js') <?= h(assetUrl('assets/js/demo.js')) ?> <?php echo "assetUrl('ignored.js')"; ?>
        PHP;
        self::assertSame(str_replace("assetUrl('assets/js/demo.js')", "(appBase().'assets/js/fm-demo.1234567890abcdef.js')", $template),
            BundlePhp::resolveAssets($template, $paths));
        foreach (["assetUrl('missing.js')", 'assetUrl($dynamic)', "assetUrl('assets/js/demo.js' . 'extra')"] as $call) {
            try {
                BundlePhp::resolveAssets("<?php $call;", $paths);
                self::fail('Unresolved asset was accepted');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('asset', $error->getMessage());
            }
        }
    }

    public function testEntryPointsLinkOnlyTheirOwnDependencies(): void
    {
        $bundle = new Bundle();
        $app = $bundle->compile();
        $managerInputs = $bundle->inputs();
        self::assertContains('src/Core/Http/Markup.php',$managerInputs);
        self::assertMatchesRegularExpression('~use FM\d+\\\\Markup as ([A-Z]);.*?\b\1::decode\(~s', $app);
        self::assertNotContains('src/Modules/Assistant/Services/LocalTasks.php',$managerInputs);
        self::assertNotContains('src/Shared/Views/notFound.php',$managerInputs);
        self::assertStringNotContainsString('LocalTasks',$app);
        self::assertStringNotContainsString('FM_DEV_TASKS',$app);
        self::assertStringNotContainsString('id="aiTasks"',$app);
        self::assertStringNotContainsString('notFoundBack',$app);
        $receiver = $bundle->receiver();
        foreach (['Receiver/index', 'Receiver/Worker', 'Controllers/SubmissionController',
            'Services/FieldValidator', 'Services/SubmissionService'] as $module) {
            $path = 'src/Modules/Forms/' . $module . '.php';
            self::assertContains($path, $bundle->inputs());
            self::assertNotContains($path, $managerInputs);
        }
        self::assertSame($receiver,$bundle->receiver());
        self::assertNotContains('src/Core/Http/Markup.php',$bundle->inputs());
        self::assertSame(1,substr_count($receiver,'__FORM_SCHEMA__'));
        self::assertStringContainsString('class ProviderEvents',$receiver);
        self::assertStringNotContainsString('class ProviderEvents',$app);
        self::assertStringContainsString('class TemplateStore',$app);
        self::assertStringNotContainsString('class TemplateStore',$receiver);
        self::assertStringNotContainsString('class MySqlBrowser',$receiver);
        foreach (['InboxController','AudienceController','CampaignController','MailboxController','ThreadController',
            'MailController','TemplateController','MediaLibrary','MediaFile','FileStream'] as $class) {
            self::assertSame(1, substr_count($app, 'class ' . $class));
            self::assertStringNotContainsString('class ' . $class, $receiver);
        }
        self::assertContains('src/Modules/Mail/Providers/Transport.php',$bundle->inputs());
        self::assertNotContains('src/Modules/Mail/Repositories/TemplateStore.php',$bundle->inputs());
        foreach ([$app,$receiver] as $php) {
            self::assertSame($php,BundlePhp::compact($php));
            self::assertStringContainsString('namespace PHPMailer\PHPMailer{', $php);
            self::assertStringContainsString('namespace FileMagician\Modules\Mail\Providers{', $php);
            self::assertStringNotContainsString('namespace FileMagician\Modules\Forms\\', $php);
            self::assertMatchesRegularExpression('~use RuntimeException as [A-Z];~', $php);
            self::assertMatchesRegularExpression('~use function \w+ as [A-Z];~', $php);
            self::assertSame(1,substr_count($php,'class FormStorage'));
            self::assertSame(1,substr_count($php,'class SmtpAttempt'));
            self::assertSame(1,substr_count($php,'class SMTP '));
            self::assertLessThan(strpos($php,'class SmtpAttempt'),strpos($php,'class SMTP '));
            foreach (['autoload.php','vendor/php','spl_autoload_register','PhpParser',realpath(__DIR__ . '/../..')] as $text) {
                self::assertStringNotContainsString($text,$php);
            }
            $ids = array_column(PhpToken::tokenize($php,TOKEN_PARSE),'id');
            foreach ([T_REQUIRE,T_REQUIRE_ONCE,T_INCLUDE,T_INCLUDE_ONCE,T_EVAL] as $token) {
                self::assertNotContains($token,$ids);
            }
        }
    }
}
