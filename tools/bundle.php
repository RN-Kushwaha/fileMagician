<?php
declare(strict_types=1);

use Composer\InstalledVersions;
use FileMagician\Core\Routing\ModuleFiles;

require_once __DIR__ . '/template-markup.php';
require_once __DIR__ . '/bundle-php.php';
require_once __DIR__ . '/bundle-assets.php';
require_once __DIR__ . '/bundle-locals.php';

/**
 * Link the PHP entry point and its static includes without a runtime loader.
 * Each class file keeps its own import scope. Request scripts share the
 * entry point's scope, including variables used by their templates.
 */
final class Bundle
{
    private array $constants = [];
    private array $imports = [];

    private readonly BundleClasses $classes;
    private readonly string $mailer;
    private array $inputs = [];
    private bool $manager;
    private array $assets;

    public function __construct(private readonly bool $compactMarkup = true)
    {
        $loader = require __DIR__ . '/../vendor/php/autoload.php';
        if (!class_exists(PhpParser\ParserFactory::class)) throw new RuntimeException('Run composer install with development dependencies before building.');
        require_once __DIR__ . '/bundle-classes.php';
        require_once __DIR__ . '/bundle-symbols.php';
        $mailer = realpath(InstalledVersions::getInstallPath('phpmailer/phpmailer') ?? '');
        if (!$mailer || !str_starts_with($mailer, getcwd() . '/vendor/php/')) {
            throw new RuntimeException('Missing or invalid PHPMailer installation.');
        }
        $this->mailer = $mailer;
        $this->classes = new BundleClasses($loader, [getcwd() . '/src', $mailer . '/src']);
    }

    public function mailLicense(): string
    {
        $file = $this->mailer . '/LICENSE';
        if (realpath($file) !== $file || !($license = file_get_contents($file))) {
            throw new RuntimeException('Cannot read the PHPMailer license.');
        }
        $this->inputs[substr($file, strlen(getcwd()) + 1)] = true;
        return $license;
    }

    public function inputs(): array
    {
        return array_keys($this->inputs);
    }

    /** Remove comments and reduce PHP whitespace without editing string contents or inline HTML. */
    private function source(string $file): string
    {
        if (realpath($file) !== getcwd() . '/' . $file || !is_file($file)) {
            throw new RuntimeException("Invalid build input $file");
        }
        $this->inputs[$file] = true;
        $text = php_strip_whitespace($file);
        if (!str_starts_with($text, '<?php')) throw new RuntimeException("Invalid PHP module $file");
        if ($this->manager && !str_starts_with($file, 'vendor/')) $text = BundlePhp::withoutDevelopmentBlocks($text);
        return preg_replace('/^<\?php\s*(?:declare\(strict_types=1\);\s*)?/', '', $text);
    }

