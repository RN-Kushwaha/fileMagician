import storage from './FormStorage.php?raw';
import entries from './FormEntries.php?raw';
import connections from '../Mail/Connections.php?raw';
import queue from '../Mail/DeliveryQueue.php?raw';
import transport from '../Mail/Transport.php?raw';
import smtpAttempt from '../Mail/SmtpAttempt.php?raw';
import smtp from '../../vendor/php/phpmailer/phpmailer/src/SMTP.php?raw';
import mailer from '../../vendor/php/phpmailer/phpmailer/src/PHPMailer.php?raw';
import mailException from '../../vendor/php/phpmailer/phpmailer/src/Exception.php?raw';
import receiver from './submit.php.txt?raw';
import license from '../../vendor/php/phpmailer/phpmailer/LICENSE?raw';

export function addFormReceiver(files,forms) {
    const bytes = new TextEncoder().encode(JSON.stringify(Object.fromEntries(forms)));
    let content = '';
    for (let i = 0; i < bytes.length; i += 8192) content += String.fromCharCode(...bytes.subarray(i,i + 8192));
    const modules = [storage, entries, mailException, smtp, mailer, connections, smtpAttempt, transport, queue];
    const source = '<?php declare(strict_types=1);\n' + modules.map(source =>
        source.replace(/^<\?php\s*(?:declare\(strict_types=1\);\s*)?/, '')).join('\n')
        + receiver.replace('__FORM_SCHEMA__', btoa(content));
    files.set('forms.php',source);
    files.set('PHPMailer-LICENSE.txt',license);
}
