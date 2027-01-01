<?php
declare(strict_types=1);

use FileMagician\Core\Routing\ModuleFiles;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/bundle.php';

final class ModuleStructureTest extends TestCase
{
    public function testModulesSeparateAssetsViewsAndAutoloadableClasses(): void
    {
        $root = realpath(__DIR__ . '/../../src');
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/Modules'));
        foreach ($files as $file) {
            if (!$file->isFile()) continue;
            $path = substr($file->getPathname(), strlen($root) + 1);
            $parts = explode('/', $path);
            if ($path === 'Modules/Forms/Receiver/index.php') continue; // Standalone entry script.
            if (in_array($file->getExtension(), ['js','ts','mjs'], true)) {
                self::assertSame('Scripts', $parts[2], $path);
            } elseif ($file->getExtension() === 'scss') {
                self::assertSame('Styles', $parts[2], $path);
                $entry = "$root/Modules/{$parts[1]}/Styles/index.scss";
                self::assertFileExists($entry);
                if ($file->getPathname() !== $entry) {
                    self::assertMatchesRegularExpression('/^_[a-zA-Z][\w-]*\.scss$/D', $file->getFilename(), $path);
                }
            } elseif ($file->getExtension() === 'php' && !in_array($parts[2], ['Views', 'routes.php'], true)) {
                self::assertGreaterThan(3, count($parts), $path);
                $class = 'FileMagician\\' . str_replace('/', '\\', substr($path, 0, -4));
                self::assertSame($file->getRealPath(), (new ReflectionClass($class))->getFileName(), $path);
            }
        }
    }

    #[RunInSeparateProcess]
    public function testRouteControllersAndProjectAccess(): void
    {
        define('FM_PUBLIC', __DIR__);
        require __DIR__ . '/../../src/Core/Routing/urls.php';
        $routes = moduleRoutes();
        self::assertSame(['GET', 'POST'], $routes['session']['methods']);
        self::assertSame(['POST'], $routes['logout']['methods']);
        self::assertSame(count($routes), count(array_unique(array_column($routes, 'path'))));
        $files = ModuleFiles::routes();
        foreach ($routes as $name=>$route) {
            self::assertIsCallable([$route['controller'], 'dispatch'], $name);
            $reflection = new ReflectionMethod($route['controller'], 'dispatch');
            self::assertSame(0, $reflection->getNumberOfRequiredParameters(), $name);
            self::assertContains(dirname($reflection->getFileName(), 2) . '/routes.php', $files);
        }
        $access = static fn(string $flag) => array_keys(array_filter($routes, static fn($route) => $route[$flag]));
        self::assertEqualsCanonicalizing(['files','uploads','source','activity','server','databaseApi','formInbox','releaseApi','assistant'],
            $access('writesProject'));
        self::assertEqualsCanonicalizing(['manager','image','server','database','mail','releases'], $access('redirectToProjects'));
        self::assertEqualsCanonicalizing(['login','logout','session','updates','projects','builderMedia','builder','builderDraft','notes'],
            array_values(array_diff(array_keys($routes), $access('requiresProject'))));
    }

    public function testStandaloneBuildIncludesDiscoveredRoutesComponentsAndControllerViews(): void
    {
        $bundle = new Bundle();
        $program = $bundle->compile();
        $inputs = $bundle->inputs();
        $sources = [...ModuleFiles::routes(), ...ModuleFiles::components(),
            ...glob(getcwd() . '/src/Modules/*/Views/*.php')];
        foreach ($sources as $path) self::assertContains(substr($path, strlen(getcwd()) + 1), $inputs);
        self::assertStringNotContainsString('ModuleFiles::', $program);

        // Each controller belongs exclusively to the manager or the exported site.
        $bundle->receiver();
        $receiver = $bundle->inputs();
        foreach (glob('src/Modules/*/Controllers/*.php') as $path) {
            $submission = $path === 'src/Modules/Forms/Controllers/SubmissionController.php';
            self::assertSame(!$submission, in_array($path, $inputs, true), $path);
            self::assertSame($submission, in_array($path, $receiver, true), $path);
        }
    }
}
