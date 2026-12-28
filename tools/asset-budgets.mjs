// Count the union of static dependencies once per page. Dynamic imports belong
// to the overall package budget, not the initial page download.
export function checkAssetBudgets(bundle, sizes) {
    function limit(label, bytes, maximum) {
        if (bytes > maximum) throw new Error(label + ' exceeds asset budget: ' + bytes + ' > ' + maximum + ' bytes');
    }
    const css = Object.keys(sizes).filter(name => name.endsWith('.css'));
    if (css.length !== 1 || css[0] !== 'css/style.css') throw new Error('Expected one compiled stylesheet');
    limit('Shared stylesheet', sizes[css[0]], 185000);
    limit('Packaged JS', Object.entries(sizes).reduce((n,[name,size]) => n + (name.endsWith('.js') ? size : 0),0), 5350000);
    for (const [entry,maximum] of Object.entries({appearance:32000, manager:235000, 'page-builder':660000, image:660000})) {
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
        limit(entry + ' initial JS', [...seen].reduce((sum,name) => sum + sizes[name],0), maximum);
    }
}
