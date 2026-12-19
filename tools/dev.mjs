/**
 * Watch browser assets and start a loopback development server after the first build.
 * Generate temporary credentials only when both login settings are absent.
 */
import { execFileSync, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { isAbsolute } from 'node:path';
import { createInterface } from 'node:readline';
import { build } from 'vite';

const env = { ...process.env };
env.FILEMAGICIAN_DEV_HOME = homedir();
delete env.FILEMAGICIAN_DEV_WORKSPACE;
const localConfig = new URL('../storage/dev.json', import.meta.url);
if (existsSync(localConfig)) {
    const config = JSON.parse(readFileSync(localConfig, 'utf8'));
    for (const [key, override, variable] of [
        ['workspace', 'FILEMAGICIAN_ROOT', 'FILEMAGICIAN_DEV_WORKSPACE'],
        ['state', 'FILEMAGICIAN_STATE', 'FILEMAGICIAN_STATE'],
    ]) {
        if (env[override] || config?.[key] === undefined) continue;
        const path = config[key];
        if (typeof path !== 'string' || !isAbsolute(path)) {
            throw new Error('Set an absolute path for "' + key + '" in storage/dev.json.');
        }
        env[variable] = path;
    }
}
const port = Number(env.FILEMAGICIAN_DEV_PORT || 8000);
if (!Number.isInteger(port) || port < 1024 || port > 65535) {
    throw new Error('FILEMAGICIAN_DEV_PORT must be between 1024 and 65535.');
}
env.FILEMAGICIAN_DEV_PORT = String(port);
delete env.FILEMAGICIAN_DEV_TERMINAL_PORT;
delete env.FILEMAGICIAN_DEV_TERMINAL_SECRET;
let terminal;
if (env.FILEMAGICIAN_DEV_TERMINAL !== '0') {
    try {
        const {startTerminal} = await import('./dev-terminal.mjs');
        const secret = randomBytes(32).toString('hex');
        terminal = await startTerminal(port, secret);
        env.FILEMAGICIAN_DEV_TERMINAL_PORT = String(terminal.port);
        env.FILEMAGICIAN_DEV_TERMINAL_SECRET = secret;
    } catch (error) {
        console.error('Local System terminal unavailable:', error.message);
    }
}

let temporaryPassword;
if (!env.FILEMAGICIAN_EMAIL && !env.FILEMAGICIAN_PASSWORD_HASH) {
    temporaryPassword = randomBytes(16).toString('hex');
    env.FILEMAGICIAN_EMAIL = 'dev@filemagician.com';
    env.FILEMAGICIAN_PASSWORD_HASH = execFileSync('php', [
        '-r', 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);',
    ], { input: temporaryPassword, encoding: 'utf8' });
} else if (!env.FILEMAGICIAN_EMAIL || !env.FILEMAGICIAN_PASSWORD_HASH) {
    console.error('Set both FILEMAGICIAN_EMAIL and FILEMAGICIAN_PASSWORD_HASH or unset both.');
    process.exit(1);
}

// Vite performs the initial build and keeps watching the same inputs.
let watcher;
let server;
let stopping = false;

function stop(code) {
    if (stopping) return;
    stopping = true;
    process.exitCode = code;
    server?.kill();
    terminal?.close();
    return watcher?.close();
}

process.on('SIGINT', () => stop(0));
process.on('SIGTERM', () => stop(0));
try {
    watcher = await build({ build: { watch: {} } });
} catch (error) {
    await stop(1);
    throw error;
}
watcher.on('event', event => {
    if (stopping || server) return;
    if (event.code === 'ERROR') return stop(1);
    if (event.code !== 'BUNDLE_END') return;

    const address = '127.0.0.1:' + port;
    const args = ['-S', address, '-t', 'public', 'tools/dev-router.php'];
    server = spawn('php', args, { env, stdio: ['inherit', 'inherit', 'pipe'] });
    // PHP emits the listening banner on stderr. Put the login details below the build output.
    const phpLog = createInterface({ input: server.stderr });
    let announced = false;
    phpLog.on('line', line => {
        console.error(line);
        if (announced || !line.includes('Development Server (http://' + address + ') started')) return;
        announced = true;
        console.error('\nLocal sign-in: http://' + address + '/login');
        console.error('Local email: ' + env.FILEMAGICIAN_EMAIL);
        console.error(temporaryPassword
            ? 'Local password: ' + temporaryPassword + '\n'
            : 'Local password: use the password for your configured FILEMAGICIAN_PASSWORD_HASH.\n');
        temporaryPassword = undefined;
    });
    server.on('error', error => {
        console.error(error.message);
        stop(1);
    });
    server.on('exit', code => stop(code ?? 1));
});
