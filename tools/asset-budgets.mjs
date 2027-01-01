// Count the union of static dependencies once per page. Dynamic imports belong
// to the overall package budget, not the initial page download.
export function checkAssetBudgets(bundle, sizes, gzipSizes) {
    function limit(label, amount, maximum, unit = 'bytes') {
        if (amount > maximum) throw new Error(label + ' exceeds asset budget: ' + amount + ' > ' + maximum + ' ' + unit);
    }
    const css = Object.keys(sizes).filter(name => name.endsWith('.css'));
    if (css.length !== 1 || css[0] !== 'css/style.css') throw new Error('Expected one compiled stylesheet');
    limit('Shared stylesheet', sizes[css[0]], 185000);
    const packaged = Object.entries(sizes).reduce((n,[name,size]) => n + (name.endsWith('.js') ? size : 0),0);
    limit('Packaged JS', packaged, 5330000);
    const metrics = {css:sizes[css[0]], packaged};
    // Request count and wire size matter independently of minified source bytes.
    const transfer = {appearance:55000, manager:135000, 'page-builder':265000, image:260000};
    for (const [entry,maximum] of Object.entries({appearance:20000, manager:205000, 'page-builder':660000, image:660000})) {
        const seen = new Set();
        function visit(name) {
            if (seen.has(name)) return;
            if (!Object.hasOwn(sizes,name)) throw new Error('Missing production asset ' + name);
            seen.add(name);
            for (const dependency of bundle[name].imports ?? []) visit(dependency);
        }
        visit('js/appearance.js');
        visit('js/' + entry + '.js');
        if (entry !== 'appearance') visit('js/sidebar-width.js');
        const js = [...seen].reduce((sum,name) => sum + sizes[name],0);
        metrics[entry] = {js, requests:seen.size};
        limit(entry + ' initial JS', js, maximum);
        limit(entry + ' initial JS requests', seen.size, 26, 'requests');
        if (gzipSizes) {
            seen.add(css[0]);
            let bytes = 0;
            for (const name of seen) {
                if (!Number.isInteger(gzipSizes[name])) throw new Error('Missing gzip measurement for ' + name);
                bytes += gzipSizes[name];
            }
            metrics[entry].gzip = bytes;
            limit(entry + ' initial JS and CSS gzip', bytes, transfer[entry]);
        }
    }
    return metrics;
}
