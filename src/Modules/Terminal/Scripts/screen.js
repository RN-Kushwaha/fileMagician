/**
 * One xterm instance owns both the cursor and its line editor. Only this module
 * emits ANSI escapes. Sanitize paths, pasted input and file output as plain text.
 */
import { Terminal } from '@xterm/xterm';
import { FitAddon } from '@xterm/addon-fit';
import terminalCss from '@xterm/xterm/css/xterm.css?inline';

// Load the vendor rules once with the lazy terminal, before measuring the first pane.
const terminalStyles = new CSSStyleSheet();
terminalStyles.replaceSync(terminalCss);
document.adoptedStyleSheets.push(terminalStyles);

const clean = text => text.replace(/\r\n?/g,'\n').replace(/[\x00-\x08\x0b-\x1f\x7f-\x9f]/g,'�');
const segmenter = new Intl.Segmenter(undefined,{granularity:'grapheme'});
const chars = text => Array.from(segmenter.segment(text), item => item.segment);
const cells = ch => /[\u1100-\u115f\u2e80-\ua4cf\uac00-\ud7a3\uf900-\ufaff\uff01-\uff60]/u.test(ch) ? 2 : 1;
const paint = (text, code) => '\x1b[' + code + 'm' + clean(text) + '\x1b[0m';

function colors() {
    const dark = document.documentElement.dataset.mode === 'dark';
    const style = getComputedStyle(document.documentElement);
    const accent = style.getPropertyValue('--accent').trim();
    return {
        background: style.getPropertyValue('--surface').trim(),
        foreground: style.getPropertyValue('--ink').trim(),
        cursor: accent, cursorAccent: style.getPropertyValue('--surface').trim(),
        selectionBackground: dark ? '#698ee955' : '#6b86cb44',
        brightRed: dark ? '#ff929b' : '#b4233c', brightGreen: dark ? '#6eddac' : '#04734b',
        brightBlue: dark ? '#80b6ff' : '#235abe', brightCyan: dark ? '#7edeea' : '#007484',
        brightYellow: dark ? '#ffd277' : '#925304', brightMagenta: accent
    };
}

function terminalView(element, label, fontSize) {
    const terminal = new Terminal({
        convertEol:true, scrollback:3000, fontSize, lineHeight:1.22, cursorBlink:true,
        fontFamily:'"SFMono-Regular", Menlo, Consolas, "Liberation Mono", monospace',
        theme:colors(), cursorStyle:'block', macOptionIsMeta:true, scrollOnUserInput:true
    });
    const fit = new FitAddon();
    terminal.loadAddon(fit);
    terminal.open(element);
    terminal.textarea.setAttribute('aria-label',label);
    const resize = () => {
        if (element.clientWidth >= 40 && element.clientHeight >= 24) fit.fit();
    };
    const observer = new ResizeObserver(resize);
    observer.observe(element);
    const theme = () => { terminal.options.theme = colors(); };
    window.addEventListener('appearancechange',theme);
    resize();
    return {
        terminal, resize,
        setFontSize(size) {
            terminal.options.fontSize = size;
            resize();
        },
        dispose() {
            observer.disconnect();
            window.removeEventListener('appearancechange',theme);
            terminal.dispose();
        },
    };
}

