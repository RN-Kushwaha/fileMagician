import { SMTPServer } from 'smtp-server';
import { simpleParser } from 'mailparser';
import { spawn } from 'node:child_process';
import { realpathSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [, , siteArgument, rootArgument, portArgument = '1025'] = process.argv;
const port = Number(portArgument);
if (!siteArgument || !rootArgument || !Number.isInteger(port) || port < 1024 || port > 65535) {
    process.stderr.write('Usage: node tools/mail-catcher.mjs /site/folder /public/document/root [port]\n');
    process.exit(1);
}
const site = realpathSync(siteArgument);
const root = realpathSync(rootArgument);
if (!statSync(site).isDirectory() || !statSync(root).isDirectory() || site !== root && !site.startsWith(root + '/')) {
    throw new Error('The site folder must be under the public document root.');
}
const handler = join(dirname(fileURLToPath(import.meta.url)),'import-local-mail.php');
const sizeLimit = 256 * 1024;

function persist(record) {
    return new Promise((resolve,reject) => {
        const child = spawn('php',[handler,site,root],{stdio:['pipe','ignore','ignore'],timeout:10000});
        child.once('error',reject);
        child.once('close',code => code === 0 ? resolve() : reject(new Error('Capture storage is unavailable')));
        child.stdin.once('error',reject);
        child.stdin.end(JSON.stringify(record));
    });
}

async function receive(stream,session) {
    const chunks = [];
    let length = 0;
    for await (const chunk of stream) {
        length += chunk.length;
        if (length <= sizeLimit) chunks.push(chunk);
    }
    if (stream.sizeExceeded || length > sizeLimit) {
        throw Object.assign(new Error('The local capture limit is 256 KiB.'),{responseCode:552});
    }
    const bytes = Buffer.concat(chunks);
    const parsed = await simpleParser(bytes,{skipHtmlToText:true,skipTextToHtml:true,skipImageLinks:true});
    const first = parsed.attachments?.find(item => item.content.length <= 65536);
    const filename = (first?.filename || '').replace(/[^a-z0-9_. -]/gi,'_').replace(/^[^a-z0-9]+/i,'').slice(0,120);
    await persist({
        raw:bytes.toString('base64'), to:session.envelope.rcptTo[0]?.address,
        subject:parsed.subject ?? '', text:parsed.text ?? '', html:typeof parsed.html === 'string' ? parsed.html : '',
        attachment:first && filename ? {name:filename,bytes:first.content.toString('base64')} : [],
    });
}

const server = new SMTPServer({
    authOptional:true, disabledCommands:['AUTH','STARTTLS'], disableReverseLookup:true,
    size:sizeLimit, maxClients:10, socketTimeout:10000,
    onData(stream,session,done) {
        receive(stream,session).then(() => done(null,'Message captured locally.'),error => {
            done(Object.assign(new Error(error.responseCode === 552 ? error.message : 'Could not capture the message.'),{
                responseCode:error.responseCode === 552 ? 552 : 451,
            }));
        });
    },
});
server.on('error',error => {
    process.stderr.write('Local SMTP listener failed: ' + (error.code ?? 'unknown error') + '\n');
    process.exitCode = 1;
});
server.listen(port,'127.0.0.1',() => process.stdout.write('Local SMTP capture listening on 127.0.0.1:' + port + '\n'));
for (const signal of ['SIGINT','SIGTERM']) process.once(signal,() => server.close());
