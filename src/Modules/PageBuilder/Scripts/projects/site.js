import { initialLayout, readLayout } from '../layouts/layout.js';
import { readProjectFiles } from '../export/projectFiles.js';
import { readAppearance, readPublishing, readSeo } from '../publishing/publishing.js';
import { readMotion } from '../canvas/motion.js';
import { readTheme } from '../themes/theme.js';
import { readProjectImages } from './projectImages.js';
import { blockRegion, layoutRegions, maxRegionBlocks, maxSiteLayouts } from '../layouts/siteLayouts.js';
import { cleanSource, sourceLimit } from '../source/sourceHtml.js';

export const maxPages = 32;
export const newSite = (name = 'Website draft') => {
    const {title,blocks} = initialLayout();
    return {version:2, name:name.slice(0,120), theme:readTheme(), pages:[{id:'home',title,blocks}]};
};

export function readSite(raw, name = 'Website draft') {
    const value = JSON.parse(raw);
    if (value?.version === 1) {
        const page = readLayout(raw);
        return {...newSite(name),theme:page.theme,...(page.motion ? {motion:page.motion} : {}),
            ...(value.images ? {images:readProjectImages(value.images)} : {}),pages:[{id:'home',title:page.title,blocks:page.blocks}]};
    }
    if (value?.version !== 2 || !Array.isArray(value.pages) || !value.pages.length || value.pages.length > maxPages) {
        throw new Error('Choose a site draft with 1 to 32 pages.');
    }
    const readRegion = (items,region) => readLayout(JSON.stringify({version:1,
        blocks:Array.isArray(items) ? items.filter(block => block && blockRegion(block) === region).slice(0,maxRegionBlocks) : []})).blocks;
    const regionSource = (source,regions = layoutRegions) => {
        const entries = regions.filter(region => typeof source?.[region] === 'string')
            .map(region => [region,cleanSource(source[region].slice(0,sourceLimit)).html]);
        return entries.length ? {regionSource:Object.fromEntries(entries)} : {};
    };
    const layouts = [];
    for (const layout of Array.isArray(value.layouts) ? value.layouts.slice(0,maxSiteLayouts) : []) {
        if (!layout || typeof layout.id !== 'string' || !/^[a-z0-9][a-z0-9-]{0,63}$/.test(layout.id)
            || layouts.some(item => item.id === layout.id)) continue;
        layouts.push({id:layout.id,name:typeof layout.name === 'string' && layout.name.trim() ? layout.name.slice(0,80) : 'Site layout',
            ...Object.fromEntries(layoutRegions.map(region => [region,readRegion(layout[region],region)])),
            ...regionSource(layout.regionSource)});
    }
    const defaultLayout = layouts.find(layout => layout.id === value.defaultLayout)?.id ?? layouts[0]?.id;
    const ids = new Set();
    const pages = value.pages.map(page => {
        if (!page || typeof page.id !== 'string' || !/^[a-z0-9][a-z0-9-]{0,63}$/.test(page.id) || ids.has(page.id)) {
            throw new Error('Each page needs a unique URL name.');
        }
        ids.add(page.id);
        const {title,blocks} = readLayout(JSON.stringify({...page,version:1}));
        const layout = layouts.find(item => item.id === page.layout);
        const overrides = layout ? Object.fromEntries(layoutRegions.filter(region => Array.isArray(page.overrides?.[region]))
            .map(region => [region,readRegion(page.overrides[region],region)])) : {};
        return {id:page.id,title,blocks,...(page.seo ? {seo:readSeo(page.seo)} : {}),...(layout ? {layout:layout.id} : {}),
            ...(Object.keys(overrides).length ? {overrides} : {}),...regionSource(page.regionSource,Object.keys(overrides))};
    });
    const motion = readMotion(value.motion);
    return {version:2,name:typeof value.name === 'string' ? value.name.slice(0,120) : name.slice(0,120),
        theme:readTheme(value.theme),pages, ...(layouts.length ? {layouts,defaultLayout} : {}), ...(value.images ? {images:readProjectImages(value.images)} : {}),
        ...(ids.has(value.home) ? {home:value.home} : {}), ...(value.appearance ? {appearance:readAppearance(value.appearance)} : {}),
        ...(value.publishing ? {publishing:readPublishing(value.publishing)} : {}),...(motion ? {motion} : {}), ...(value.files ? {files:readProjectFiles(value.files,pages)} : {})};
}

export function pageId(site, name) {
    const base = name.toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'').slice(0,56).replace(/-$/,'') || 'page';
    let id = base;
    const occupied = new Set(['index',...site.pages.flatMap(page => [page.id,page.seo?.slug])]);
    for (let suffix = 2; occupied.has(id); suffix++) id = base + '-' + suffix;
    return id;
}
