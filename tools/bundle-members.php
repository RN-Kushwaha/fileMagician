<?php
declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** Shorten only private declarations with direct, class-local references. */
final class BundleMembers
{
    public static function shorten(Stmt\Class_ $class, array $tokens): void
    {
        if (!$class->isFinal() || $class->extends || $class->getTraitUses()) return;
        $members = $reserved = $blocked = [];
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\ClassMethod) {
                $name = strtolower($stmt->name->name);
                if (str_starts_with($name, '__') && $name !== '__construct') return;
                $reserved[$name] = true;
                if ($stmt->isPrivate() && $name !== '__construct') {
                    $members['m'.$name] = [$stmt->name->getStartTokenPos()];
                }
                foreach ($stmt->params as $param) {
                    if ($param->isPromoted()) $reserved[strtolower($param->var->name)] = true;
                }
            } elseif ($stmt instanceof Stmt\Property) {
                if ($stmt->hooks) return;
                foreach ($stmt->props as $property) {
                    $name = $property->name->name;
                    $reserved[strtolower($name)] = true;
                    if ($stmt->isPrivate()) $members['p'.$name] = [$property->name->getStartTokenPos()];
                }
            }
        }
        if (!$members) return;

        $finder = new NodeFinder();
        foreach ($finder->find($class->stmts, static fn(Node $node) =>
            $node instanceof Expr\CallLike || $node instanceof Expr\PropertyFetch
            || $node instanceof Expr\NullsafePropertyFetch || $node instanceof Expr\StaticPropertyFetch
            || $node instanceof Node\Scalar\String_ || $node instanceof Stmt\ClassLike
            || $node instanceof Expr\Cast\Array_ || $node instanceof Node\Scalar\MagicConst) as $node) {
            if ($node instanceof Node\Scalar\String_) {
                $literal = strtolower($node->value);
                $separator = strrpos($literal, '::');
                $blocked[$separator === false ? $literal : substr($literal, $separator + 2)] = true;
                continue;
            }
            if ($node instanceof Expr\Cast\Array_) {
                if ($node->expr instanceof Expr\Variable && $node->expr->name === 'this') return;
                continue;
            }
            if ($node instanceof Stmt\ClassLike || $node instanceof Node\Scalar\MagicConst\Method
                || $node instanceof Node\Scalar\MagicConst\Function_) return;
            if ($node instanceof Expr\FuncCall) {
                if (!$node->name instanceof Node\Name || in_array(strtolower($node->name->getLast()),
                    ['get_object_vars','get_mangled_object_vars','get_class_methods','get_class_vars','serialize','unserialize',
                     'method_exists','property_exists','is_callable','call_user_func','call_user_func_array'], true)) return;
                continue;
            }
            if ($node instanceof Expr\New_) {
                if ($node->class instanceof Node\Name && str_starts_with(strtolower($node->class->getLast()),'reflection')) return;
                continue;
            }
            $method = $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall
                || $node instanceof Expr\NullsafeMethodCall;
            if (!$method && !$node instanceof Expr\PropertyFetch && !$node instanceof Expr\NullsafePropertyFetch
                && !$node instanceof Expr\StaticPropertyFetch) continue;
            if (!$node->name instanceof Node\Identifier && !$node->name instanceof Node\VarLikeIdentifier) return;
            $name = $node->name->name;
            $key = $method ? 'm'.strtolower($name) : 'p'.$name;
            $reserved[strtolower($name)] = true;
            if (!isset($members[$key])) continue;
            $direct = isset($node->var)
                ? $node->var instanceof Expr\Variable && $node->var->name === 'this'
                : $node->class instanceof Node\Name && in_array(strtolower($node->class->toString()),['self','static'],true);
            if ($direct) $members[$key][] = $node->name->getStartTokenPos();
            else unset($members[$key]);
        }

        $letters = array_diff(range('a','z'), array_keys($reserved + $blocked));
        uasort($members, static fn($a,$b)=>count($b)<=>count($a));
        foreach ($members as $key => $positions) {
            if (!$letters) break;
            if (strlen($key) <= 2 || isset($blocked[strtolower(substr($key,1))])) continue;
            $short = array_shift($letters);
            foreach ($positions as $pos) {
                $tokens[$pos]->text = ($tokens[$pos]->id === T_VARIABLE ? '$' : '') . $short;
            }
        }
    }
}