export function screen(element, workspace, close, fontSize) {
    const view = terminalView(element, 'Workspace terminal input', fontSize);
    const {terminal} = view;
    const history = [];
    let line = [], pos = 0, index = 0, draft = '', killed = '', search, matches;
    let busy = false, disposed = false;
    const write = text => { if (!disposed) terminal.write(text); };
    const print = (text, color = 0) => write(paint(text,color) + '\r\n');
    const clear = () => write('\x1b[2J\x1b[3J\x1b[H');
    const prompt = path => paint(path, '1;95') + paint(' ❯ ', '1;92');
    const current = () => line.join('');
    function replace(text) {
        line = chars(text).slice(0,2048);
        pos = line.length;
    }

    // Keep the caret visible in narrow panes and retain the full command for
    // submission and history, even when the prompt needs horizontal scrolling.
    function redraw() {
        if (busy || disposed) return;
        const limit = Math.max(1,Math.floor(terminal.cols / 3));
        const path = search ? 'search' : workspace.path;
        const prefix = path.length <= limit ? path : limit <= 1 ? '…' : '…' + path.slice(1-limit);
        const lead = chars(prefix).reduce((n,c) => n+cells(c),3);
        const room = Math.max(1,terminal.cols-lead-2);
        let left = pos, before = 0;
        while (left && before + cells(line[left-1]) <= room) before += cells(line[--left]);
        let end = pos, used = before;
        while (end < line.length && used + cells(line[end]) <= room) used += cells(line[end++]);
        const text = clean(line.slice(left,end).join(''));
        write('\r\x1b[2K' + prompt(prefix) + text + '\x1b[' + (lead + before + 1) + 'G');
    }
    terminal.onResize(redraw);

    async function submit() {
        const text = current();
        write('\r\x1b[2K' + prompt(workspace.path) + clean(text) + '\r\n');
        if (text.trim() && history.at(-1) !== text) history.push(text);
        if (history.length > 200) history.shift();
        index = history.length;
        draft = '';
        replace('');
        busy = true;
        element.setAttribute('aria-busy','true');
        try {
            if (text.trim() === 'exit') close();
            else if (text.trim()) await workspace.run(text.trim(),print,clear);
        } catch (error) { print(error.message,91); }
        finally {
            busy = false;
            element.setAttribute('aria-busy','false');
            redraw();
        }
    }
    function recall(direction) {
        if (index === history.length) draft = current();
        index = Math.min(history.length,Math.max(0,index + direction));
        replace(history[index] ?? draft);
    }
    function reverse() {
        search ??= {query:current(), next:history.length};
        while (search.next > 0) {
            const entry = history[--search.next];
            if (entry.includes(search.query)) { replace(entry); break; }
        }
    }
    async function complete(backward) {
        if (!matches) {
            const original = current();
            const list = await workspace.complete(original);
            if (original !== current() || disposed || busy || !list.length) return;
            matches = {list, index:backward ? 0 : -1};
        }
        const {list,index} = matches;
        matches.index = (index + (backward ? -1 : 1) + list.length) % list.length;
        replace(list[matches.index]);
        redraw();
    }
    function previousWord() {
        let i = pos;
        while (i && /\s/.test(line[i-1])) --i;
        while (i && !/\s/.test(line[i-1])) --i;
        return i;
    }
    function nextWord() {
        let i = pos;
        while (i < line.length && /\s/.test(line[i])) ++i;
        while (i < line.length && !/\s/.test(line[i])) ++i;
        return i;
    }
    function insert(text) {
        const data = chars(clean(text.slice(0,8192)).replace(/[\n\t]/g,' ')).slice(0,2048-line.length);
        line.splice(pos,0,...data);
        pos += data.length;
    }

    terminal.onData(data => {
        if (busy || disposed) return;
        if (data === '\t' || data === '\x1b[Z') {
            complete(data !== '\t').catch(() => write('\x07'));
            return;
        }
        matches = null;
        if (data !== '\x12') search = null;
        switch (data) {
            case '\r': return void submit();
            case '\x03':
                write('\r\x1b[2K' + prompt(workspace.path) + clean(current()) + '^C\r\n');
                index = history.length;
                replace('');
                break;
            case '\x04': if (!line.length) return close(); line.splice(pos,1); break;
            case '\x1b[3~': line.splice(pos,1); break;
            case '\x08': case '\x7f': if (pos) line.splice(--pos,1); break;
            case '\x1b[D': case '\x02': pos = Math.max(0,pos-1); break;
            case '\x1b[C': case '\x06': pos = Math.min(line.length,pos+1); break;
            case '\x1b[A': case '\x10': recall(-1); break;
            case '\x1b[B': case '\x0e': recall(1); break;
            case '\x1b[H': case '\x1b[1~': case '\x01': pos = 0; break;
            case '\x1b[F': case '\x1b[4~': case '\x05': pos = line.length; break;
            case '\x1bb': case '\x1b[1;5D': case '\x1b[1;3D': pos = previousWord(); break;
            case '\x1bf': case '\x1b[1;5C': case '\x1b[1;3C': pos = nextWord(); break;
            case '\x17': case '\x1b\x7f': {
                const start = previousWord();
                killed = line.splice(start,pos-start).join('');
                pos = start;
                break;
            }
            case '\x15': killed = line.splice(0,pos).join(''); pos = 0; break;
            case '\x0b': killed = line.splice(pos).join(''); break;
            case '\x19': insert(killed); break;
            case '\x12': reverse(); break;
            case '\x0c': clear(); break;
            case '\x14':
                if (line.length > 1 && pos > 0) {
                    pos = Math.min(pos+1,line.length);
                    line.splice(pos-2,2,line[pos-1],line[pos-2]);
                }
                break;
            default:
                if (data.startsWith('\x1b[200~') && data.endsWith('\x1b[201~')) insert(data.slice(6,-6));
                else if (data >= ' ') insert(data);
                else return;
        }
        redraw();
    });
    terminal.attachCustomKeyEventHandler(event => {
        if (event.type !== 'keydown') return true;
        const key = event.key.toLowerCase();
        if (key === 'c' && (event.ctrlKey || event.metaKey) && terminal.hasSelection()) {
            if (navigator.clipboard?.writeText) {
                event.preventDefault();
                navigator.clipboard.writeText(terminal.getSelection()).catch(() => {});
            }
            return false;
        }
        if (key === 'v' && event.ctrlKey && event.shiftKey && navigator.clipboard?.readText) {
            event.preventDefault();
            navigator.clipboard.readText().then(text => { if (!disposed) terminal.paste(text); }).catch(() => {});
            return false;
        }
        if (key === 'k' && event.metaKey) { event.preventDefault(); clear(); redraw(); return false; }
        return !(event.metaKey && key === 'v');
    });

    write('\x1b[?2004h');
    print('Workspace · type help for commands',96);
    redraw();
    return {
        focus() { view.resize(); terminal.focus(); },
        setFontSize: view.setFontSize,
        redraw,
        dispose() {
            disposed = true;
            view.dispose();
        }
    };
}

