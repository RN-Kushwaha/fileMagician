import { connectForms } from '../forms/formExport.js';
import { pageFilename, pageMetadata, publishingFiles, readAppearance, siteAdditions, themeSwitchMarkup, placeThemeSwitch } from '../publishing/publishing.js';
import { assetUrl } from '../../../../Shared/Scripts/routes.js';
import { blockContent, pageHtml, renderBlock, siteScript, siteStyles } from '../layouts/layout.js';
import { libraryItems, libraryMedia } from '../../../MediaLibrary/Scripts/mediaLibrary.js';
import { cleanSource } from '../source/sourceHtml.js';
import { addResponsiveMedia } from '../media/responsiveMedia.js';
import { layoutRegions, pageLayout, setRegionSource } from '../layouts/siteLayouts.js';

export const fileLimit = 240000;
export const stylePath = 'css/site.css';
export const scriptPath = 'js/site.js';

export function validProjectPath(path, pages) {
    return pages.some(page => path === page.id + '.html') || path.length <= 96
        && /^(css|js)\/(?:[a-z0-9][a-z0-9-]*\/)*[a-z0-9][a-z0-9-]*\.\1$/.test(path);
}

export function readProjectFiles(raw, pages) {
    return Object.fromEntries(Object.entries(raw ?? {}).filter(([path,text]) =>
        typeof text === 'string' && validProjectPath(path,pages)).slice(0,96)
        .map(([path,text]) => [path,text.slice(0,fileLimit)]));
}

export function listProjectFiles(site) {
    return [...new Set([...site.pages.map(page => page.id + '.html'),...layoutProjectFiles(site).keys(),stylePath,scriptPath,...Object.keys(site.files ?? {}),
        ...libraryItems.map(item => item.path),...Object.keys(site.images ?? {})])];
}

export function layoutProjectFiles(site) {
    const files = new Map();
    function add(owner,region,blocks,base,page) {
        files.set(base + '/' + region + '.html',{owner,region,blocks,page});
        if (region !== 'header' || owner.regionSource?.[region] !== undefined) return;
        const counts = {};
        function addPart(block,part,wholeBlock = false) {
            const count = counts[part] = (counts[part] ?? 0) + 1;
            const name = part + (count > 1 ? '-' + count : '');
            files.set(base + '/header/' + name + '.html',{owner,region,page,block,part,wholeBlock});
        }
        for (const block of blocks) {
            if (block.layout === 'topbar') addPart(block,'top-bar',true);
            else if (typeof block.html === 'string') addPart(block,'navigation',true);
            else {
                addPart(block,'navigation');
                if (block.headerSource?.['top-bar'] !== undefined || block.navigation?.ribbon?.variant
                    && block.navigation.ribbon.variant !== 'off') addPart(block,'top-bar');
            }
        }
    }
    for (const layout of site.layouts ?? []) {
        for (const region of layoutRegions) add(layout,region,layout[region],'layouts/' + layout.id);
    }
    for (const page of site.pages) {
        for (const region of layoutRegions) if (page.overrides?.[region]) {
            add(page,region,page.overrides[region],'overrides/' + page.id,page);
        }
    }
    return files;
}

export function layoutFileSource(file) {
    if (!file.block) return file.owner.regionSource?.[file.region];
    return file.wholeBlock ? file.block.html : file.block.headerSource?.[file.part];
}

export function writeLayoutFile(file,source) {
    if (!file.block) setRegionSource(file.owner,file.region,source);
    else if (file.wholeBlock) {
        if (source === undefined) delete file.block.html;
        else file.block.html = source;
    } else if (source !== undefined) (file.block.headerSource ??= {})[file.part] = source;
    else if (file.block.headerSource) {
        delete file.block.headerSource[file.part];
        if (!Object.keys(file.block.headerSource).length) delete file.block.headerSource;
    }
}

