import { routeUrl } from '../../../Shared/Scripts/routes.js';
/** Resolve commands within one pane's private working directory using the file API. */
import { request, mutate } from '../../../Shared/Scripts/api.js';
import { refreshTree } from '../../Files/Scripts/tree.ts';

function split(id) {
    if (id === '/') throw new Error('Specify a file or directory name.');
    const parts = id.split('/');
    const text = parts.pop();
    return {parent: parts.join('/') || '/', text};
}

const absolute = id => id === '/' ? '/' : '/' + id;
const read = (operation, id) => request(routeUrl('files', {operation, id}));
const usage = 'pwd  ls [-la] [path]  cd [path]  cat file  open file  mkdir folder  touch file  cp source target  mv source target  clear\nQuote paths containing spaces. Use the host terminal for system commands.';

export function workspace(initial, open, refresh, provider) {
    let cwd = initial;
    function resolve(path) {
        const parts = path.startsWith('/') || cwd === '/' ? [] : cwd.split('/');
        for (const part of path.split('/')) {
            if (!part || part === '.') continue;
            if (part === '..') parts.pop();
            else parts.push(part);
        }
        return parts.join('/') || '/';
    }
    async function run(line, print, clear) {
        const [command, ...args] = line.match(/"[^"]*"|'[^']*'|\S+/g).map(word => word.replace(/^(['"])(.*)\1$/, '$2'));
        if (command === 'help') {
            print('Workspace commands',96);
            print(usage);
            return print('Tab completes commands and paths. Type exit to close this pane.',93);
        }
        if (command === 'clear') return clear();
        if (['git','npm','composer','php','ssh','node','bash','sudo'].includes(command)) {
            throw new Error(command + ' requires a shell. ' + (provider ? 'Select System and sign in.' : 'Use your hosting terminal or configure a System provider.'));
        }
        if (command === 'pwd') return print(absolute(cwd));
        let long = false;
        if (command === 'ls') {
            while (args.length && /^-[alh1]+$/.test(args[0])) long = args.shift().includes('l') || long;
            if (args[0] === '--') args.shift();
        }
        const id = resolve(args[0] ?? (command === 'cd' ? '/' : '.'));
        try {
            if (['ls','cd'].includes(command) && args.length <= 1) {
                const entries = await read('get_node', id);
                if (command === 'cd') { cwd = id; return print(absolute(cwd)); }
                if (!entries.length) return print('(empty folder)');
                const sizes = new Map();
                if (long) {
                    const {files} = await request(routeUrl('uploads', {directory:id}));
                    for (const file of files) sizes.set(file.id, file.size + ' B');
                }
                for (const node of entries) {
                    const details = long ? (sizes.get(node.id) || 'dir').padStart(12) + '  ' : '';
                    const folder = node.type !== 'file';
                    print(details + node.text + (folder ? '/' : ''), folder ? 94 : 0);
                }
                return;
            }
            if (command === 'cat' && args.length === 1) {
                const file = await read('get_content', id);
                if (!file.editable) throw new Error('Choose a text file.');
                const bytes = Uint8Array.from(atob(file.content.slice(0, 65536)), c => c.charCodeAt(0));
                return print((new TextDecoder().decode(bytes) || '(empty file)') + (file.content.length > 65536 ? '\n… truncated' : ''));
            }
            if (command === 'open' && args.length === 1) {
                await open(id === '/' ? {id, type:'default'} : {id, type: 'file', ...split(id)});
                return print('Opened ' + absolute(id));
            }
            if (['mkdir','touch'].includes(command) && args.length === 1) {
                const {parent, text} = split(id);
                await mutate('create_node', {id: parent, text, type: command === 'touch' ? 'file' : 'default'});
            } else if (['cp','mv'].includes(command) && args.length === 2) {
                const target = split(resolve(args[1]));
                await mutate(command === 'cp' ? 'copy_node' : 'move_node', {id, ...target});
            } else throw new Error(command + ' · Unknown command or arguments. Type help for available commands.');
            print(['mkdir','touch'].includes(command) ? 'Created ' + absolute(id) :
                (command === 'cp' ? 'Copied to ' : 'Moved to ') + absolute(resolve(args[1])), 92);
            await refreshTree();
            refresh();
        } catch (error) { throw new Error(command + ' ' + absolute(id) + ' · ' + error.message); }
    }

    async function complete(line) {
        if (!/\s/.test(line)) {
            return ['help','pwd','ls','cd','cat','open','mkdir','touch','cp','mv','clear'].filter(c => c.startsWith(line)).map(c => c + ' ');
        }
        const start = /(?:^|\s)("[^"]*|'[^']*|[^\s"']*)$/.exec(line)?.[1];
        if (start === undefined) return [];
        const prefix = line.slice(0,line.length-start.length);
        const path = start.replace(/^["']/, '');
        const dir = path.slice(0,path.lastIndexOf('/')+1);
        const name = path.slice(dir.length);
        const nodes = await read('get_node', resolve(dir || '.'));
        return nodes.filter(node => node.text.startsWith(name) && (!line.startsWith('cd ') || node.type !== 'file'))
            .map(node => {
                const result = dir + node.text + (node.type === 'file' ? '' : '/');
                return prefix + (/\s/.test(result) ? '"' + result + '"' : result);
            });
    }

    return {
        get directory() { return cwd; },
        get path() { return absolute(cwd); },
        moved({from,to}) {
            if (cwd !== from && !cwd.startsWith(from + '/')) return false;
            cwd = to ? to + cwd.slice(from.length) : '/';
            return true;
        },
        complete, run
    };
}
