/** Serve the packaged release with a disposable site, account and session directory. */
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const port = Number(process.env.FM_PREVIEW_PORT || 8080);
if (!Number.isInteger(port) || (port !== 0 && (port < 1024 || port > 65535))) {
    throw new Error('FM_PREVIEW_PORT must be 0 (automatic) or between 1024 and 65535.');
}

// Do not inherit configured accounts, projects or storage from the checkout or host.
const env = Object.fromEntries(Object.entries(process.env).filter(([key]) => !key.startsWith('FM_')));
delete env.PHP_CLI_SERVER_WORKERS;
const site = mkdtempSync(join(tmpdir(), 'filemagician-preview-'));
const root = join(site, 'public');
env.FM_STATE = join(site, 'state');
env.FM_SAVE_MODE = 'review';
env.FM_MAIL_MODE = 'capture';

try {
    // Use the same PHP ZIP extension as the release builder.
    execFileSync('php', ['-r', `
        $file = 'dist/fileMagician.zip';
        $zip = new ZipArchive();
        if (hash_file('sha256', $file) !== explode(' ', file_get_contents($file . '.sha256'))[0]
            || $zip->open($file, ZipArchive::RDONLY) !== true || !$zip->extractTo($argv[1])) {
            throw new RuntimeException('Could not verify and extract the release ZIP.');
        }
    `, root], { stdio: 'inherit' });

    console.log('After opening the preview, find the setup code in:', env.FM_STATE);
    console.log('Ctrl+C stops the preview and deletes its account and files.');
    const server = spawn('php', ['-d', 'session.save_path=' + site, '-S', 'localhost:' + port, '-t', root, 'tools/preview-router.php'],
        { env, stdio: 'inherit' });
    const stop = () => server.kill();
    process.on('SIGINT', stop);
    process.on('SIGTERM', stop);
    const [code, signal] = await once(server, 'exit');
    process.exitCode = code ?? (['SIGINT', 'SIGTERM'].includes(signal) ? 0 : 1);
} finally {
    rmSync(site, { recursive: true, force: true });
}
