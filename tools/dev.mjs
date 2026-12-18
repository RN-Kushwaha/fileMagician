/**
 * Watch browser assets and start a loopback development server after the first build.
 * Generate temporary credentials only when both login settings are absent.
 */
import { execFileSync, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { build } from 'vite';

const env = { ...process.env };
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

if (!env.FILEMAGICIAN_EMAIL && !env.FILEMAGICIAN_PASSWORD_HASH) {
    const password = randomBytes(16).toString('hex');
    env.FILEMAGICIAN_EMAIL = 'dev@example.test';
    env.FILEMAGICIAN_PASSWORD_HASH = execFileSync('php', [
        '-r', 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);',
    ], { input: password, encoding: 'utf8' });
    console.log('Local login:', env.FILEMAGICIAN_EMAIL, '\nLocal password:', password);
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

    const args = ['-S', '127.0.0.1:' + port, '-t', 'public', 'tools/dev-router.php'];
    server = spawn('php', args, { env, stdio: 'inherit' });
    server.on('error', error => {
        console.error(error.message);
        stop(1);
    });
    server.on('exit', code => stop(code ?? 1));
});
