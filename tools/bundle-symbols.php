<?php
declare(strict_types=1);

use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

require_once __DIR__ . '/bundle-members.php';

/** Each input is one linked, braced namespace. Discover names across blocks but parse one at a time. */
final class BundleSymbols
{
    private static function plan(array $blocks): array
    {
        $spaces = $reserved = $imports = $pinned = $functions = $aliasFunctions = $literals = [];
        foreach ($blocks as $i => $block) {
            $tokens = PhpToken::tokenize('<?php ' . $block);
            if ($tokens[1]->id !== T_NAMESPACE) throw new RuntimeException('Missing linked namespace.');
            $space = $tokens[2]->id === T_WHITESPACE ? $tokens[3]->text : $tokens[2]->text;
            if ($space === '{') $space = '';
            if ($space !== '' && !str_starts_with($space, 'FileMagician\\')) {
                $reserved[strtolower(explode('\\', $space, 2)[0])] = true;
                continue;
            }
            if ($space !== '') $spaces[$space] = true;
            // Provider clients rely on local transport functions shadowing global built-ins.
            $aliasFunctions[$i] = !str_ends_with($space, '\\Providers');
            if (!$aliasFunctions[$i]) $pinned[$space] = true;
            foreach ($tokens as $j => $token) {
                if ($token->is([T_NAME_QUALIFIED,T_NAME_FULLY_QUALIFIED,T_STRING])) {
                    $root = explode('\\', ltrim($token->text,'\\'), 2)[0];
                    $reserved[strtolower($root)] = true;
                }
                if ($token->is(T_FUNCTION)) {
                    $pos = $j + 1;
                    while (isset($tokens[$pos]) && ($tokens[$pos]->is(T_WHITESPACE) || $tokens[$pos]->text === '&')) ++$pos;
                    if ($tokens[$pos]->id === T_STRING) $functions[strtolower($tokens[$pos]->text)] = true;
                }
                // A namespace import can refer to a whole subtree through its original short name.
                if ($token->id === T_USE && ($tokens[$j+2]->id ?? null) === T_NAME_QUALIFIED) {
                    $imports[strtolower($tokens[$j+2]->text)] = true;
                }
                if ($token->is([T_NS_C,T_CLASS_C,T_METHOD_C,T_TRAIT_C])) $pinned[$space] = true;
                if ($token->is([T_CONSTANT_ENCAPSED_STRING,T_ENCAPSED_AND_WHITESPACE])
                    && stripos($token->text, 'FileMagician\\') !== false) {
                    // Literal class names cannot be rewritten like PHP identifiers.
                    $literals[] = str_replace('\\\\','\\',$token->text);
                }
            }
        }
        ksort($spaces, SORT_STRING);
        $map = [];
        $counter = 0;
        foreach ($spaces as $space => $_) {
            if (isset($pinned[$space])) continue;
            $prefix = strtolower($space);
            while ($prefix !== '') {
                if (isset($imports[$prefix])) continue 2;
                $prefix = substr($prefix, 0, (int)strrpos($prefix, '\\'));
            }
            foreach ($literals as $literal) {
                if (stripos($literal, $space) !== false) continue 2;
            }
            do { $short = 'FM' . $counter++; } while (isset($reserved[strtolower($short)]));
            $map[strtolower($space)] = $short;
        }

        return [$map, $functions, $aliasFunctions];
    }

    public static function shorten(array $blocks): string
    {
        [$map, $functions, $aliasFunctions] = self::plan($blocks);
        $parser = (new ParserFactory())->createForHostVersion();
        foreach ($blocks as $i => $block) {
            if (!isset($aliasFunctions[$i])) continue;
            $tokens = PhpToken::tokenize('<?php ' . $block);
            foreach ($tokens as $pos => $token) {
                // Methods and class constants default to public. Properties and
                // promoted constructor arguments still need their modifiers.
                if ($token->id === T_PUBLIC && $tokens[$pos+1]->id === T_WHITESPACE
                    && ($tokens[$pos+2]->is([T_FUNCTION,T_CONST])
                        || ($tokens[$pos+2]->id === T_STATIC && $tokens[$pos+4]->id === T_FUNCTION))) {
                    $token->text = '';
                    continue;
                }
                if (!$token->is([T_NAME_QUALIFIED,T_NAME_FULLY_QUALIFIED])) continue;
                $path = ltrim($token->text, '\\');
                if (!str_contains($path, '\\')) continue;
                $space = strtolower($path);
                $prefix = substr($space, 0, strrpos($space, '\\'));
                if (isset($map[$space])) $path = $map[$space];
                elseif (isset($map[$prefix])) $path = $map[$prefix] . substr($path, strlen($prefix));
                else continue;
                $token->text = ($token->id === T_NAME_FULLY_QUALIFIED ? '\\' : '') . $path;
            }
            $tree = $parser->parse(implode('',array_column($tokens,'text')));
            $tokens = $parser->getTokens();
            $namespace = $tree[0];
            if (count($tree) !== 1 || !$namespace instanceof Stmt\Namespace_) {
                throw new RuntimeException('Expected one namespace per linked module.');
            }
            foreach ($namespace->stmts as $stmt) {
                if ($stmt instanceof Stmt\Class_) BundleMembers::shorten($stmt, $tokens);
            }
            $aliases = new BundleAliases();
            (new NodeTraverser($aliases))->traverse($tree);
            $aliases->apply($namespace, $tokens, $functions, $aliasFunctions[$i]);
            array_pop($tokens);
            $blocks[$i] = substr(implode('', array_column($tokens,'text')),6);
        }
        return implode('', $blocks);
    }
}