export function layoutFileHtml(file) {
    return layoutFileSource(file) ?? (file.block
        ? blockContent(file.block,null,false,'',true,file.wholeBlock ? undefined : file.part)
        : file.blocks.map(block => renderBlock(block,null)).join('\n'));
}

export function projectFile(site,path,withLayout = false) {
    if (Object.hasOwn(site.files ?? {},path)) return site.files[path];
    if (path === stylePath) return siteStyles(site.theme,site.appearance);
    if (path === scriptPath) return siteScript();
    const page = site.pages.find(item => item.id + '.html' === path);
    return page ? pageHtml({...page,site,contentOnly:!withLayout,theme:site.theme,motion:site.motion},null,false,true) : '';
}

export function projectMedia(url,workspaceMedia) {
    const path = url.replace(/^\.\//,'');
    const media = libraryMedia(path);
    return media ? new URL(media.src,location.href).href : workspaceMedia(url);
}

function addLayoutRegions(target,site,page,previewImage) {
    if (!pageLayout(site,page)) return;
    const html = pageHtml({...page,blocks:[],site,theme:site.theme,motion:site.motion},previewImage,true,true);
    const layout = new DOMParser().parseFromString(html,'text/html');
    const header = layout.querySelector('[data-site-layout-region=header]');
    const footer = layout.querySelector('[data-site-layout-region=footer]');
    const index = layout.querySelector('[data-site-search-index]');
    if (header) target.prepend(header);
    if (footer) target.append(footer);
    if (index) target.append(index);
    for (const control of target.querySelectorAll('[data-site-theme-switch]')) control.remove();
}

export function sourcePreview(site,page,workspaceMedia,previewTheme = '') {
    const path = page.id + '.html';
    if (!Object.hasOwn(site.files ?? {},path)) return '';
    const input = document.createElement('template');
    input.innerHTML = site.files[path];
    for (const node of input.content.querySelectorAll('[data-site-theme-switch]')) node.remove();
    const css = [];
    let linkedSiteStyle = false;
    for (const node of input.content.querySelectorAll('style,link,meta,title,base')) {
        if (node.localName === 'style') css.push(node.textContent);
        const href = node.getAttribute('href')?.replace(/^\.\//,'') ?? '';
        if (node.localName === 'link' && node.rel.toLowerCase() === 'stylesheet' && href.startsWith('css/')
            && validProjectPath(href,site.pages)) {
            if (href === stylePath) linkedSiteStyle = true;
            css.push(projectFile(site,href));
        }
        node.remove();
    }
    const clean = cleanSource(input.innerHTML,url => site.images?.[url] ?? projectMedia(url,workspaceMedia)).html;
    const appearance = readAppearance(site.appearance);
    input.innerHTML = clean;
    addLayoutRegions(input.content,site,page,url => site.images?.[url] ?? projectMedia(url,workspaceMedia));
    if (pageLayout(site,page) && !linkedSiteStyle) css.unshift(projectFile(site,stylePath));
    if (appearance.toggle) {
        const control = document.createElement('template');
        if (!placeThemeSwitch(control,input.content,appearance)) {
            control.innerHTML = themeSwitchMarkup(appearance);
            input.content.append(control.content);
        }
    }
    const override = ['light','dark'].includes(previewTheme) ? ' data-site-theme="' + previewTheme + '"' : '';
    const safeCSS = css.join('\n').replace(/<\/style/gi,'<\\/style');
    return '<!doctype html><html data-site-mode="' + appearance.mode + '" data-site-width="' + appearance.width + '"' + override
        + '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        + '<style>' + safeCSS + '</style></head><body>' + input.innerHTML + '</body></html>';
}

function archive(files) {
    return new Promise((resolve,reject) => {
        const worker = new Worker(assetUrl('js/office-worker.js'),{type:'module'});
        const timer = setTimeout(() => finish({error:'Building the site ZIP timed out.'}),30000);
        function finish(result) {
            clearTimeout(timer);
            worker.terminate();
            if (result.error) reject(new Error(result.error));
            else resolve(new Blob([result.bytes],{type:'application/zip'}));
        }
        worker.onmessage = ({data}) => finish(data);
        worker.onerror = () => finish({error:'Could not start the ZIP exporter.'});
        worker.postMessage({siteFiles:[...files]});
    });
}

const mediaFile = /\.(?:png|jpe?g|gif|webp|avif|svg|ico|mp4|webm|ogv)$/i;
const embeddedImage = /^data:image\/(png|jpeg|gif|webp|avif);base64,([a-z0-9+/]+={0,2})$/i;

export async function exportSite(site, workspaceMedia) {
    const files = new Map(listProjectFiles(site).filter(path => validProjectPath(path,site.pages)).map(path => [path,projectFile(site,path,true)]));
    const links = new Map(site.pages.map(page => [page.id + '.html',pageFilename(page,site)]));
    for (const [path,content] of publishingFiles(site)) files.set(path,content);
    const media = new Map();
    const usedOptionalMedia = new Map();
    const forms = new Map();
    const errors = [];
    for (const [path,source] of files) {
        if (!path.endsWith('.html')) continue;
        const parsed = new DOMParser().parseFromString(source,'text/html');
        let changed = false;
        if (Object.hasOwn(site.files ?? {},path)) {
            const page = site.pages.find(item => item.id + '.html' === path);
            const hasLayout = page && pageLayout(site,page);
            if (hasLayout) {
                addLayoutRegions(parsed.body,site,page,null);
                if (!parsed.querySelector('link[href="css/site.css"],link[href="./css/site.css"]')) {
                    const stylesheet = parsed.createElement('link');
                    stylesheet.rel = 'stylesheet';
                    stylesheet.href = 'css/site.css';
                    parsed.head.prepend(stylesheet);
                }
                changed = true;
            }
            if (page && (page.seo || site.publishing?.base)) {
                const metadata = parsed.createElement('template');
                metadata.innerHTML = pageMetadata({...page,title:parsed.title || page.title},site);
                for (const node of metadata.content.children) {
                    const selector = node.localName === 'meta'
                        ? (node.hasAttribute('property') ? 'meta[property="' + node.getAttribute('property') + '"]'
                            : 'meta[name="' + node.getAttribute('name') + '"]')
                        : node.localName === 'link' ? 'link[rel="canonical"]' : 'title';
                    parsed.head.querySelectorAll(selector).forEach(existing => existing.remove());
                }
                parsed.head.append(metadata.content);
                changed = true;
            }
            if (hasLayout || site.publishing || site.appearance) {
                const appearance = readAppearance(site.appearance);
                parsed.documentElement.dataset.siteMode = appearance.mode;
                parsed.documentElement.dataset.siteWidth = appearance.width;
                parsed.documentElement.dataset.motionStagger = appearance.motionStagger;
                parsed.body.querySelectorAll('[data-site-theme-switch], [data-site-privacy], nav.siteContact').forEach(node => node.remove());
                const additions = parsed.createElement('template');
                const inHeader = appearance.toggle && placeThemeSwitch(additions,parsed.body,appearance);
                additions.innerHTML = siteAdditions(site,!inHeader);
                parsed.body.append(additions.content);
                if (!parsed.querySelector('script[src="js/site.js"],script[src="./js/site.js"]')) {
                    const script = parsed.createElement('script');
                    script.src = 'js/site.js';
                    script.defer = true;
                    parsed.head.append(script);
                }
                changed = true;
            }
        }
        for (const node of parsed.querySelectorAll('img[src],video[src],video[poster],source[src]')) {
            for (const attr of ['src','poster']) {
                const value = node.getAttribute(attr);
                if (!value || /^(?:https?:|\/\/|#)/i.test(value)) continue;
                const mediaPath = value.replace(/^\.\//,'');
                if (Object.hasOwn(site.images ?? {},mediaPath)) {
                    const encoded = site.images[mediaPath].slice('data:image/png;base64,'.length);
                    media.set(mediaPath,{path:mediaPath,encoded});
                    continue;
                }
                const asset = libraryMedia(mediaPath);
                if (asset) {
                    usedOptionalMedia.set(asset.path,{path:asset.path,url:asset.src});
                    if (mediaPath !== asset.path) {
                        node.setAttribute(attr,asset.path);
                        changed = true;
                    }
                    continue;
                }
                if (/^(?:img|video)\/media-[a-f0-9]{24}\./.test(mediaPath)) {
                    errors.push(mediaPath);
                    continue;
                }
                const data = value.match(embeddedImage);
                if (!data && (media.get(value)?.path === value || !mediaFile.test(value))) continue;
                if (!media.has(value)) {
                    const name = data ? 'embedded.' + data[1].toLowerCase() : value.split('/').at(-1).replace(/[^a-z0-9.\-_]/gi,'-');
                    const folder = /\.(?:mp4|webm|ogv)$/i.test(name) ? 'video' : 'img';
                    const out = folder + '/asset-' + media.size + '-' + name;
                    const url = data ? '' : workspaceMedia(value);
                    if (!data && !url) { errors.push(value); continue; }
                    media.set(value,{path:out,url,encoded:data?.[2]});
                }
                node.setAttribute(attr,media.get(value).path);
                changed = true;
            }
        }
        for (const anchor of parsed.querySelectorAll('a[href]')) {
            const href = anchor.getAttribute('href');
            const [file] = href.split(/[?#]/,1);
            const destination = links.get(file.replace(/^\.\//,''));
            if (!destination || destination === file) continue;
            // Keep the legacy home filename when no deployment URL has been set.
            if (destination === 'index.html' && !site.publishing?.base) continue;
            anchor.setAttribute('href',destination + href.slice(file.length));
            changed = true;
        }
        if (links.get(path) === '404.html' && !parsed.head.querySelector('base[href]')) {
            const base = parsed.createElement('base');
            base.setAttribute('href',site.publishing?.base ? new URL(site.publishing.base).pathname : '/');
            parsed.head.prepend(base);
            changed = true;
        }
        if (connectForms(parsed,links.get(path),forms,site)) changed = true;
        if (changed) files.set(path,'<!doctype html>\n' + parsed.documentElement.outerHTML);
    }
    if (errors.length) throw new Error('Could not include project media: ' + errors.join(', '));
    const queue = [...media.values(),...usedOptionalMedia.values()];
    async function includeMedia({path,url,encoded}) {
        if (encoded) {
            files.set(path,Uint8Array.from(atob(encoded),letter => letter.charCodeAt(0)));
            return;
        }
        const response = await fetch(url);
        if (!response.ok || !/^(image|video)\//i.test(response.headers.get('Content-Type') ?? '')) {
            throw new Error('Could not read media for ' + path);
        }
        files.set(path,new Uint8Array(await response.arrayBuffer()));
    }
    await Promise.all(Array.from({length:Math.min(queue.length,4)}, async () => {
        while (queue.length) await includeMedia(queue.pop());
    }));
    await addResponsiveMedia(files);
    const pages = [...links].map(([source,output]) => [source,output,files.get(source)]);
    for (const [source,output] of pages) {
        if (source !== output && output !== 'index.html') files.delete(source);
    }
    const home = pages.find(([,output]) => output === 'index.html');
    for (const [source,output,content] of pages.filter(([,output]) => output !== 'index.html')) {
        if (source === 'index.html') files.delete(source);
        files.set(output,content);
    }
    files.set('index.html',home[2]);
    if (forms.size) {
        const {addFormReceiver} = await import('../../../Forms/Scripts/formReceiver.js');
        addFormReceiver(files,forms);
    }
    return archive(files);
}
