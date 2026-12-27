/** Exercise the same discovery hook and Sass imports as the shared production stylesheet. */
import assert from 'node:assert/strict';
import { globSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { compileString } from 'sass';
import config from '../../vite.config.mjs';

const plugin = config.plugins.find(item => item.name === 'module-styles');
function compile(source) {
    const entry = resolve('src/Shared/Styles/style.scss');
    return compileString(plugin.transform(source, entry), {
        url: pathToFileURL(entry), loadPaths: ['node_modules'],
    });
}

const result = compile(readFileSync('src/Shared/Styles/style.scss', 'utf8'));
const loaded = new Set(result.loadedUrls.map(url => url.href));
for (const file of globSync('src/Modules/*/Styles/**/*.scss')) {
    assert.ok(loaded.has(pathToFileURL(file).href), 'Unreachable stylesheet: ' + file);
}

// A new module controls its partial order. Unreferenced partials must stay private.
const project = process.cwd();
const fixture = mkdtempSync(resolve(tmpdir(), 'fm-styles-'));
try {
    process.chdir(fixture);
    const folder = 'src/Modules/Example/Styles';
    mkdirSync(folder, { recursive: true });
    writeFileSync(folder + '/_unused.scss', '@error "Unexpected import";');
    writeFileSync(folder + '/_first.scss', '.first { color: red; }');
    writeFileSync(folder + '/_last.scss', '.last { color: blue; }');
    assert.equal(compile('// @module-styles').css, '');
    writeFileSync(folder + '/index.scss', "@use 'last';\n@use 'first';\n");
    assert.deepEqual(compile('// @module-styles').css.match(/\.\w+/g), ['.last', '.first']);
} finally {
    process.chdir(project);
    rmSync(fixture, { recursive: true, force: true });
}
