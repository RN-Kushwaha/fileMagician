<?php
declare(strict_types=1);

namespace FileMagician\Modules\Forms\Receiver;

use FileMagician\Modules\Forms\Controllers\SubmissionController;

// The linker removes this development bootstrap and embeds the reachable classes.
require __DIR__ . '/../../../autoload.php';

if (PHP_SAPI === 'cli') {
    exit(Worker::run(__DIR__, $argv));
}

// Page Builder supplies the schema at export. Only a form POST needs to decode it.
SubmissionController::dispatch(__DIR__, static fn(): array =>
    json_decode(base64_decode('__FORM_SCHEMA__', true), true, 32, JSON_THROW_ON_ERROR)
);
