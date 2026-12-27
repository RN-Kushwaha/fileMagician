<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Providers;

use PHPMailer\PHPMailer\SMTP;

// Record the protocol stage without storing SMTP dialogue or credentials.
final class SmtpAttempt extends SMTP
{
    public string $stage = 'connect';
    public int $responseCode = 0;
    public bool $accepted = false;

    protected function sendCommand($command, $commandstring, $expect)
    {
        if (in_array($command, ['QUIT','RSET'], true)) return parent::sendCommand($command, $commandstring, $expect);
        $this->stage = $command;
        $success = parent::sendCommand($command, $commandstring, $expect);
        $this->responseCode = $success ? 0 : (int)($this->getError()['smtp_code'] ?? 0);
        if ($command === 'DATA END' && $success) $this->accepted = true;
        return $success;
    }
}