/** Connect xterm directly to a development PTY, including raw keys and window sizes. */
export function systemScreen(element, port, csrf, fontSize) {
    const view = terminalView(element, 'System terminal input', fontSize);
    const {terminal} = view;
    let socket;
    let ready = false;
    function send(message) {
        if (socket?.readyState === WebSocket.OPEN) socket.send(JSON.stringify(message));
    }
    function connect() {
        if (socket) return;
        terminal.reset();
        terminal.writeln('Connecting to local shell…');
        const connection = socket = new WebSocket('ws://127.0.0.1:' + port + '/terminal');
        connection.onopen = () => {
            terminal.write('\x1b[2J\x1b[H');
            send({type:'start',token:csrf,cols:terminal.cols,rows:terminal.rows});
        };
        connection.onmessage = event => {
            const message = JSON.parse(event.data);
            if (message.type === 'ready') {
                ready = true;
                sendSize();
            } else if (message.type === 'output') terminal.write(message.text);
        };
        connection.onclose = event => {
            if (socket !== connection) return;
            socket = undefined;
            ready = false;
            terminal.writeln('\r\n' + (event.reason || 'Local terminal disconnected. Check that make dev is running.'));
            terminal.writeln('Press Enter to reconnect.');
        };
    }
    function disconnect() {
        if (!socket) return;
        const connection = socket;
        socket = undefined;
        ready = false;
        connection.onopen = connection.onmessage = connection.onclose = null;
        connection.close();
    }
    function sendSize() {
        if (ready) send({type:'resize',cols:terminal.cols,rows:terminal.rows});
    }
    terminal.onResize(sendSize);
    terminal.onData(text => {
        if (!socket && text === '\r') connect();
        else if (ready) {
            // Keep large pastes within the WebSocket limit and preserve Unicode pairs.
            let offset = 0;
            while (offset < text.length) {
                let end = Math.min(offset + 8000, text.length);
                if (end < text.length && /[\uDC00-\uDFFF]/.test(text[end])) end--;
                send({type:'input',text:text.slice(offset, end)});
                offset = end;
            }
        }
    });
    window.addEventListener('pagehide',disconnect);
    window.addEventListener('pageshow',connect);
    connect();
    return {
        focus() { view.resize(); terminal.focus(); },
        setFontSize: view.setFontSize,
        dispose() {
            window.removeEventListener('pagehide',disconnect);
            window.removeEventListener('pageshow',connect);
            disconnect();
            view.dispose();
        },
    };
}
