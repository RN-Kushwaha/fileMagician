import { loadAce } from '../../Editor/Scripts/aceLoader.js';
import { byId, fail } from '../../../Shared/Scripts/api.js';

const words = 'SELECT FROM WHERE BY ORDER LIMIT OFFSET AS DISTINCT GROUP HAVING COUNT SUM MIN MAX AVG ROW_NUMBER RANK DENSE_RANK NTILE PERCENT_RANK CUME_DIST LAG LEAD FIRST_VALUE LAST_VALUE NTH_VALUE OVER PARTITION ROWS UNBOUNDED PRECEDING CURRENT ROW FOLLOWING WITH RECURSIVE UNION ALL BETWEEN IN OR LEFT INNER JOIN ON AND NOT LIKE IS NULL ASC DESC INSERT INTO VALUES UPDATE SET DELETE DEFAULT'.split(' ');

// Only reflow the workspace's SQL subset. Keep literal contents and operators intact.
export function formatSql(sql) {
    const tokens = sql.match(/:[a-zA-Z_][a-zA-Z_0-9]*|'(?:''|[^'])*'|"(?:""|[^"])*"|\x60(?:\x60\x60|[^\x60])*\x60|[\p{L}\p{N}_$]+|\s+|--|\/\*|./gu) || [];
    let result = '', space = '', previous = '', depth = 0;
    for (const token of tokens) {
        if (/^\s+$/.test(token)) {
            space = /\n/.test(token) ? '\n' : ' ';
            continue;
        }
        if (['--','/*','#',"'","\"",'\x60'].includes(token) || token.includes('\\') || token.includes('$')) {
            throw new Error('Format simple statements without comments, escape sequences or unfinished quotes.');
        }
        const upper = token.toUpperCase();
        const word = words.includes(upper) ? upper : token;
        const clause = ['SELECT','FROM','WHERE','GROUP','HAVING','ORDER','LIMIT','OFFSET','UNION','SET','VALUES','LEFT','INNER'].includes(word)
            || (word==='JOIN' && !['LEFT','INNER'].includes(previous));
        if (previous===';') space = '\n\n';
        else if (clause && !depth && previous!=='DELETE') space = '\n';
        else if (!depth && word==='AND') space = '\n  ';
        else if ([',',';',')'].includes(token) || previous==='(') space = '';
        else if (previous===',') space = ' ';
        if (token==='(') depth++;
        if (token===')' && --depth<0) throw new Error('Check the parentheses before formatting.');
        result += (result ? space : '') + word;
        previous = word;
        space = '';
    }
    if (depth) throw new Error('Check the parentheses before formatting.');
    return result;
}

function suggestions(profile, query) {
    const cache = new Map();
    const quote = ['sqlite','pgsql'].includes(profile?.driver) ? '"' : '\x60';
    const identifier = name => quote + name.replaceAll(quote,quote+quote) + quote;
    function columns(table) {
        if (!cache.has(table)) {
            if (cache.size>=12) cache.delete(cache.keys().next().value);
            cache.set(table,query('structure',{connection:profile.id,table}).then(data => data.columns).catch(() => {
                cache.delete(table);
                return [];
            }));
        }
        return cache.get(table);
    }
    return {
        triggerCharacters:['.'],
        async getCompletions(editor, session, pos, prefix, done) {
            const tables = profile?.tables || [];
            const before = session.getLine(pos.row).slice(0,pos.column-prefix.length);
            const qualifier = before.match(/([\w$]+)\.$/)?.[1]?.toLowerCase();
            const entries = [];
            const add = (caption, value, meta, score) => entries.push({caption,value,meta,score});
            if (!qualifier) {
                for (const keyword of words) add(keyword,keyword,'SQL',300);
                for (const table of tables) add(table,identifier(table),'table',500);
            }
            const sql = session.getValue();
            const offset = session.doc.positionToIndex(pos);
            const statement = sql.slice(sql.lastIndexOf(';',offset-1)+1).split(';',1)[0];
            const matches = statement.matchAll(/\b(?:FROM|JOIN|UPDATE|INTO)\s+("(?:""|[^"])+"|\x60(?:\x60\x60|[^\x60])+\x60|[\w$]+)(?:\s+(?:AS\s+)?(?!JOIN\b|LEFT\b|INNER\b|RIGHT\b)([\w$]+))?/gi);
            const sources = new Set();
            for (const [,raw,alias] of matches) {
                const table = raw.replace(/^["\x60]|["\x60]$/g,'').replaceAll(quote+quote,quote);
                if (qualifier && ![alias?.toLowerCase(), table.toLowerCase()].includes(qualifier)) continue;
                if (tables.includes(table)) sources.add(table);
                if (sources.size>=4) break;
            }
            await Promise.all([...sources].map(async table => {
                for (const col of await columns(table)) add(col.name,identifier(col.name),table+' · '+col.label,800);
            }));
            done(null, editor.session===session ? entries : []);
        }
    };
}

