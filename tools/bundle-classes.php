<?php
declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/** Collect actual class references, including aliases, types and same-namespace references. */
final class BundleReferences extends NameResolver
{
    public array $classes = [];
    public array $declarations = [];
    public array $prerequisites = [];
    private bool $optional = false;

    protected function resolveClassName(Name $name): Name
    {
        $resolved = parent::resolveClassName($name);
        if ($resolved->isFullyQualified()) {
            $class = $resolved->toString();
            $this->classes[$class] = !$this->optional || ($this->classes[$class] ?? false);
        }
        return $resolved;
    }

    public function enterNode(Node $node)
    {
        // Libraries can probe optional integrations using instanceof, e.g. a PSR logger.
        $this->optional = $node instanceof Node\Expr\Instanceof_;
        parent::enterNode($node);
        if ($node instanceof Stmt\ClassLike && $node->name !== null) {
            $this->declarations[] = $node->namespacedName->toString();
            if ($node instanceof Stmt\Class_ && $node->extends) $this->prerequisites[] = $node->extends->toString();
            foreach ($node instanceof Stmt\Interface_ ? $node->extends : ($node->implements ?? []) as $name) {
                $this->prerequisites[] = $name->toString();
            }
        } elseif ($node instanceof Stmt\TraitUse) {
            foreach ($node->traits as $trait) $this->prerequisites[] = $trait->toString();
        }
        return null;
    }
}

/**
 * Resolve classes without executing their files. Only declaration dependencies
 * need ordering. Ordinary calls can refer back to a class already being scanned.
 */
final class BundleClasses
{
    private array $roots = [];

    /** Only PSR-4 mappings from approved production directories may enter the output. */
    public function __construct(private readonly ClassLoader $loader, array $directories)
    {
        $missing = array_fill_keys($directories, true);
        foreach ($loader->getPrefixesPsr4() as $prefix => $paths) {
            foreach ($paths as $path) {
                $root = realpath($path);
                if (!$root || !in_array($root, $directories, true)) continue;
                $this->roots[$prefix][] = $root;
                unset($missing[$root]);
            }
        }
        if (!$this->roots || $missing) throw new RuntimeException('Missing production PSR-4 mapping. Run composer install.');
    }

    private function resolve(string $class, bool $required): ?string
    {
        $path = $this->loader->findFile($class);
        foreach ($this->roots as $prefix=>$roots) {
            if (!str_starts_with($class, $prefix)) continue;
            if (!$path || !($file = realpath($path)) || !is_file($file)) {
                throw new RuntimeException("Composer cannot resolve $class");
            }
            foreach ($roots as $root) {
                if (str_starts_with($file, $root . '/')) return $file;
            }
            throw new RuntimeException("Class outside production source roots: $class");
        }
        // Native types have no Composer file. Reject required development packages.
        if ($path && $required) throw new RuntimeException("Class outside production source roots: $class");
        return null;
    }

    /** @return list<string> Canonical paths in declaration order. */
    public function files(string $entry, ?callable $load = null): array
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $scan = static function (string $php) use ($parser): BundleReferences {
            $references = new BundleReferences();
            (new NodeTraverser($references))->traverse($parser->parse($php));
            return $references;
        };
        $pending = $scan($entry)->classes;
        $files = $dependencies = [];
        while ($pending) {
            $class = array_key_first($pending);
            $required = $pending[$class];
            unset($pending[$class]);
            if (isset($files[$class])) continue;
            $file = $this->resolve($class, $required);
            if ($file === null) continue;
            $references = $scan($load ? $load($file) : file_get_contents($file));
            if ($references->declarations !== [$class]) throw new RuntimeException("Expected one declaration for $class in $file");
            $files[$class] = $file;
            $dependencies[$class] = $references->prerequisites;
            foreach (array_diff_key($references->classes, $files) as $name => $needed) {
                $pending[$name] = $needed || ($pending[$name] ?? false);
            }
        }

        $ordered = $visiting = [];
        $visit = static function (string $class) use (&$visit, &$ordered, &$visiting, $files, $dependencies): void {
            if (!isset($files[$class]) || isset($ordered[$class])) return;
            if (isset($visiting[$class])) throw new RuntimeException("Circular declaration dependency: $class");
            $visiting[$class] = true;
            foreach ($dependencies[$class] as $parent) $visit($parent);
            unset($visiting[$class]);
            $ordered[$class] = $files[$class];
        };
        foreach (array_keys($files) as $class) $visit($class);
        return array_values($ordered);
    }
}
