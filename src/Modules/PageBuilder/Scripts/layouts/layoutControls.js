import { byId } from '../../../../Shared/Scripts/api.js';
import { decide } from '../../../../Shared/Scripts/panels.js';
import { maxBlocks, newBlock } from './layout.js';
import { blockRegion, layoutId, layoutRegions, maxRegionBlocks, maxSiteLayouts, pageLayout, pageRegions, pageRegionSource,
    setRegionSource, splitLayoutBlocks } from './siteLayouts.js';

export function fillLayoutPicker(select,site,value,standaloneLabel) {
    select.replaceChildren(new Option(standaloneLabel,''),...(site.layouts ?? []).map(layout =>
        new Option(layout.name + (layout.id === site.defaultLayout ? ' (default)' : ''),layout.id)));
    select.value = value ?? '';
}

export function mountLayoutControls({site,page,hasSource,remember,edit,changed}) {
    const picker = byId('builderCurrentLayout');
    const actions = byId('builderLayoutActions');
    const form = byId('builderAddLayoutForm');
    const name = byId('builderNewLayoutName');
    const save = form.querySelector('button');

    function button(label,click) {
        const control = document.createElement('button');
        control.type = 'button';
        control.textContent = label;
        control.onclick = click;
        return control;
    }

    function sync() {
        const model = site();
        const current = page();
        const layout = pageLayout(model,current);
        fillLayoutPicker(picker,model,layout?.id,'Standalone page');
        save.disabled = (model.layouts?.length ?? 0) >= maxSiteLayouts;
        actions.replaceChildren();
        if (!layout) {
            const help = document.createElement('p');
            help.className = 'inspectorHint';
            help.textContent = 'Create a layout using this page’s header and footer, then select it on other pages.';
            actions.append(help);
            return;
        }
        const rename = document.createElement('label');
        rename.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = 'Layout name';
        const title = document.createElement('input');
        title.maxLength = 80;
        title.value = layout.name;
        title.onchange = () => {
            const value = title.value.trim();
            if (!value || value === layout.name) {
                title.value = layout.name;
                return;
            }
            remember();
            layout.name = value;
            changed();
        };
        rename.append(caption,title);
        actions.append(rename);
        if (model.defaultLayout !== layout.id) actions.append(button('Make default for new pages',() => {
            remember();
            model.defaultLayout = layout.id;
            changed();
        }));
        const standalone = model.pages.filter(item => !item.layout && !hasSource(item));
        if (standalone.length) {
            const apply = button('Apply to standalone pages',async () => {
                const count = standalone.length;
                if (!await decide('Use this layout on ' + count + ' standalone ' + (count === 1 ? 'page' : 'pages')
                    + '? It replaces their visual headers and footers. You can undo this.', 'Apply layout',apply)
                    || current !== page() || model !== site()) return;
                remember();
                for (const item of standalone) {
                    if (!model.pages.includes(item) || item.layout || hasSource(item)) continue;
                    item.layout = layout.id;
                    item.blocks = splitLayoutBlocks(item.blocks).content;
                }
                changed();
            });
            actions.append(apply);
        }
        for (const region of layoutRegions) {
            const section = document.createElement('section');
            const heading = document.createElement('h3');
            heading.textContent = region === 'header' ? 'Header, logo and top ribbon' : 'Footer';
            section.append(heading,button('Edit shared ' + region,() => edit(region,true)));
            if (current.overrides?.[region]) {
                section.append(button('Edit page ' + region,() => edit(region,false)));
                const restore = button('Use shared ' + region,async () => {
                    if (!await decide('Remove this page’s ' + region + ' override?', 'Discard override',restore)
                        || current !== page() || model !== site()) return;
                    remember();
                    delete current.overrides[region];
                    setRegionSource(current,region);
                    if (!Object.keys(current.overrides).length) delete current.overrides;
                    changed();
                });
                section.append(restore);
            } else section.append(button('Override ' + region + ' on this page',() => {
                remember();
                (current.overrides ??= {})[region] = structuredClone(layout[region]);
                setRegionSource(current,region,layout.regionSource?.[region]);
                edit(region,false);
            }));
            actions.append(section);
        }
    }

    picker.onchange = async () => {
        const current = page();
        const model = site();
        const next = picker.value;
        const layout = pageLayout(model,current);
        if ((layout?.id ?? '') === next) return;
        if (layout && !next) {
            const regions = pageRegions(model,current);
            for (const region of layoutRegions) {
                const html = pageRegionSource(model,current,region);
                if (html !== undefined) regions[region] = [{...newBlock(region),html}];
            }
            if (!hasSource() && regions.header.length + current.blocks.length + regions.footer.length > maxBlocks) {
                picker.setCustomValidity('Clear some page components before copying the header and footer into this page.');
                picker.value = layout.id;
                picker.reportValidity();
                picker.setCustomValidity('');
                return;
            }
            const message = hasSource() ? 'Switch to standalone and remove the shared regions from this source page?'
                : 'Switch to standalone and copy the current header and footer into this page?';
            if (!await decide(message,
                'Use standalone page',picker) || current !== page() || model !== site()) { sync(); return; }
            remember();
            if (!hasSource()) current.blocks = [...structuredClone(regions.header),...current.blocks,...structuredClone(regions.footer)];
            delete current.layout;
            delete current.overrides;
            delete current.regionSource;
        } else {
            const {header,footer,content} = splitLayoutBlocks(current.blocks);
            if ((header.length || footer.length) && !layout
                && (!await decide('Replace this page’s header and footer with the selected layout? You can undo this.',
                    'Apply layout',picker) || current !== page() || model !== site())) { sync(); return; }
            remember();
            current.layout = next;
            current.blocks = content;
        }
        changed();
    };

    form.onsubmit = event => {
        event.preventDefault();
        const model = site();
        const current = page();
        const label = name.value.trim();
        if (!label || save.disabled) return;
        const parts = pageLayout(model,current) ? pageRegions(model,current) : splitLayoutBlocks(current.blocks);
        if (parts.header.length > maxRegionBlocks || parts.footer.length > maxRegionBlocks) {
            name.setCustomValidity('A layout supports up to eight blocks in each region.');
            name.reportValidity();
            return;
        }
        remember();
        const id = layoutId(model,label);
        const header = parts.header.length ? structuredClone(parts.header) : [{...newBlock('header'),heading:model.name}];
        const footer = parts.footer.length ? structuredClone(parts.footer) : [{...newBlock('footer'),heading:model.name}];
        const layout = {id,name:label,header,footer};
        for (const region of layoutRegions) setRegionSource(layout,region,pageRegionSource(model,current,region));
        (model.layouts ??= []).push(layout);
        model.defaultLayout ??= id;
        current.layout = id;
        current.blocks = current.blocks.filter(block => !blockRegion(block));
        delete current.overrides;
        delete current.regionSource;
        name.value = '';
        changed();
    };
    name.oninput = () => name.setCustomValidity('');
    return sync;
}