export function startSqlEditor(input, profile, query, execute) {
    const host = byId('dbSqlEditor');
    const toggle = byId('dbPlain');
    const suggest = byId('dbSuggest');
    const format = byId('dbFormat');
    const sessions = new WeakMap();
    let owner, editor, plain = false, loading = false;
    const focus = () => host.hidden ? input.focus() : editor.focus();
    function syncSelection() {
        if (host.hidden) return;
        const {start,end} = editor.getSelectionRange();
        const doc = editor.session.doc;
        input.setSelectionRange(doc.positionToIndex(start),doc.positionToIndex(end));
        input.dispatchEvent(new Event('select'));
    }
    function show(tab) {
        owner = tab;
        if (!editor) {
            if (!loading) void initialize();
            return;
        }
        const source = profile(tab.connection);
        host.hidden = true;
        editor.completer?.detach();
        editor.completers = [suggestions(source,query)];
        let session = sessions.get(tab);
        if (!session || session.getValue()!==input.value) {
            session = window.ace.createEditSession(input.value);
            session.setUseWorker(false);
            session.setUseWrapMode(true);
            sessions.set(tab,session);
        }
        session.setMode(source?.driver==='pgsql' ? 'ace/mode/pgsql' : 'ace/mode/sql');
        editor.setSession(session);
        host.hidden = plain;
        input.hidden = !plain;
        toggle.hidden = false;
        toggle.textContent = plain ? 'Code editor' : 'Plain text';
        suggest.hidden = plain;
        if (!plain) {
            editor.resize(true);
            syncSelection();
        }
    }
    async function initialize() {
        loading = true;
        try {
            const ace = await loadAce();
            const focused = document.activeElement===input;
            editor = ace.edit(host);
            host.style.padding = '0';
            editor.setOptions({enableBasicAutocompletion:true,enableLiveAutocompletion:true,showPrintMargin:false,
                fontSize:13,showFoldWidgets:false,placeholder:input.placeholder,enableSnippets:false});
            editor.textInput.getElement().setAttribute('aria-label','SQL query');
            const theme = () => editor.setTheme('ace/theme/' + (document.documentElement.dataset.mode==='dark' ? 'monokai' : 'eclipse'));
            theme();
            new MutationObserver(theme).observe(document.documentElement,{attributes:true,attributeFilter:['data-mode']});
            new ResizeObserver(() => editor.resize()).observe(host);
            editor.on('change', () => {
                if (host.hidden) return;
                input.value = editor.getValue();
                input.dispatchEvent(new Event('input'));
            });
            editor.on('changeSelection',syncSelection);
            host.addEventListener('keydown', event => {
                if (event.key!=='Enter' || !(event.ctrlKey || event.metaKey)) return;
                event.preventDefault();
                event.stopPropagation();
                execute(event.shiftKey);
            },true);
            show(owner);
            if (focused) focus();
        } catch (error) {
            input.hidden = false;
            host.hidden = toggle.hidden = suggest.hidden = true;
            editor = null;
            fail(error);
        } finally { loading = false; }
    }
    toggle.onclick = () => {
        plain = !plain;
        show(owner);
        focus();
    };
    suggest.onclick = () => {
        focus();
        editor.execCommand('startAutocomplete');
    };
    format.onclick = () => {
        try {
            if (host.hidden) {
                const {selectionStart:start,selectionEnd:end,value} = input;
                const selected = start!==end;
                input.setRangeText(formatSql(selected ? value.slice(start,end) : value),selected?start:0,selected?end:value.length,'end');
                input.dispatchEvent(new Event('input'));
            } else {
                const formatted = formatSql(editor.getSelectedText() || editor.getValue());
                if (editor.selection.isEmpty()) editor.selectAll();
                editor.insert(formatted);
            }
            focus();
        } catch (error) { fail(error); }
    };
    return {show,focus};
}
