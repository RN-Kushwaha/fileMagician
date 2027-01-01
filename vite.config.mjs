/**
 * Build minified browser entry points and the static files shipped in the ZIP.
 * Ace's pre-minified classic scripts use their own module loader. Group them
 * by language and keep validation workers independently addressable.
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import { globSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { gzipSync } from 'node:zlib';
import { readFile, writeFile } from 'node:fs/promises';
import { checkAssetBudgets } from './tools/asset-budgets.mjs';
import { defineConfig, parseAst } from 'vite';
import { minifySync } from 'rolldown/experimental';
import { languages, snippets, workers } from './src/Modules/Editor/Scripts/languages.js';

// Entry filenames are public URLs. Discovery is limited to trusted source directories.
const linkedEntries = new Set();
const entries = new Map([['style','src/Shared/Styles/style.scss']]);
for (const path of globSync(['src/Shared/Scripts/*.entry.js','src/Modules/*/Scripts/*.entry.js']).sort()) {
    const name = path.split(/[\\/]/).pop().replace(/(?:\.dev)?\.entry\.js$/, '');
    if (!/^[a-z][a-z0-9-]*$/.test(name) || entries.has(name)) throw new Error('Invalid or duplicate entry ' + name);
    entries.set(name,path);
}

// Preserve source order for existing overlapping selectors. Discovery is independent
// of these precedence hints, so new modules follow in stable alphabetical order.
const cascade = new Map([
    'Auth', 'Files', 'PageBuilder', 'Mail', 'Uploads', 'Editor',
    'Documents', 'Images', 'Activity', 'Database', 'SourceControl', 'Terminal',
].map((name, position) => [name, position]));

function moduleStyles() {
    const rank = name => cascade.get(name) ?? cascade.size;
    return globSync('src/Modules/*/Styles/index.scss')
        .map(path => path.split(/[\\/]/)[2])
        .sort((a, b) => rank(a) - rank(b) || a.localeCompare(b, 'en'))
        .map(name => {
            if (!/^[A-Za-z][A-Za-z0-9_-]*$/.test(name)) throw new Error('Invalid style module ' + name);
            return `@use '../../Modules/${name}/Styles/index' as feature-${name};`;
        }).join('\n');
}

const aceRoot = 'node_modules/ace-builds/src-min-noconflict';

// Prebuilt mode files repeat entire dependency definitions. Only remove exact
// duplicates within a single pack, preserving every other expression in order.
function deduplicateModes(source, seen) {
    const ranges = [];
    for (const {expression} of parseAst(source).body) {
        if (!expression) continue;
        for (const call of expression.expressions ?? [expression]) {
            if (call.type !== 'CallExpression' || source.slice(call.callee.start,call.callee.end) !== 'ace.define') continue;
            const definition = source.slice(call.start,call.end);
            if (seen.has(definition)) ranges.push(call);
            seen.add(definition);
        }
    }
    for (const {start,end} of ranges.reverse()) source = source.slice(0,start) + '0' + source.slice(end);
    return source;
}

async function aceBundle(modules) {
    const scripts = await Promise.all(modules.map(name => readFile(`${aceRoot}/${name}.js`, 'utf8')));
    const seen = new Set();
    return scripts.map((script,i) => modules[i].startsWith('mode-') ? deduplicateModes(script,seen) : script).join('\n;\n');
}

