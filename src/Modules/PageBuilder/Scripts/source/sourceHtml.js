import { iconMarkup, validIcon } from '../components/elementIcons.js';
import { brandIcon } from '../components/brandIcons.js';

export const sourceLimit = 32000;

const tags = new Set(('a abbr address article aside b blockquote br button caption cite code col colgroup dd del details div dl dt em fieldset figcaption figure footer form h1 h2 h3 h4 h5 h6 header hr i img input label legend li main mark nav ol p pre q s section select small span strong sub summary sup table tbody td textarea tfoot th thead time tr u ul option video').split(' '));
const discard = new Set(['script','style','template','iframe','object','embed','svg','math','noscript']);
const attributes = new Set(('class id title alt hidden referrerpolicy width height loading decoding name value type checked selected disabled open required placeholder autocomplete min max step minlength maxlength data-fm-inbox data-fm-connection data-fm-actions data-fm-thanks data-fm-newsletter data-success data-when data-equals data-required multiple rows cols scope colspan rowspan role method for datetime controls playsinline preload data-hide-ribbon data-search-toggle data-site-search-index data-search-terms data-lazy-video data-slide-prev data-slide-next data-slide-status').split(' '));
const styles = new Set(('color background background-color background-image font-size font-weight font-style font-family line-height letter-spacing text-align text-decoration border border-radius padding margin margin-block-start margin-block-end max-width width height gap display grid-template-columns align-items justify-content').split(' '));
const raster = /^data:image\/(?:png|jpeg|webp|gif|avif);base64,[a-z0-9+/]+={0,2}$/i;
const generatedLengths = /^--(?:brand-logo-height|topbar-(?:radius|font-size)|component-(?:radius|padding-block|padding-inline)|ribbon-(?:radius|gap|link-border|font-size)|menu-(?:radius|padding-block|padding-inline|font-size)|dropdown-(?:radius|padding)|item-(?:radius|padding-block|padding-inline))$/;

export function sourceUrl(raw) {
    const url = raw.trim();
    if (!url || /[\\\s\u0000-\u001f\u007f]/u.test(url) || url.startsWith('//')) return '';
    if (/^[^/?#]*:/.test(url) && !/^https?:\/\//i.test(url)) return '';
    return url;
}

export function cleanSource(html, previewImage = null) {
    const input = document.createElement('template');
    input.innerHTML = html;
    const inertDocument = input.content.ownerDocument;
    const output = inertDocument.createElement('div');
    let filtered = false;
    function copy(from, to, depth = 0) {
        if (depth > 40) { filtered = true; return; }
        for (const child of from.childNodes) {
            if (child.nodeType === Node.TEXT_NODE || child.nodeType === Node.COMMENT_NODE) {
                to.append(child.cloneNode());
                continue;
            }
            if (child.namespaceURI !== 'http://www.w3.org/1999/xhtml') { filtered = true; continue; }
            const tag = child.localName;
            if (tag === 'span' && child.hasAttribute('data-brand-icon')) {
                const template = inertDocument.createElement('template');
                template.innerHTML = brandIcon(child.getAttribute('data-brand-icon'));
                to.append(template.content);
                continue;
            }
            const icon = child.getAttribute('data-fm-icon');
            if (tag === 'span' && validIcon(icon)) {
                const template = inertDocument.createElement('template');
                template.innerHTML = iconMarkup(icon,{position:child.getAttribute('data-icon-position'),animation:child.getAttribute('data-icon-animation')});
                to.append(template.content.cloneNode(true));
                continue;
            }
            if (!tags.has(tag)) {
                filtered = true;
                if (!discard.has(tag)) copy(child,to,depth + 1);
                continue;
            }
            const element = inertDocument.createElement(tag);
            for (const {name,value} of child.attributes) {
                if (attributes.has(name) || /^aria-[a-z-]+$/.test(name)) element.setAttribute(name,value);
                else if ((tag === 'a' && name === 'href') || (tag === 'form' && name === 'action')) {
                    const contact = tag === 'a' && (/^mailto:[^\s<>@]+@[^\s<>@]+\.[^\s<>@]+$/i.test(value) || /^tel:\+?[\d]{1,32}$/i.test(value));
                    const url = contact ? value : sourceUrl(value);
                    if (!url) filtered = true;
                    else if (tag !== 'form' || !previewImage) element.setAttribute(name,url);
                } else if ((tag === 'img' && name === 'src') || (tag === 'video' && ['src','poster'].includes(name))) {
                    const url = (tag === 'img' || name === 'poster') && raster.test(value) ? value : sourceUrl(value);
                    if (!url) filtered = true;
                    else {
                        const src = previewImage && !raster.test(url) ? previewImage(url) : url;
                        if (src) element.setAttribute(name,src);
                    }
                } else if (name === 'style') {
                    for (const part of value.split(';')) {
                        if (!part.trim()) continue;
                        const colon = part.indexOf(':');
                        const property = part.slice(0,colon).trim().toLowerCase();
                        const setting = part.slice(colon + 1).trim();
                        if (property === '--footer-columns' && /^(?:minmax\(0,[1-9]fr\) ?){1,6}$/.test(setting)) {
                            element.style.setProperty(property,setting);
                        } else if (colon > 0 && generatedLengths.test(property) && /^(?:\d|[1-8]\d|9[0-6])px$/.test(setting)) {
                            element.style.setProperty(property,setting);
                        } else if (colon > 0 && styles.has(property) && /^[#\w\s.%(),+\-]+$/.test(setting)
                            && !/\b(?:url|image|image-set|expression|src|attr|var)\s*\(/i.test(setting)
                            && CSS.supports(property,setting)) element.style.setProperty(property,setting);
                        else filtered = true;
                    }
                } else filtered = true;
            }
            if (tag === 'img') element.setAttribute('referrerpolicy','no-referrer');
            if (previewImage && tag === 'button') element.type = 'button';
            if (previewImage && tag === 'input' && /^(submit|image)$/i.test(element.type)) element.disabled = true;
            to.append(element);
            copy(child,element,depth + 1);
        }
    }
    copy(input.content,output);
    return {html:output.innerHTML,filtered};
}
