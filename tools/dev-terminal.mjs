/**
 * Give signed-in loopback browser sessions a local pseudo-terminal on demand.
 * This process and its dependencies are excluded from shared-hosting releases.
 */
import { createServer } from 'node:http';
import { spawn } from 'node-pty';
import { WebSocket, WebSocketServer } from 'ws';
import { chmod, stat } from 'node:fs/promises';
import { userInfo } from 'node:os';

export async function startTerminal(devPort, secret) {
    // npm ci --ignore-scripts leaves the prebuilt macOS helper without execute permission.
    if (process.platform === 'darwin') {
        const helper = new URL('../node_modules/node-pty/prebuilds/darwin-' + process.arch + '/spawn-helper', import.meta.url);
        const info = await stat(helper).catch(error => { if (error.code !== 'ENOENT') throw error; });
        if (info && !(info.mode & 0o100)) await chmod(helper, info.mode | 0o100);
    }

    const origin = 'http://127.0.0.1:' + devPort;
    const shell = process.platform === 'win32' ? (process.env.ComSpec || 'cmd.exe') : (process.env.SHELL || userInfo().shell || '/bin/sh');
    const env = Object.fromEntries(Object.entries(process.env).filter(([name]) => !name.startsWith('FILEMAGICIAN_')));
    const server = createServer((req, res) => res.writeHead(404).end());
    const sockets = new WebSocketServer({ noServer: true, maxPayload: 64 * 1024, perMessageDeflate: false });
    const dimensions = ({cols, rows}) => Number.isInteger(cols) && cols >= 2 && cols <= 1000
        && Number.isInteger(rows) && rows >= 1 && rows <= 500;

    sockets.on('connection', (socket, request) => {
        let terminal, token, active = false, started = false, alive = true, inputSeen = false, checking = false;
        const timeout = setTimeout(() => socket.close(1008, 'Sign in again to open a shell.'), 5000);
        const ping = setInterval(async () => {
            if (!alive) return socket.terminate();
            alive = false;
            if (socket.readyState !== WebSocket.OPEN) return;
            socket.ping();
            if (!active || checking) return;
            checking = true;
            try {
                await authorize(inputSeen);
            } catch {
                socket.close(1008, 'Session expired. Sign in again to reconnect.');
            } finally {
                checking = false;
            }
        }, 15000);
        socket.on('pong', () => { alive = true; });
        socket.on('error', () => socket.terminate());
        socket.on('close', () => {
            active = false;
            clearTimeout(timeout);
            clearInterval(ping);
            terminal?.kill();
        });

        async function authorize(renew) {
            inputSeen = false;
            const response = await fetch(origin + '/_dev/terminal-auth', {
                method: 'POST', redirect: 'error', signal: AbortSignal.timeout(4000),
                headers: {
                    'Cookie': request.headers.cookie || '',
                    'X-CSRF-Token': token,
                    'X-FileMagician-Bridge': secret,
                    'X-FileMagician-Renew': renew ? '1' : '0',
                },
            });
            if (!response.ok) throw new Error('Authorization failed');
            return await response.json();
        }

        socket.on('message', async (data, binary) => {
            try {
                if (binary) return socket.close(1003, 'Text messages only.');
                const message = JSON.parse(data.toString());
                switch (message?.type) {
                    case 'start': {
                        if (started || !dimensions(message) || !/^[a-f0-9]{64}$/.test(message.token ?? '')) break;
                        started = true;
                        token = message.token;
                        const { directory } = await authorize(true);
                        if (socket.readyState !== WebSocket.OPEN) return;
                        terminal = spawn(shell, [], {
                            cwd: directory, env, name: 'xterm-256color', cols: message.cols, rows: message.rows,
                        });
                        active = true;
                        clearTimeout(timeout);
                        terminal.onExit(({exitCode}) => {
                            terminal = undefined;
                            active = false;
                            socket.close(1000, 'Shell exited (' + exitCode + ').');
                        });
                        socket.send(JSON.stringify({type:'ready'}));
                        terminal.onData(output => {
                            if (socket.readyState !== WebSocket.OPEN) return;
                            if (socket.bufferedAmount > 4 * 1024 * 1024) return socket.close(1009, 'Terminal output limit exceeded.');
                            socket.send(JSON.stringify({type:'output',text:output}));
                        });
                        return;
                    }
                    case 'input':
                        if (!active || typeof message.text !== 'string') break;
                        inputSeen = true;
                        terminal.write(message.text);
                        return;
                    case 'resize':
                        if (!active || !dimensions(message)) break;
                        terminal.resize(message.cols, message.rows);
                        return;
                }
                socket.close(1008, 'Invalid terminal message.');
            } catch (error) {
                if (error.message !== 'Authorization failed') console.error('Local terminal:', error.message);
                socket.close(1008, 'Could not open the shell. Check your login and the development server log.');
            }
        });
    });

    server.on('upgrade', (request, socket, head) => {
        if (request.url !== '/terminal' || request.socket.remoteAddress !== '127.0.0.1'
            || request.headers.host !== '127.0.0.1:' + server.address().port
            || request.headers.origin !== origin || !request.headers.cookie || sockets.clients.size >= 16) {
            socket.end('HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n');
            return;
        }
        sockets.handleUpgrade(request, socket, head, client => sockets.emit('connection', client, request));
    });

    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(0, '127.0.0.1', resolve);
    });
    return {
        port: server.address().port,
        close() {
            for (const socket of sockets.clients) socket.terminate();
            sockets.close();
            server.close();
        },
    };
}
