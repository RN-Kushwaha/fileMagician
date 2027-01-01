<?php
declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Rename only local variables in closed, statically understood function scopes. */
final class BundleLocals
{
    private const NAMES = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const RESERVED = ['this','GLOBALS','_SERVER','_GET','_POST','_FILES','_COOKIE','_SESSION',
        '_REQUEST','_ENV','argc','argv','http_response_header','php_errormsg'];

    public static function shorten(string $php): string
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $tree = $parser->parse($php);
        $finder = new NodeFinder();
        // An imported alias may hide a call to a symbol-table function.
        if ($finder->findFirst($tree, static fn(Node $node) =>
            ($node instanceof Node\Stmt\Use_ || $node instanceof Node\Stmt\GroupUse || $node instanceof Node\UseItem)
            && $node->type === Node\Stmt\Use_::TYPE_FUNCTION)) return $php;

        $tokens = $parser->getTokens();
        foreach ($finder->find($tree, static fn(Node $node) =>
            $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod) as $scope) {
            if (!$scope->stmts) continue;
            $reserved = array_fill_keys(self::RESERVED,true);
            foreach ($scope->params as $param) $reserved[$param->var->name] = true;
            // Use one collision-free mapping across nested closures. Pin every name
            // visible across a scope boundary, including implicit arrow captures.
            if ($finder->findFirst($scope->stmts, static function (Node $node) use (&$reserved, $finder): bool {
                if ($node instanceof Node\Param || $node instanceof Node\ClosureUse) {
                    $reserved[$node->var->name] = true;
                } elseif ($node instanceof Node\Expr\ArrowFunction) {
                    foreach ($finder->findInstanceOf($node->expr, Node\Expr\Variable::class) as $var) {
                        if (!is_string($var->name)) return true;
                        $reserved[$var->name] = true;
                    }
                }
                return self::unsafe($node, $reserved);
            })) continue;
            $locals = [];
            foreach ($finder->findInstanceOf($scope->stmts,Node\Expr\Variable::class) as $var) {
                $name = $var->name;
                if (isset($reserved[$name])) continue;
                $token = $tokens[$var->getStartTokenPos()];
                if ($token->id !== T_VARIABLE || $token->text !== '$' . $name) continue 2;
                if (strlen($name) === 1) $reserved[$name] = true;
                else $locals[$name][] = $token;
            }

            $names = array_diff(str_split(self::NAMES),array_keys($reserved));
            uasort($locals,static fn($a,$b)=>count($b)<=>count($a));
            foreach ($locals as $uses) {
                if (!$names) break;
                $short = '$' . array_shift($names);
                foreach ($uses as $token) $token->text = $short;
            }
        }
        array_pop($tokens); // PHP-Parser appends a synthetic end-of-file token.
        return implode('',array_column($tokens,'text'));
    }

    private static function unsafe(Node $node, array &$reserved): bool
    {
        if ($node instanceof Node\Expr\FuncCall) {
            if ($node->name instanceof Node\Expr\ArrowFunction || $node->name instanceof Node\Expr\Closure) return false;
            if (!$node->name instanceof Node\Name) return true;
            $name = strtolower($node->name->getLast());
            if ($name === 'compact') {
                foreach ($node->args as $arg) {
                    if (!$arg instanceof Node\Arg || $arg->unpack || !$arg->value instanceof Node\Scalar\String_) return true;
                    $reserved[$arg->value->value] = true;
                }
            }
            return in_array($name,['extract','get_defined_vars'],true);
        }
        return $node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassLike
            || $node instanceof Node\Stmt\Global_ || $node instanceof Node\Expr\Include_
            || $node instanceof Node\Expr\Eval_ || ($node instanceof Node\Expr\Variable && !is_string($node->name));
    }
}
