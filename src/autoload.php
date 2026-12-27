<?php
declare(strict_types=1);

/**
 * Load FileMagician classes from their feature folders during development. The release
 * builder includes each class directly and skips this loader.
 */
if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'FileMagician\\')) return;
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen('FileMagician\\'))) . '.php';
    if (is_file($file)) require $file;
});

// The release links the SMTP and MIME library directly into the entry point.
spl_autoload_register(static function (string $class): void {
    $prefix = 'PHPMailer\\PHPMailer\\';
    if (!str_starts_with($class, $prefix)) return;
    $name = substr($class, strlen($prefix));
    if (in_array($name, ['Exception','SMTP','PHPMailer'], true)) {
        require __DIR__ . '/../vendor/php/phpmailer/phpmailer/src/' . $name . '.php';
    }
});
