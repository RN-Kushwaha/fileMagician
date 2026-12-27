/**
 * Watch browser assets and start a loopback development server after the first build.
 * Use browser account setup unless credentials are supplied in the environment.
 */
import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync, readFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { isAbsolute } from 'node:path';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';
import { build } from 'vite';

const env = { ...process.env };
const environmentAccount = 'FILEMAGICIAN_EMAIL' in env || 'FILEMAGICIAN_PASSWORD_HASH' in env;
if (environmentAccount && (!env.FILEMAGICIAN_EMAIL || !env.FILEMAGICIAN_PASSWORD_HASH)) {
    console.error('Set both FILEMAGICIAN_EMAIL and FILEMAGICIAN_PASSWORD_HASH or unset both.');
    process.exit(1);
}
env.FILEMAGICIAN_DEV_HOME = homedir();
delete env.FILEMAGICIAN_DEV_WORKSPACE;
const localConfig = new URL('../storage/dev.json', import.meta.url);
if (existsSync(localConfig)) {
    const config = JSON.parse(readFileSync(localConfig, 'utf8'));
    if (config?.tasks && !env.FILEMAGICIAN_DEV_TASKS) env.FILEMAGICIAN_DEV_TASKS = JSON.stringify(config.tasks);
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
const state = env.FILEMAGICIAN_STATE || fileURLToPath(new URL('../storage/state', import.meta.url));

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
        const login = 'http://' + address + '/login';
        console.error('\nLocal sign-in: ' + login);
        console.error('Private state: ' + state);
        if (!environmentAccount) {
            console.error('Use your existing account or create one on the first visit.\n');
            return;
        }
        console.error('Local email: ' + env.FILEMAGICIAN_EMAIL);
        console.error('Use the password for your configured FILEMAGICIAN_PASSWORD_HASH.\n');
    });
    server.on('error', error => {
        console.error(error.message);
        stop(1);
    });
    server.on('exit', code => stop(code ?? 1));
});
