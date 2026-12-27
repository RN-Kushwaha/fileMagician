<?php
declare(strict_types=1);

require_once __DIR__ . '/template-markup.php';

/**
 * Link the PHP entry point and its static includes without a runtime loader.
 * Class files keep their namespace and imports. Request scripts share the
 * entry point's scope, including variables used by their templates.
 */
final class Bundle
{
    private array $constants = [];
    private array $imports = [];

    public function __construct(private readonly bool $compactMarkup = true) {}

    /** Remove comments and reduce PHP whitespace without editing string contents or inline HTML. */
    private function source(string $file): string
    {
        if (realpath($file) !== getcwd() . '/' . $file || !is_file($file)) {
            throw new RuntimeException("Invalid build input $file");
        }
        $text = php_strip_whitespace($file);
        if (!str_starts_with($text, '<?php')) throw new RuntimeException("Invalid PHP module $file");
        return preg_replace('/^<\?php\s*(?:declare\(strict_types=1\);\s*)?/', '', $text);
    }

    /**
     * Expand only literal __DIR__ includes inside src. Reject unexpected syntax
     * instead of leaving references to the checkout in the deployed program.
     */
    private function inline(string $file): string
    {
        $source = $this->source($file);
        $tokens = PhpToken::tokenize('<?php ' . $source);
        if ($this->compactMarkup) compactTemplateMarkup($tokens);
        $output = '';
        $inPhp = true;
        for ($i = 1; $i < count($tokens); ++$i) {
            $token = $tokens[$i];
            if ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) $inPhp = true;
            if ($token->is(T_CLOSE_TAG)) $inPhp = false;
            // Pull global constants and imports out of conditional request branches.
            if ($token->is(T_CONST) || ($token->is(T_USE) && ($tokens[$i+2]->id ?? null) === T_NAME_QUALIFIED)) {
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
                if ($path !== 'src/autoload.php') $output .= $this->inline($path);
                continue;
            }
            $output .= $token->text;
        }
        // Resume PHP after template output so the caller can continue dispatch.
        return $output . ($inPhp ? ' ' : '<?php ');
    }

    public function compile(): string
    {
        $entry = $this->inline('public/index.php');
        $program = '<?php declare(strict_types=1);namespace {const FM_PACKAGED=true;'
            . implode('', $this->constants) . '}';
        foreach (['Exception', 'SMTP', 'PHPMailer'] as $class) {
            $body = $this->source("vendor/php/phpmailer/phpmailer/src/$class.php");
            $program .= preg_replace('/^namespace ([^;]+);/', 'namespace $1{', $body) . '}';
        }
        foreach (['Archives/ArchiveExtractor', 'Archives/BackupVerification', 'Archives/ZipCreator', 'Auth/Setup', 'Database/MySqlBrowser', 'Database/ConnectionStore', 'Database/DatabaseObjects', 'Database/ObjectDefinition', 'Database/SelectQuery', 'Database/TableRows', 'Database/SchemaChanges', 'Database/SqlMutation', 'Files/Workspace', 'Images/Images', 'Images/ImageEdits',
                  'Files/PublishBatch', 'Files/WorkspaceSearch', 'SourceControl/Git', 'SourceControl/Snapshots', 'SourceControl/Checkpoints',
                  'Pages/FormStorage', 'Pages/FormEntries', 'Pages/InboxBackup', 'Mail/Connections', 'Mail/SmtpAttempt', 'Mail/Transport', 'Mail/DeliveryQueue', 'Server/IniSettings', 'Server/BuildInfo', 'Storage/Database', 'Storage/Activity', 'Storage/Projects', 'Storage/ProjectNotes', 'Storage/State', 'Storage/Config', 'Storage/Storage', 'Uploads/Uploads'] as $module) {
            $body = $this->source("src/$module.php");
            if (!str_starts_with($body, 'namespace ')) throw new RuntimeException("Missing namespace in $module");
            $program .= preg_replace('/^namespace ([^;]+);/', 'namespace $1{', $body) . '}';
        }
        $program .= 'namespace {' . implode('', $this->imports) . $entry . '}';
        foreach (PhpToken::tokenize($program, TOKEN_PARSE) as $token) {
            if ($token->is([T_REQUIRE,T_REQUIRE_ONCE,T_INCLUDE,T_INCLUDE_ONCE,T_COMMENT,T_DOC_COMMENT])) {
                throw new RuntimeException('Unresolved dependency or comment in release.');
            }
        }
        return $program;
    }
}