/** Collect resolved class references and direct calls, never matching strings or method names. */
final class BundleAliases extends NameResolver
{
    private array $classes = [];
    private array $calls = [];

    protected function resolveName(Name $name, int $type): Name
    {
        $resolved = parent::resolveName($name, $type);
        if ($type === Stmt\Use_::TYPE_NORMAL && $resolved->isFullyQualified()) {
            $this->classes[$resolved->toString()][] = $name->getStartTokenPos();
        } elseif ($type === Stmt\Use_::TYPE_FUNCTION && $name->isUnqualified()) {
            $this->calls[strtolower($name->toString())][] = $name->getStartTokenPos();
        }
        return $resolved;
    }

    public function apply(Stmt\Namespace_ $namespace, array $tokens, array $functions, bool $aliasFunctions): void
    {
        $imports = $singleImports = $reserved = $prefixes = [];
        foreach ($namespace->stmts as $stmt) {
            if ($stmt instanceof Stmt\GroupUse) return;
            if (!$stmt instanceof Stmt\Use_) continue;
            foreach ($stmt->uses as $item) {
                $alias = strtolower($item->getAlias()->toString());
                if ($stmt->type === Stmt\Use_::TYPE_FUNCTION) $functions[$alias] = true;
                if ($stmt->type === Stmt\Use_::TYPE_NORMAL && !$item->alias) {
                    $imports[$item->name->toString()] = $item;
                    if (count($stmt->uses) === 1) $singleImports[$item->name->toString()] = $stmt;
                }
            }
        }
        foreach ($tokens as $pos => $token) {
            if ($token->id === T_STRING) $reserved[strtolower($token->text)] = true;
            if ($token->id === T_NAME_QUALIFIED) {
                $prefixes[strtolower(explode('\\',$token->text,2)[0])] = true;
                $reserved[strtolower(substr(strrchr($token->text,'\\'),1))] = true;
            }
            if ($token->text === '{') $open ??= $pos;
        }
        $available = array_diff(range('a','z'), array_keys($reserved + $prefixes));
        $choices = [];
        foreach ($this->classes as $class => $positions) {
            $import = $imports[$class] ?? null;
            if ($import && isset($prefixes[strtolower($import->getAlias()->toString())])) continue;
            // Spelling the full path once is cheaper than importing it for one use.
            if (count($positions) === 1 && isset($singleImports[$class])) {
                $stmt = $singleImports[$class];
                for ($i = $stmt->getStartTokenPos(); $i <= $stmt->getEndTokenPos(); ++$i) $tokens[$i]->text = '';
                $tokens[$positions[0]]->text = '\\' . $class;
                continue;
            }
            $cost = $import ? strlen(' as A') : strlen("use $class as A;");
            $saved = -$cost;
            foreach ($positions as $pos) $saved += strlen($tokens[$pos]->text) - 1;
            if ($saved > 0) $choices[] = [$saved, $class, $positions, $import];
        }
        // Only alias PHP built-ins. Never redirect an application or imported function to the global namespace.
        static $builtins;
        $builtins ??= array_fill_keys(get_defined_functions()['internal'], true);
        foreach ($aliasFunctions ? $this->calls : [] as $name => $positions) {
            if (!isset($builtins[$name]) || isset($functions[$name])) continue;
            $target = 'function ' . $name;
            $saved = count($positions) * (strlen($name)-1) - strlen("use $target as A;");
            if ($saved > 0) $choices[] = [$saved, $target, $positions, null];
        }
        usort($choices, static fn($a,$b)=>$b[0]<=>$a[0]);
        foreach ($choices as [, $target, $positions, $import]) {
            if (!$available) break;
            $alias = strtoupper(array_shift($available));
            if ($import) $tokens[$import->name->getEndTokenPos()]->text .= ' as ' . $alias;
            else $tokens[$open]->text .= "use $target as $alias;";
            foreach ($positions as $pos) $tokens[$pos]->text = $alias;
        }
    }
}
