// The PHP build has already linked the receiver and its dependencies.
import { receiverGzip, license } from 'virtual:form-receiver';

export async function addFormReceiver(files,forms) {
    const compressed = Uint8Array.from(atob(receiverGzip), c => c.charCodeAt(0));
    const stream = new Blob([compressed]).stream().pipeThrough(new DecompressionStream('gzip'));
    const receiver = await new Response(stream).text();
    const bytes = new TextEncoder().encode(JSON.stringify(Object.fromEntries(forms)));
    let content = '';
    for (let i = 0; i < bytes.length; i += 8192) content += String.fromCharCode(...bytes.subarray(i,i + 8192));
    files.set('forms.php',receiver.replace('__FORM_SCHEMA__',btoa(content)));
    files.set('PHPMailer-LICENSE.txt',license);
}
