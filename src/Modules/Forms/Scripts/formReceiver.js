// The PHP build has already linked the receiver and its dependencies.
import { receiver, license } from 'virtual:form-receiver';

export function addFormReceiver(files,forms) {
    const bytes = new TextEncoder().encode(JSON.stringify(Object.fromEntries(forms)));
    let content = '';
    for (let i = 0; i < bytes.length; i += 8192) content += String.fromCharCode(...bytes.subarray(i,i + 8192));
    files.set('forms.php',receiver.replace('__FORM_SCHEMA__',btoa(content)));
    files.set('PHPMailer-LICENSE.txt',license);
}
