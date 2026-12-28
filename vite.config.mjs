/**
 * Build minified browser entry points and the static files shipped in the ZIP.
 * Ace's pre-minified classic scripts use their own module loader. Group them
 * by language and keep validation workers independently addressable.
 */
import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import { globSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { readFile, writeFile } from 'node:fs/promises';
import { defineConfig } from 'vite';
import { languages, snippets } from './src/Modules/Editor/Scripts/languages.js';

// Entry filenames are public URLs. Discovery is limited to trusted source directories.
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
const workers = ['css', 'html', 'javascript', 'json', 'php', 'xml', 'yaml'];

async function aceBundle(modules) {
    const scripts = await Promise.all(modules.map(name => readFile(`${aceRoot}/${name}.js`, 'utf8')));
    return scripts.join('\n;\n');
}

export default defineConfig({
    base: './',
    publicDir: false,
    build: {
        outDir: 'public/assets',
        emptyOutDir: true,
        minify: true,
        cssMinify: true,
        rolldownOptions: {
            input: Object.fromEntries(entries),
            output: {
                entryFileNames: 'js/[name].js',
                chunkFileNames: 'js/[name].js',
                codeSplitting: { groups: [
                    { name: 'builder-runtime', test: /[/\\]PageBuilder[/\\]Scripts[/\\][^/\\]+[/\\](motion|media|navigation|imageStyle|siteFeatures|formDelivery|previewNavigation)\.js$/ },
                    { name: 'design-library', test: /[/\\]Images[/\\]Scripts[/\\]library[/\\](catalog|extendedIcons|iconCollections|shapeCollections|libraryStore)\.js$/, includeDependenciesRecursively: false },
                    { name: 'ace-loader', test: /aceLoader\.js$/ },
                    { name: 'icons', test: /[/\\]node_modules[/\\]lucide[/\\]/ },
                    { name: 'preferences', test: /[/\\]Shared[/\\]Scripts[/\\]preferences\.js$/ },
                    { name: 'toast', test: /[/\\]Shared[/\\]Scripts[/\\]toast\.js$/ },
                    { name: 'api', test: /[/\\]Shared[/\\]Scripts[/\\]api\.js$/ },
                    { name: 'download', test: /[/\\]Shared[/\\]Scripts[/\\]download\.js$/ },
                    { name: 'shared', test: /[/\\]Shared[/\\]Scripts[/\\]shared\.js$/ },
                    { name: 'project-notes', test: /[/\\]Notes[/\\]Scripts[/\\](project-notes|notes-format)\.js$/, includeDependenciesRecursively: false },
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
            const development = new Set(Object.values(bundle)
                .filter(item => item.type === 'chunk' && item.isEntry && item.facadeModuleId?.endsWith('.dev.entry.js'))
                .map(item => item.fileName));
            for (const name of Object.keys(bundle).sort()) {
                if (development.has(name)) continue;
                const item = bundle[name];
                if (item.type === 'chunk' && [...item.imports, ...item.dynamicImports].some(path => development.has(path))) {
                    throw new Error('Production chunk imports a development entry: ' + name);
                }
                const bytes = await readFile(resolve(dir,name));
                assets[name] = createHash('sha256').update(bytes).digest('hex');
            }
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
            return 'export const receiver = ' + JSON.stringify(receiver) + ', license = ' + JSON.stringify(license) + ';';
        },
    }, {
        name: 'editor-assets',
        async generateBundle() {
            const emit = (fileName, source) => this.emitFile({ type: 'asset', fileName, source });
            emit('js/ace.js', await aceBundle([
                'ace', 'ext-language_tools', 'ext-searchbox', 'theme-eclipse', 'theme-monokai'
            ]));
            for (const [group, modes] of Object.entries(languages)) {
                const names = Object.keys(modes);
                const modules = names.map(name => 'mode-' + name);
                for (const name of names) if (snippets.includes(name)) modules.push('snippets/' + name);
                emit(`js/ace-${group}.js`, await aceBundle(modules));
            }
            // Ace loads its command prompt and workers by filename relative to ace.js.
            for (const file of ['ext-prompt.js', ...workers.map(name => `worker-${name}.js`)]) {
                emit('js/' + file, await readFile(aceRoot + '/' + file));
            }
            const sidebarWidth = 'src/Shared/Scripts/sidebarWidth.js';
            this.addWatchFile(sidebarWidth);
            emit('js/sidebar-width.js', await readFile(sidebarWidth));
        },
    }],
});
