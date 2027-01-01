// Disposable TLS endpoints. The test runner supplies a fresh certificate and routes only its child process here.
import {readFileSync, appendFileSync, existsSync} from 'node:fs';
import {createServer as https} from 'node:https';
import {createServer as tls} from 'node:tls';
import {SMTPServer} from 'smtp-server';
import {createInterface} from 'node:readline';

const credentials = {key:readFileSync('key.pem'),cert:readFileSync('cert.pem')};
const smtp = new SMTPServer({
    ...credentials, secure:true, disabledCommands:['STARTTLS'], disableReverseLookup:true,
    onAuth(auth,session,done) {
        if (auth.username !== 'fixture' || auth.password !== 'fixture-password') return done(new Error('Invalid credentials'));
        done(null,{user:'fixture'});
    },
    onRcptTo(address,session,done) {
        if (address.address === 'rejected@example.invalid') return done(Object.assign(new Error('Rejected'),{responseCode:550}));
        done();
    },
    onData(stream,session,done) {
        appendFileSync('recipients.jsonl',JSON.stringify(session.envelope.rcptTo.map(item => item.address)) + '\n');
        stream.on('data',bytes => appendFileSync('accepted.eml',bytes));
        stream.on('end',() => done(null,'Accepted'));
    },
});
const web = https(credentials, async (req,res) => {
    const send = (code,body={},type='application/json') => {
        res.writeHead(code,{'Content-Type':type});
        res.end(JSON.stringify(body));
    };
    if (req.method === 'HEAD') return send(req.url === '/missing' ? 404 : 200,{},'image/png');
    let data = '';
    for await (const chunk of req) data += chunk;
    if (req.url === '/hook') {
        const key = req.headers['idempotency-key'];
        if (!key || !JSON.parse(data).submission) return send(400);
        const retry = existsSync('hooks');
        appendFileSync('hooks',key + '\n');
        return send(retry ? 200 : 429);
    }
    const brevo = req.headers.host === 'api.brevo.com';
    if (req.headers[brevo ? 'api-key' : 'x-postmark-server-token'] !== 'test-api-key') return send(401);
    if (req.method === 'GET' && req.url === (brevo ? '/v3/account' : '/server')) return send(200);
    if (req.method === 'POST' && req.url === (brevo ? '/v3/smtp/email' : '/email')) {
        const payload = JSON.parse(data);
        if (payload.Subject === 'Hold provider acknowledgement') {
            appendFileSync('accepted-pending', 'accepted\n');
            // Simulate a provider accepting a message before the client loses its connection.
            const timeout = setTimeout(() => send(200,{MessageID:'held',ErrorCode:0}),10000);
            res.once('close', () => clearTimeout(timeout));
            return;
        }
        if (payload.Subject === 'A scheduled reply') {
            const header = payload.Headers?.find(item => item.Name === 'Message-ID');
            if (!header) return send(400);
            appendFileSync('message-id',header.Value);
        }
        if (brevo ? payload.to[0].email : payload.To) return send(brevo ? 201 : 200,brevo
            ? {messageId:'<test@example.invalid>'} : {MessageID:'test-message',ErrorCode:0});
    }
    send(400);
});

const folders = new Set(['INBOX']);
let seen = false;
let moved = false;
const imap = tls(credentials, socket => {
    let readOnly = false;
    socket.on('error',() => socket.destroy());
    const write = text => socket.write(text + '\r\n');
    write('* OK IMAP fixture');
    const commands = createInterface({input:socket,crlfDelay:Infinity});
    // cURL can disconnect before the final LOGOUT reply drains. Readline forwards the socket error.
    commands.on('error',error => {
        if (!['EPIPE','ECONNRESET'].includes(error.code)) throw error;
        commands.close();
    });
    commands.on('line',line => {
        const [,tag,cmd] = line.match(/^(\S+) (.*)$/);
        const validity = existsSync('reset') ? '2' : '1';
        if (cmd === 'CAPABILITY') write('* CAPABILITY IMAP4rev1');
        else if (cmd.startsWith('LOGIN ')) {
            if (!cmd.includes('fixture-password')) return write(tag + ' NO login');
        } else if (cmd.startsWith('LIST ')) {
            for (const folder of folders) write('* LIST (' + (folder === 'Trash' ? '\\Trash' : '') + ') "/" "' + folder + '"');
        } else if (cmd.startsWith('CREATE ')) folders.add(cmd.split('"')[1]);
        else if (cmd.startsWith('RENAME ')) {
            folders.delete(cmd.split('"')[1]);
            folders.add(cmd.split('"')[3]);
        } else if (cmd.startsWith('STATUS ')) write('* STATUS INBOX (UIDVALIDITY ' + validity + ')');
        else if (/^(SELECT|EXAMINE) /.test(cmd)) {
            readOnly = cmd.startsWith('EXAMINE');
            write('* 1 EXISTS');
            write('* OK [UIDVALIDITY ' + validity + '] valid');
        } else if (cmd.startsWith('UID SEARCH ')) {
            if (existsSync('interrupt')) return socket.destroy();
            write('* SEARCH' + (moved || (seen && cmd.includes('UNSEEN')) ? '' : ' 42'));
        } else if (cmd === 'UID MOVE 42 "Trash"' && !readOnly && folders.has('Trash')) {
            moved = true;
        } else if (cmd.startsWith('UID FETCH 42 ')) {
            const header = cmd.includes('[HEADER]');
            const content = 'Subject: Service request\r\nFrom: alex@example.invalid\r\nMessage-ID: <reply@example.invalid>\r\nIn-Reply-To: <parent@example.invalid>\r\n\r\n' + (header ? '' : 'Test body\r\n');
            if (!readOnly && !cmd.includes('PEEK')) seen = true;
            write('* 1 FETCH (UID 42 BODY[' + (header ? 'HEADER' : '') + '] {' + Buffer.byteLength(content) + '}');
            write(content + ')');
        } else if (cmd.startsWith('UID STORE 42 ') && !readOnly) {
            seen = cmd.includes('+FLAGS');
        } else if (cmd === 'LOGOUT') write('* BYE');
        else return write(tag + ' BAD unsupported');
        write(tag + ' OK done');
    });
});
const ports = {};
for (const [name,server] of Object.entries({smtp,imap,web})) {
    await new Promise(resolve => server.listen(0,'127.0.0.1',resolve));
    ports[name] = (server.server ?? server).address().port;
}
console.log(JSON.stringify(ports));
process.stdin.resume();
process.stdin.on('end',() => process.exit(0));
