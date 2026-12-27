import { defaultMotionStagger } from '../canvas/motion.js';
import { readTheme, skins } from '../themes/theme.js';
import { iconMarkup } from '../components/elementIcons.js';
import { readFontSize, readMenuSlot } from '../navigation/navigation.js';

const trim = (value, length) => typeof value === 'string' ? value.trim().slice(0,length) : '';
export const markup = value => String(value ?? '').replace(/[&<>"']/g,character => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;',
})[character]);

function webUrl(value) {
    try {
        const url = new URL(value);
        return ['http:','https:'].includes(url.protocol) && !url.username && !url.password ? url : null;
    } catch { return null; }
}

export function readPublishing(value) {
    const base = webUrl(value?.base);
    if (base) { base.hash = ''; base.search = ''; base.pathname = base.pathname.replace(/\/*$/,'/'); }
    const ga = trim(value?.ga,40).toUpperCase();
    const pixel = trim(value?.pixel,32);
    const whatsapp = trim(value?.whatsapp,40).replace(/[+()\s-]/g,'');
    const facebook = webUrl(value?.facebook);
    const chat = webUrl(value?.chat);
    return {
        base:base?.href ?? '',
        ga:/^G-[A-Z0-9]{4,20}$/.test(ga) ? ga : '',
        pixel:/^\d{6,24}$/.test(pixel) ? pixel : '',
        whatsapp:/^[1-9]\d{6,14}$/.test(whatsapp) ? whatsapp : '',
        facebook:facebook && ['www.facebook.com','facebook.com','m.facebook.com','www.messenger.com','m.me'].includes(facebook.hostname)
            ? facebook.href : '',
        chat:chat?.protocol === 'https:' ? chat.href : '',
    };
}

export function readAppearance(value) {
    // Earlier drafts serialized the three unset defaults as zero.
    const legacyDefaults = value?.componentDefaultsCustomized !== true
        && value?.componentRadius === 0 && value.componentPaddingBlock === 0 && value.componentPaddingInline === 0;
    return {
        mode:['light','dark','system'].includes(value?.mode) ? value.mode : 'light',
        fontSize:readFontSize(value?.fontSize,16),
        toggle:value?.toggle === true,
        themeControl:value?.themeControl === 'system' ? 'system' : 'toggle',
        themePlacement:['header-start','menu-start','menu','menu-custom','topbar','below'].includes(value?.themePlacement) ? value.themePlacement : 'header',
        themeSlot:readMenuSlot(value?.themeSlot),
        themeBeforeSearch:typeof value?.themeBeforeSearch === 'boolean' ? value.themeBeforeSearch : null,
        ...(value?.componentDefaultsCustomized === true ? {componentDefaultsCustomized:true} : {}),
        componentRadius:legacyDefaults ? null : readComponentDefault(value?.componentRadius),
        headerRadius:readComponentDefault(value?.headerRadius) ?? 0,
        topBarRadius:readComponentDefault(value?.topBarRadius) ?? 0,
        footerRadius:readComponentDefault(value?.footerRadius) ?? 0,
        motionStagger:Number.isFinite(value?.motionStagger) ? Math.max(0,Math.min(300,Math.round(value.motionStagger))) : defaultMotionStagger,
        componentPaddingBlock:legacyDefaults ? null : readComponentDefault(value?.componentPaddingBlock),
        componentPaddingInline:legacyDefaults ? null : readComponentDefault(value?.componentPaddingInline),
        themeShape:['circle','square'].includes(value?.themeShape) ? value.themeShape : 'theme',
        themeBorder:value?.themeBorder !== false,
        width:value?.width === 'full' ? 'full' : 'contained',
        lazy:value?.lazy !== false,
        dark:readTheme(value?.dark ?? skins.midnight),
    };
}

function readComponentDefault(value) {
    return Number.isInteger(value) ? Math.max(0,Math.min(96,value)) : null;
}

export function readSeo(value) {
    const slug = trim(value?.slug,64);
    const image = webUrl(value?.image);
    return {
        slug:/^[a-z0-9][a-z0-9-]{0,63}$/.test(slug) ? slug : '',
        title:trim(value?.title,120),
        description:trim(value?.description,320),
        keywords:trim(value?.keywords,300),
        image:image?.href ?? '',
        noindex:value?.noindex === true,
    };
}

export function homePage(site) {
    return site.pages.find(page => page.id === site.home) ?? site.pages[0];
}

export function pageFilename(page, site) {
    if (page.id === homePage(site).id) return 'index.html';
    const slug = readSeo(page.seo).slug;
    const available = slug && slug !== 'index' && !site.pages.some(item => item.id !== page.id
        && (item.id === slug || readSeo(item.seo).slug === slug));
    if (available) return slug + '.html';
    if (page.id !== 'index') return page.id + '.html';
    let fallback = 'index-page';
    for (let suffix = 2; site.pages.some(item => item.id === fallback || item.seo?.slug === fallback); suffix++) {
        fallback = 'index-page-' + suffix;
    }
    return fallback + '.html';
}

export function previewRoutes(site) {
    const paths = Object.create(null);
    for (const page of site.pages) {
        paths[page.id] = paths[page.id + '.html'] = page.id;
    }
    for (const page of site.pages) {
        const filename = pageFilename(page,site);
        paths[filename] = paths[filename.replace(/\.html$/,'')] = page.id;
    }
    paths[''] = homePage(site).id;
    return {base:readPublishing(site.publishing).base,paths};
}

export function publicPageUrl(page,site) {
    const base = readPublishing(site.publishing).base;
    if (!base) return '';
    return new URL(page.id === homePage(site).id ? '' : pageFilename(page,site),base).href;
}

export function pageMetadata(page, site) {
    const seo = readSeo(page.seo);
    const canonical = publicPageUrl(page,site);
    const title = seo.title || page.title;
    const meta = (name,value,attr = 'name') => value ? '<meta ' + attr + '="' + name + '" content="' + markup(value) + '">' : '';
    return [
        '<title>' + markup(title) + '</title>',
        meta('description',seo.description), meta('keywords',seo.keywords), meta('robots',seo.noindex ? 'noindex,follow' : ''),
        canonical ? '<link rel="canonical" href="' + markup(canonical) + '">' : '',
        meta('og:title',title,'property'), meta('og:description',seo.description,'property'),meta('og:url',canonical,'property'),
        meta('og:image',seo.image,'property'),
    ].filter(Boolean).join('\n');
}

export function publishingFiles(site) {
    const base = readPublishing(site.publishing).base;
    if (!base) return [];
    const urls = site.pages.filter(page => !page.seo?.noindex).map(page => '<url><loc>' + markup(publicPageUrl(page,site)) + '</loc></url>');
    return [
        ['sitemap.xml','<?xml version="1.0" encoding="UTF-8"?>\n<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">\n' + urls.join('\n') + '\n</urlset>\n'],
        ['robots.txt','User-agent: *\nAllow: /\nSitemap: ' + new URL('sitemap.xml',base).href + '\n'],
    ];
}

export function themeSwitchMarkup(appearance) {
    const icons = iconMarkup('Sun') + iconMarkup('Moon');
    const {themeControl,themeShape,themeBorder} = readAppearance(appearance);
    const style = ' data-theme-shape="' + themeShape + '"' + (themeBorder ? '' : ' data-theme-borderless');
    if (themeControl !== 'system') return '<button type="button" class="siteThemeSwitch"' + style
        + ' data-site-theme-switch hidden aria-label="Change color mode">' + icons + '</button>';
    return '<div class="siteThemeSwitch siteThemePicker"' + style + ' data-site-theme-switch hidden>'
        + '<button type="button" data-theme-trigger aria-label="Color mode" title="Color mode" aria-expanded="false">'
        + icons + iconMarkup('ChevronDown') + '</button><div class="siteThemeChoices" popover="auto" role="group" aria-label="Color mode">'
        + [['light','Sun','Light'],['dark','Moon','Dark'],['system','Monitor','System']].map(([mode,icon,label]) =>
            '<button type="button" data-theme-choice="' + mode + '" aria-pressed="false">' + iconMarkup(icon) + label + '</button>').join('')
        + '</div></div>';
}

export function placeThemeSwitch(template, content, appearance) {
    const placement = appearance.themePlacement;
    if (placement === 'below') return false;
    const topbar = content.querySelector('.siteRibbonContent,.section-topbar .sampleCta > div');
    const header = (placement === 'topbar' ? topbar : null)
        ?? content.querySelector('header.siteHeader') ?? content.querySelector('header') ?? topbar;
    if (!header) return false;
    let target = header;
    if (placement.startsWith('menu')) {
        target = header.querySelector('nav.siteNavigation') ?? header.querySelector('nav');
        if (!target) {
            target = header.ownerDocument.createElement('nav');
            target.setAttribute('aria-label','Menu links');
            header.append(target);
        }
    }
    template.innerHTML = themeSwitchMarkup(appearance);
    const peer = target.querySelector(':scope > .siteSearch');
    const links = [...target.children].filter(item => item !== peer);
    const atStart = placement === 'menu-start' || placement === 'header-start';
    const anchor = atStart ? links[0] : placement === 'menu-custom' ? links[appearance.themeSlot] : null;
    const sharedSlot = peer && (peer.nextElementSibling === (anchor ?? null) || atStart && peer === target.firstElementChild);
    const before = sharedSlot && (appearance.themeBeforeSearch ?? atStart) ? peer : anchor;
    target.insertBefore(template.content,before ?? null);
    return true;
}

export function siteAdditions(site, includeThemeSwitch = true) {
    const settings = readPublishing(site.publishing);
    const appearance = readAppearance(site.appearance);
    const links = [
        settings.whatsapp && ['WhatsApp','https://wa.me/' + settings.whatsapp],
        settings.facebook && ['Facebook',settings.facebook],
        settings.chat && ['Chat',settings.chat],
    ].filter(Boolean);
    return (appearance.toggle && includeThemeSwitch ? themeSwitchMarkup(appearance) : '')
        + (links.length ? '<nav class="siteContact" aria-label="Contact and social links">' + links.map(([label,url]) =>
            '<a href="' + markup(url) + '" target="_blank" rel="noopener noreferrer">' + label + '</a>').join('') + '</nav>' : '')
        + (settings.ga || settings.pixel ? '<details class="sitePrivacy" data-site-privacy data-ga="' + settings.ga + '" data-pixel="' + settings.pixel
            + '"><summary>Privacy settings</summary><p>Choose which optional services this site may load.</p>'
            + (settings.ga ? '<label><input type="checkbox" data-allow-analytics> Google Analytics</label>' : '')
            + (settings.pixel ? '<label><input type="checkbox" data-allow-marketing> Meta Pixel</label>' : '')
            + '<div><button type="button" data-save-consent>Save choices</button><button type="button" data-decline-consent>Decline</button></div></details>' : '');
}
