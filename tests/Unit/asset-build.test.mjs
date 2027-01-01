import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { build, parseAst } from 'vite';
import { languages, snippets } from '../../src/Modules/Editor/Scripts/languages.js';
import { checkAssetBudgets } from '../../tools/asset-budgets.mjs';
import config from '../../vite.config.mjs';

// A shared dependency counts once. Deferred modules count only toward the total.
const sizes = {
    'css/style.css': 185000, 'js/appearance.js': 2000, 'js/sidebar-width.js': 1000,
    'js/shared.js': 18000, 'js/manager.js': 184000, 'js/preview.js': 600000,
    'js/page-builder.js': 639000, 'js/image.js': 639000,
};
const bundle = Object.fromEntries(Object.keys(sizes).map(name => [name, {}]));
bundle['js/appearance.js'].imports = ['js/shared.js'];
bundle['js/manager.js'] = { imports: ['js/shared.js'], dynamicImports: ['js/preview.js'] };
checkAssetBudgets(bundle, sizes);
for (const name of ['css/style.css', 'js/manager.js', 'js/image.js', 'js/page-builder.js', 'js/appearance.js']) {
    assert.throws(() => checkAssetBudgets(bundle, {...sizes, [name]: sizes[name] + 1}), /exceeds asset budget/);
}
assert.throws(() => checkAssetBudgets(bundle, {...sizes, 'css/second.css': 1}), /one compiled stylesheet/);
assert.throws(() => checkAssetBudgets(bundle, {...sizes, 'js/preview.js': 5350000}), /Packaged JS/);
const gzipSizes = Object.fromEntries(Object.keys(sizes).map(name => [name, 1000]));
const metrics = checkAssetBudgets(bundle, sizes, gzipSizes);
assert.deepEqual(metrics.manager, {js:205000, requests:4, gzip:5000});
assert.equal(metrics.packaged, Object.entries(sizes).reduce((sum,[name,n]) => sum + (name.endsWith('.js') ? n : 0),0));
assert.throws(() => checkAssetBudgets(bundle, sizes, {...gzipSizes,'js/manager.js':135000}), /gzip exceeds asset budget/);
assert.throws(() => checkAssetBudgets(bundle, sizes, {}), /Missing gzip measurement/);
// 24 tiny dependencies, appearance, its shared module, the sidebar and the entry.
const many = Array.from({length:24}, (_, i) => 'js/tiny-' + i + '.js');
const tiny = Object.fromEntries(many.map(name => [name, 1]));
const chunks = Object.fromEntries(many.map(name => [name, {}]));
assert.throws(() => checkAssetBudgets({...bundle,...chunks,'js/manager.js':{imports:many}},
    {...sizes, ...tiny,'js/manager.js':1000}), /requests exceeds asset budget/);
delete sizes['js/shared.js'];
assert.throws(() => checkAssetBudgets(bundle, sizes), /Missing production asset/);

// Compare every top-level definition with its original source, including dependencies
// shared by several modes. A changed definition with the same name must survive.
function definitions(source) {
    const calls = [];
    for (const statement of parseAst(source).body) {
        const expression = statement.expression;
        if (!expression) continue;
        for (const node of expression.expressions ?? [expression]) {
            const text = source.slice(node.start, node.end);
            if (text.startsWith('ace.define(')) calls.push(text);
        }
    }
    return calls;
}
const files = new Map();
await config.plugins.find(plugin => plugin.name === 'editor-assets').load.call({
    emitFile: asset => files.set(asset.fileName.replace(/^js\/fm-/, 'js/').replace(/\.[a-f0-9]{16}\.js$/, '.js'), asset.source),
    addWatchFile() {},
}, '\0virtual:ace-assets');
const original = name => definitions(readFileSync('node_modules/ace-builds/src-min-noconflict/' + name + '.js', 'utf8'));
for (const [group, modes] of Object.entries(languages)) {
    const names = Object.keys(modes);
    const expected = new Set(names.flatMap(name => original('mode-' + name)));
    assert.ok(expected.size >= names.length);
    const extras = names.filter(name => snippets.includes(name)).flatMap(name => original('snippets/' + name));
    const actual = definitions(files.get('js/ace-' + group + '.js'));
    assert.deepEqual(actual, [...expected, ...extras], 'Unexpected Ace definitions in ' + group);
}
// Exercise real URL linking in memory. Changing a worker must invalidate the
// importing script even though the importer source itself is unchanged.
const urls = config.plugins.find(plugin => plugin.name === 'entry-urls');
const {input, output} = config.build.rolldownOptions;
async function linkedWorker(version) {
    const result = await build({
        configFile: false, publicDir: false, logLevel: 'silent', base: './',
        plugins: [urls, {
            name: 'worker-fixture',
            load(id) {
                if (id.endsWith('/manager.entry.js')) {
                    return "import url from 'virtual:entry-url/office-worker'; console.log(url);";
                }
                if (id.endsWith('/office-worker.entry.js')) return 'console.log(' + version + ');';
            },
        }],
        build: { write: false, rolldownOptions: {
            input: {manager: input.manager, 'office-worker': input['office-worker']}, output,
        } },
    });
    const manager = result.output.find(file => file.name === 'manager');
    const worker = result.output.find(file => file.name === 'office-worker');
    assert.match(worker.fileName, /^js\/fm-office-worker\.[a-f0-9]{16}\.js$/);
    assert.ok(manager.code.includes(worker.fileName.slice(3)));
    assert.ok(manager.code.includes('import.meta.url'));
    return manager.code;
}
assert.notEqual(await linkedWorker(1), await linkedWorker(2));
console.log('Asset budgets, Ace bundles and worker URLs passed');
