export const layoutRegions = ['header','footer'];
export const maxSiteLayouts = 12;
export const maxRegionBlocks = 8;

export function blockRegion(block) {
    if (block.type === 'footer') return 'footer';
    if (block.type === 'header' || block.type === 'cta' && block.layout === 'topbar') return 'header';
    return '';
}

export function splitLayoutBlocks(blocks) {
    return {
        header:blocks.filter(block => blockRegion(block) === 'header'),
        content:blocks.filter(block => !blockRegion(block)),
        footer:blocks.filter(block => blockRegion(block) === 'footer'),
    };
}

export function pageLayout(site,page) {
    return site?.layouts?.find(layout => layout.id === page.layout);
}

export function pageRegions(site,page) {
    const layout = pageLayout(site,page);
    return {
        header:layout ? page.overrides?.header ?? layout.header : [],
        footer:layout ? page.overrides?.footer ?? layout.footer : [],
    };
}

export function pageRegionSource(site,page,region) {
    const layout = pageLayout(site,page);
    return (page.overrides?.[region] ? page : layout)?.regionSource?.[region];
}

export function setRegionSource(owner,region,source) {
    if (source !== undefined) (owner.regionSource ??= {})[region] = source;
    else if (owner.regionSource) {
        delete owner.regionSource[region];
        if (!Object.keys(owner.regionSource).length) delete owner.regionSource;
    }
}

export function layoutId(site,name) {
    const base = name.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'').slice(0,48) || 'layout';
    let id = base;
    for (let number = 2; site.layouts?.some(layout => layout.id === id); number++) id = base + '-' + number;
    return id;
}