export default defineConfig({
    base: './',
    publicDir: false,
    build: {
        outDir: 'public/assets',
        emptyOutDir: true,
        minify: true,
        cssMinify: true,
        // Match the browser floor set by the native popovers used throughout the UI.
        cssTarget: ['chrome114', 'edge114', 'firefox125', 'safari17'],
        rolldownOptions: {
            input: Object.fromEntries(entries),
            output: {
                entryFileNames: ({name}) => linkedEntries.has(name) ? 'js/fm-[name].[hash:16].js' : 'js/[name].js',
                chunkFileNames: chunk => chunk.name.startsWith('icons~')
                    ? 'js/fm-icons.[hash:16].js' : 'js/fm-[name].[hash:16].js',
                hashCharacters: 'hex',
                codeSplitting: { includeDependenciesRecursively: false, groups: [
                    // Every page loads appearance. Keep its shared icons out of optional tool chunks.
                    { name: 'appearance-icons', priority: 10, test: /[/\\]lucide[/\\].*[/\\]icons[/\\](sun|moon|palette|check|save|download|undo-2|redo-2|panel-right|eye|eye-off|folder-closed|file-text|code-xml|shield-check|mail|lock-keyhole|git-fork|arrow-right|x)\.m?js$/ },
                    { name: 'icons', test: /[/\\]node_modules[/\\]lucide[/\\]/, entriesAware: true, entriesAwareMergeThreshold: 8000 },
                    { name: 'builder-runtime', test: /[/\\]PageBuilder[/\\]Scripts[/\\][^/\\]+[/\\](motion|media|navigation|imageStyle|siteFeatures|formDelivery|previewNavigation)\.js$/ },
                    { name: 'design-library', test: /[/\\]Images[/\\]Scripts[/\\]library[/\\](catalog|extendedIcons|iconCollections|shapeCollections|libraryStore)\.js$/ },
                    { name: 'ace-loader', test: /virtual:ace-assets|[/\\]Editor[/\\]Scripts[/\\](aceLoader|languages)\.js$/ },
                    // Group small utilities used together on workspace screens.
                    { name: 'preferences', test: /[/\\]Shared[/\\]Scripts[/\\]preferences\.js$/ },
                    { name: 'actions', test: /[/\\]Shared[/\\]Scripts[/\\](toast|clipboard|download)\.js$/ },
                    // Keep launchers with the workspace and let dynamic imports split out the tool code.
                    { name: 'workspace', test: /[/\\](Shared[/\\]Scripts[/\\](api|shared|panels|sidebarResize|lazyAction)|Notes[/\\]Scripts[/\\]project-notes)\.js$/ },
                    { name: 'editorSidebars', test: /[/\\]Shared[/\\]Scripts[/\\]editorSidebars\.js$/ },
                    { name: 'workspace-picker', test: /[/\\]Settings[/\\]Scripts[/\\]workspace-picker\.js$/ },
                ] },
                assetFileNames: 'css/[name][extname]',
            },
        },
    },
    plugins: [{
        name: 'module-styles',
        enforce: 'pre',
        transform(source, id) {
            if (id !== resolve(entries.get('style'))) return;
            return source.replace('// @module-styles', moduleStyles());
        },
    }, {
        name: 'release-assets',
        async writeBundle({dir}, bundle) {
            // Package exactly the files produced by this build, excluding stale files and local additions.
            const assets = {};
            const sizes = {}, gzipSizes = {};
            const development = new Set(Object.values(bundle)
                .filter(item => item.type === 'chunk' && item.isEntry && item.facadeModuleId?.endsWith('.dev.entry.js'))
                .map(item => item.fileName));
            for (const name of Object.keys(bundle).sort()) {
                if (development.has(name)) continue;
                const item = bundle[name];
                if (item.type === 'chunk' && [...item.imports, ...item.dynamicImports].some(path => development.has(path))) {
                    throw new Error('Production chunk imports a development entry: ' + name);
                }
                // The PHP packager fingerprints entries. Only already hashed
                // chunks may be referenced by static or dynamic JS imports.
                if (item.type === 'chunk') {
                    for (const path of [...item.imports,...item.dynamicImports]) {
                        if (!bundle[path] || !/\.[a-f0-9]{16}\.js$/.test(path)) {
                            throw new Error('Unversioned dependency of ' + name + ': ' + path);
                        }
                    }
                }
                const bytes = await readFile(resolve(dir,name));
                sizes[name] = bytes.length;
                gzipSizes[name] = gzipSync(bytes).length;
                assets[name] = createHash('sha256').update(bytes).digest('hex');
            }
            const metrics = checkAssetBudgets(bundle, sizes, gzipSizes);
            if (process.env.FM_BENCHMARK) console.log(JSON.stringify(metrics));
            await writeFile(resolve(dir,'.build.json'),JSON.stringify(assets));
        },
    }, {
        name: 'form-receiver',
        resolveId(id) {
            if (id === 'virtual:form-receiver') return '\0' + id;
        },
        load(id) {
            if (id !== '\0virtual:form-receiver') return;
            const { receiver, license, inputs } = JSON.parse(execFileSync('php', ['tools/form-receiver.php'], {
                encoding: 'utf8', maxBuffer: 4 * 1024 * 1024,
            }));
            for (const file of inputs) this.addWatchFile(resolve(file));
            // The standalone PHP program is only needed when exporting a site with forms.
            const compressed = gzipSync(receiver, {level:9}).toString('base64');
            return 'export const receiverGzip = ' + JSON.stringify(compressed) + ', license = ' + JSON.stringify(license) + ';';
        },
    }, {
        // Reference another entry without executing it. Rolldown links its final
        // URL relative to the importing module and fingerprints dependents.
        name: 'entry-urls',
        resolveId(id, importer) {
            // Inline the URL in each consumer instead of fetching a tiny shared URL module.
            if (id.startsWith('virtual:entry-url/')) return '\0' + id + '?' + importer;
        },
        load(id) {
            const prefix = '\0virtual:entry-url/';
            if (!id.startsWith(prefix)) return;
            const name = id.slice(prefix.length).split('?')[0];
            const file = entries.get(name);
            if (!file?.endsWith('.entry.js') || file.endsWith('.dev.entry.js')) {
                throw new Error('Unknown production script: ' + name);
            }
            linkedEntries.add(name);
            const ref = this.emitFile({ type: 'chunk', id: resolve(file), name });
            return 'export default import.meta.ROLLUP_FILE_URL_' + ref + ';';
        },
    }, {
        name: 'editor-assets',
        resolveId(id) {
            if (id === 'virtual:ace-assets') return '\0' + id;
        },
        async load(id) {
            if (id !== '\0virtual:ace-assets') return;
            const script = (name, source) => {
                const hash = createHash('sha256').update(source).digest('hex').slice(0,16);
                const file = 'fm-' + name + '.' + hash + '.js';
                this.emitFile({ type: 'asset', fileName: 'js/' + file, source });
                return file;
            };
            // Ace and its workers run as classic scripts. Keep global names and legal notices.
            function classic(name, source) {
                const {code, errors} = minifySync(name + '.js', source, {
                    module:false, compress:{target:'es2020'}, mangle:false, codegen:{legalComments:'inline'},
                });
                if (errors.length) throw new Error(errors[0].message);
                return script(name, Buffer.byteLength(code) < Buffer.byteLength(source) ? code : source);
            }
            const core = classic('ace', await aceBundle([
                'ace', 'ext-language_tools', 'ext-searchbox', 'theme-eclipse', 'theme-monokai'
            ]));
            const prompt = script('ext-prompt', await readFile(aceRoot + '/ext-prompt.js'));
            const modes = {};
            for (const [group, entries] of Object.entries(languages)) {
                const names = Object.keys(entries);
                const modules = names.map(name => 'mode-' + name);
                for (const name of names) if (snippets.includes(name)) modules.push('snippets/' + name);
                modes[group] = script('ace-' + group, await aceBundle(modules));
            }
            const validation = {};
            for (const mode of workers) {
                const name = 'worker-' + mode;
                validation[mode] = classic(name, await readFile(aceRoot + '/' + name + '.js', 'utf8'));
            }
            return 'export default ' + JSON.stringify({core, prompt, modes, workers: validation}) + ';';
        },
        async generateBundle() {
            const sidebarWidth = 'src/Shared/Scripts/sidebarWidth.js';
            this.addWatchFile(sidebarWidth);
            this.emitFile({ type: 'asset', fileName: 'js/sidebar-width.js', source: await readFile(sidebarWidth) });
        },
    }],
});
