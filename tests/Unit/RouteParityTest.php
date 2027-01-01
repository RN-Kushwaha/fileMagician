<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class RouteParityTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testPhpAndBrowserGenerateEquivalentRoutes(): void
    {
        define('FM_PUBLIC', __DIR__);
        require __DIR__ . '/../../src/Core/Routing/urls.php';
        $config = routeConfig();
        self::assertSame('/projects/releases', buildRouteUrl('releases', [], $config, '/', true));
        self::assertSame('/projects/releases/site-1', buildRouteUrl('releases', ['project'=>'site-1'], $config, '/', true));
        $template = ['view'=>'templates', 'template'=>str_repeat('b', 32)];
        self::assertSame('/mail/templates/edit/' . $template['template'], buildRouteUrl('mail', $template, $config, '/', true));
        self::assertSame('/?route=mail&view=templates&template=' . $template['template'], buildRouteUrl('mail', $template, $config, '/', false));
        $cases = [
            ['releases', ['project'=>'site-1', 'workspace'=>str_repeat('a', 32)]],
            ['releases', ['project'=>'../site']],
            ['releases', ['workspace'=>str_repeat('c', 32)]],
            ['builder', ['scope'=>'account', 'site'=>str_repeat('a',32), 'page'=>'about-us']],
            ['builder', ['page'=>'../private']],
            ['database', ['db'=>'site_db','table'=>'R&D #1','id'=>'23','action'=>'edit']],
            ['database', ['db'=>'café','view'=>'schema','entity'=>'100%']],
            ['database', ['db'=>'demo','view'=>'query','query'=>'2','action'=>'edit-connection']],
            ['database', ['db'=>'..','table'=>'a/b','id'=>'["a","b"]']],
            ['database', ['db'=>'demo','table'=>'a\b']],
            ['mail', ['view'=>'history','submission'=>'1234567890-' . str_repeat('b',24)]],
            ['manager', ['panel'=>'bookmarks']], ['manager', ['settings'=>'backup']],
            ['mail', ['view'=>'connections', 'folder'=>'web site']],
            ['mail', $template + ['folder'=>'web site', 'preview'=>'mobile']],
            ['mail', ['view'=>'templates', 'template'=>'starter-form-notification']],
            ['mail', ['view'=>'templates', 'template'=>'new']],
            ['mail', ['view'=>'templates', 'template'=>'../private']],
            ['projects', ['view'=>'new']], ['projects', ['edit'=>'site-1', 'from'=>'home']],
            ['manager', []], ['manager', ['open'=>'scratch/a #%.js']],
            ['manager', ['review'=>'scratch/a #%.js', 'line'=>'12']],
            ['image', ['image'=>'scratch/a #%.png']],
            ['image', ['image'=>'new']], ['imageNew', []],
            ['image', ['image'=>'scratch/.git/icon.png']], ['image', ['image'=>'scratch/.GiTkEeP']],
            ['image', ['image'=>'scratch/' . str_repeat('é', 128) . '.png']],
            ['image', ['image'=>'scratch/' . str_repeat('é', 100) . '.png']],
            ['image', ['image'=>"scratch/a\u{0085}.png"]], ['image', ['image'=>'scratch/../a.png']],
            ['files', ['operation'=>'get_node', 'id'=>'#']],
            ['files', ['operation'=>'get_node', 'id'=>'/']],
            ['files', ['operation'=>'get_content', 'id'=>'scratch/a #%.js']],
            ['files', ['operation'=>'save_content']],
            ['databaseApi', []], ['server', ['view'=>'history', 'q'=>'a & b']],
            ['login', ['back'=>'/manager%20space/image/a.png']],
            ['recover', ['back'=>'/manager%20space/']], ['projects', []],
        ];
        foreach (array_keys($config['paths']) as $route) $cases[] = [$route, []];
        $scenarios = [];
        foreach (['/', '/manager%20space/'] as $base) {
            foreach ([false, true] as $clean) {
                foreach ([null, 'p-' . str_repeat('a', 32)] as $project) {
                    $scenarios[] = ['config'=>array_replace($config, ['project'=>$project]), 'base'=>$base, 'clean'=>$clean, 'cases'=>$cases];
                    $stage = array_replace($config, ['project'=>$project,'stage'=>str_repeat('b',32),
                        'stageRoutes'=>FileMagician\Core\Storage\StageLocation::ROUTES]);
                    $scenarios[] = ['config'=>$stage, 'base'=>$base, 'clean'=>$clean, 'cases'=>$cases];
                }
            }
        }
        $process = proc_open(['node', __DIR__ . '/../Support/route-parity.mjs'], [0=>['pipe', 'r'], 1=>['pipe', 'w'], 2=>['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($scenarios, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]); fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        $browser = json_decode($output, true, flags:JSON_THROW_ON_ERROR);
        foreach ($scenarios as $i => $scenario) {
            foreach ($cases as $j => [$route, $params]) {
                $php = buildRouteUrl($route, $params, $scenario['config'], $scenario['base'], $scenario['clean']);
                if ($scenario['clean'] && in_array($route, [...$config['scopedPages'], 'projects', 'releases'], true)) {
                    $relative = substr(parse_url($php, PHP_URL_PATH), strlen($scenario['base']));
                    $page = pagePath($relative, $scenario['config']);
                    self::assertSame($route, $page['route'] ?? null, $php);
                    parse_str((string)parse_url($php, PHP_URL_QUERY), $query);
                    $restored = $page + $query;
                    foreach ($params as $key=>$value) self::assertSame($value, $restored[$key] ?? null, $php);
                }
                $normalise = static function (string $url) use ($route, $params, $scenario): array {
                    $parts = parse_url($url);
                    parse_str($parts['query'] ?? '', $query);
                    ksort($query);
                    // The browser probes whether the host accepts encoded review separators.
                    $path = $scenario['clean'] && $route === 'manager' && isset($params['review'])
                        ? rawurldecode($parts['path']) : $parts['path'];
                    return [$path, $query];
                };
                self::assertSame($normalise($php), $normalise($browser[$i][$j]), "$route in scenario $i");
            }
        }
        self::assertSame('/manager%20space/?route=databaseApi', buildRouteUrl('databaseApi', [], $config, '/manager%20space/', false));
        self::assertSame('/manager%20space/api/files/content/scratch/a%20%23%25.js', buildRouteUrl('files', ['operation'=>'get_content', 'id'=>'scratch/a #%.js'], $config, '/manager%20space/', true));
    }
}
