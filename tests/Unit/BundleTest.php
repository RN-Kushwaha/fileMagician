<?php
declare(strict_types=1);

/** Exercise dependency discovery without registering or executing fixture classes. */
use Composer\Autoload\ClassLoader;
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

    public function testEntryPointsLinkOnlyTheirOwnDependencies(): void
    {
        $bundle = new Bundle();
        $app = $bundle->compile();
        $managerInputs = $bundle->inputs();
        $receiver = $bundle->receiver();
        foreach (['Receiver/index', 'Receiver/Worker', 'Controllers/SubmissionController',
            'Services/FieldValidator', 'Services/SubmissionService'] as $module) {
            $path = 'src/Modules/Forms/' . $module . '.php';
            self::assertContains($path, $bundle->inputs());
            self::assertNotContains($path, $managerInputs);
        }
        self::assertSame($receiver,$bundle->receiver());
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
