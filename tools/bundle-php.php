<?php
declare(strict_types=1);

use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\If_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/** Build-time transformations shared by the standalone PHP linker. */
final class BundlePhp
{
    /** The manager defines both constants before any linked module runs. */
    public static function withoutDevelopmentBlocks(string $source): string
    {
        $guards = ["!\\defined('FM_PACKAGED')", "!defined('FM_PUBLIC')", "PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')"];
        if (!str_contains($source, 'FM_PACKAGED') && !str_contains($source, 'FM_PUBLIC')) return $source;

        $tree = (new ParserFactory())->createForHostVersion()->parse($source);
        $output = '';
        $offset = 0;
        foreach ((new NodeFinder())->findInstanceOf($tree,If_::class) as $if) {
            if ($if->getStartFilePos() < $offset || $if->else || $if->elseifs) continue;
            $start = $if->cond->getStartFilePos();
            if (!in_array(substr($source,$start,$if->cond->getEndFilePos()-$start+1), $guards, true)) continue;
            // Leave an empty statement in case the guard itself is a control-flow body.
            $output .= substr($source,$offset,$if->getStartFilePos()-$offset) . ';';
            $offset = $if->getEndFilePos()+1;
        }
        return $output . substr($source,$offset);
    }

    /** Resolve only real function calls. Keep the install directory request-relative. */
    public static function resolveAssets(string $source, array $paths): string
    {
        if (stripos($source, 'assetUrl') === false) return $source;

        $tree = (new ParserFactory())->createForHostVersion()->parse($source);
        $output = '';
        $offset = 0;
        foreach ((new NodeFinder())->findInstanceOf($tree, FuncCall::class) as $call) {
            if (!$call->name instanceof Name || strcasecmp($call->name->toString(), 'assetUrl') !== 0) continue;
            $literal = $call->args[0]->value ?? null;
            if (count($call->args) !== 1 || !$literal instanceof String_ || !isset($paths[$literal->value])) {
                throw new RuntimeException('Unknown or dynamic asset reference on line ' . $call->getStartLine());
            }
            $output .= substr($source, $offset, $call->getStartFilePos() - $offset)
                . '(appBase().' . var_export($paths[$literal->value], true) . ')';
            $offset = $call->getEndFilePos() + 1;
        }
        return $output . substr($source, $offset);
    }

    public static function compact(string $program): string
    {
        $tokens = PhpToken::tokenize($program,TOKEN_PARSE);
        $output = '';
        foreach ($tokens as $i=>$token) {
            if ($token->is([T_REQUIRE,T_REQUIRE_ONCE,T_INCLUDE,T_INCLUDE_ONCE,T_EVAL,T_COMMENT,T_DOC_COMMENT])) {
                throw new RuntimeException('Unresolved dependency or comment in release.');
            }
            if ($token->id === T_WHITESPACE && isset($tokens[$i+1]) && strpbrk($token->text,"\r\n") === false
                && self::canJoin($tokens[$i-1],$tokens[$i+1])) continue;
            $output .= $token->text;
        }

        // Check the actual lexer result, including template output, string bytes and __LINE__ locations.
        $i = 0;
        foreach (PhpToken::tokenize($output,TOKEN_PARSE) as $token) {
            if ($token->id === T_WHITESPACE) continue;
            while (($tokens[$i]->id ?? null) === T_WHITESPACE) ++$i;
            $before = $tokens[$i++] ?? null;
            if (!$before || $before->id !== $token->id || $before->text !== $token->text || $before->line !== $token->line) {
                throw new RuntimeException("PHP compaction changed a token on line $token->line.");
            }
        }
        while (($tokens[$i]->id ?? null) === T_WHITESPACE) ++$i;
        if (isset($tokens[$i])) throw new RuntimeException('PHP compaction lost a token.');
        return $output;
    }

    private static function canJoin(PhpToken $left, PhpToken $right): bool
    {
        if ($left->is([T_NAMESPACE,T_END_HEREDOC]) || ($left->id === T_STRING && $right->text === '{')) return false;
        $a = substr($left->text,-1);
        $b = $right->text[0];
        if (str_contains(';,()[]{}',$a) || str_contains(';,()[]{}$',$b)) return true;

        // Keep adjacent operators separate and avoid turning numeric concatenation into a decimal literal.
        $operators = '=<>+-*/%?!:&|^';
        if (str_contains($operators,$b) && preg_match('/^[a-zA-Z_\x80-\xff0-9]$/D',$a)) return true;
        if (str_contains($operators,$a) && preg_match('/^[a-zA-Z_\x80-\xff0-9\'"]$/D',$b)) return true;
        return ($a === '.' && str_contains("'\"",$b)) || ($b === '.' && str_contains("'\"",$a));
    }
}
