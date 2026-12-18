/**
 * Build minified browser entry points and the static files shipped in the ZIP.
 * Ace's pre-minified classic scripts use their own module loader. Group them
 * by language and keep validation workers independently addressable.
 */
import { readFile } from 'node:fs/promises';
import { defineConfig } from 'vite';
import { languages, snippets } from './src/Editor/languages.js';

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
            input: {
                appearance: 'src/Shared/appearance.js',
                manager: 'src/Files/main.js',
                system: 'src/Shared/system.js',
                image: 'src/Images/editor.js',
                'not-found': 'src/Shared/not-found.js',
                'office-worker': 'src/Documents/office-worker.js',
                style: 'src/Shared/style.scss',
            },
            output: {
                entryFileNames: 'js/[name].js',
                chunkFileNames: 'js/[name].js',
                codeSplitting: { groups: [
                    { name: 'icons', test: /[/\\]node_modules[/\\]lucide[/\\]/ },
                    { name: 'preferences', test: /[/\\]Shared[/\\]preferences\.js$/ },
                ] },
                assetFileNames: 'css/[name][extname]',
            },
        },
    },
    plugins: [{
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
            const sidebarWidth = 'src/Shared/sidebarWidth.js';
            this.addWatchFile(sidebarWidth);
            emit('js/sidebar-width.js', await readFile(sidebarWidth));
            const logo = 'src/Shared/images/logo.png';
            this.addWatchFile(logo);
            emit('images/logo.png', await readFile(logo));
        },
    }],
});