    /**
     * Expand only literal __DIR__ includes inside src. Reject unexpected syntax
     * instead of leaving references to the checkout in the deployed program.
     */
    private function inline(string $file, bool $global = true): string
    {
        // Production has no module tree. Expand the same discovery results as development.
        $sources = match ($file) {
            'src/Core/Routing/modules.php' => ModuleFiles::routes(),
            'src/Shared/components.php' => ModuleFiles::components(),
            default => null,
        };
        if ($sources !== null) {
            $result = '';
            foreach ($sources as $path) $result .= $this->inline(substr($path, strlen(getcwd()) + 1));
            return $result;
        }
        $source = '<?php ' . $this->source($file);
        if ($this->manager) $source = BundlePhp::resolveAssets($source, $this->assets);
        $tokens = PhpToken::tokenize($source);
        if ($this->compactMarkup) compactTemplateMarkup($tokens);
        $output = '';
        $inPhp = true;
        for ($i = 1; $i < count($tokens); ++$i) {
            $token = $tokens[$i];
            if ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) $inPhp = true;
            if ($token->is(T_CLOSE_TAG)) $inPhp = false;
            // Pull global constants and imports out of conditional request branches.
            if ($global && ($token->is(T_CONST) || ($token->is(T_USE) && isset($tokens[$i+2]) && $tokens[$i+2]->is([T_NAME_QUALIFIED,T_NAME_FULLY_QUALIFIED])))) {
                $declaration = '';
                while (isset($tokens[$i]) && $tokens[$i]->text !== ';') $declaration .= $tokens[$i++]->text;
                if ($token->is(T_CONST)) $this->constants[] = $declaration . ';';
                else $this->imports[$declaration] = $declaration . ';';
                continue;
            }
            if ($token->is(T_REQUIRE)) {
                $include = '';
                while (isset($tokens[$i]) && $tokens[$i]->text !== ';') $include .= $tokens[$i++]->text;
                if (!preg_match("~^require __DIR__ \\. '(/[a-zA-Z./]+\\.php)'$~D", $include, $match)) {
                    throw new RuntimeException("Unsupported include in $file");
                }
                $target = realpath(dirname($file) . $match[1]);
                if (!$target || !str_starts_with($target, getcwd() . '/src/')) {
                    throw new RuntimeException("Invalid include in $file");
                }
                $path = substr($target, strlen(getcwd()) + 1);
                if ($path !== 'src/autoload.php') $output .= $this->inline($path, $global);
                continue;
            }
            $output .= $this->compactMarkup && $token->is(T_INLINE_HTML)
                ? bundleTemplateFragment($token->text) : $token->text;
        }
        // Resume PHP after template output so the caller can continue dispatch.
        return $output . ($inPhp ? ' ' : '<?php ');
    }

    public function compile(?array $assets = null): string
    {
        $this->manager = true;
        $this->assets = $assets ?? BundleAssets::paths();
        $this->inputs = $this->imports = $this->constants = [];
        $entry = $this->inline('public/index.php');
        if (!preg_grep('/^const FM_PUBLIC\s*=\s*__DIR__\s*;$/D', $this->constants)) {
            throw new RuntimeException('The linked manager must define FM_PUBLIC before module guards are removed.');
        }
        return $this->link('namespace {' . implode('', $this->imports) . $entry . '}',
            'namespace {const FM_PACKAGED=true;' . implode('', $this->constants) . '}');
    }

    public function receiver(): string
    {
        $this->manager = false;
        $this->inputs = [];
        $program = $this->link($this->namespaced($this->inline('src/Modules/Forms/Receiver/index.php', false)));
        if (substr_count($program, '__FORM_SCHEMA__') !== 1) throw new RuntimeException('Expected a single receiver schema placeholder.');
        return $program;
    }

    private function namespaced(string $body): string
    {
        $source = preg_replace('/^namespace ([^;]+);/', 'namespace $1{', $body, 1, $count);
        if (!$count) throw new RuntimeException('Expected a namespaced PHP module.');
        return $source . '}';
    }

    private function link(string $entry, string $constants = ''): string
    {
        $program = '<?php declare(strict_types=1);' . $constants;
        // Scan the expanded view markup too, so a class used only in a view is linked.
        $sources = [];
        $load = function (string $file) use (&$sources): string {
            $relative = substr($file, strlen(getcwd()) + 1);
            $body = str_starts_with($relative, 'src/Modules/') && str_contains($relative, '/Controllers/')
                ? $this->inline($relative, false) : $this->source($relative);
            $sources[$file] = $body;
            return '<?php ' . $body;
        };
        $blocks = [];
        foreach ($this->classes->files($program . $entry, $load) as $file) {
            $blocks[] = $this->shorten($this->namespaced($sources[$file]));
        }
        $blocks[] = $this->shorten($entry);
        return BundlePhp::compact($program . BundleSymbols::shorten($blocks));
    }

    // Bound parser memory to one fully expanded module at a time.
    private function shorten(string $body): string
    {
        return substr(BundleLocals::shorten('<?php ' . $body), 6);
    }
}
