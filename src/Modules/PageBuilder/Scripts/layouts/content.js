import { readNavigation } from '../navigation/navigation.js';
import { placeThemeSwitch, themeSwitchMarkup } from '../publishing/publishing.js';
import { iconMarkup } from '../components/elementIcons.js';
import { imageVariables, readImageStyle } from '../media/imageStyle.js';
import { cleanSource, sourceUrl } from '../source/sourceHtml.js';
import { libraryImage, libraryMedia } from '../../../MediaLibrary/Scripts/mediaLibrary.js';

const escapes = {'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'};
export const escape = text => String(text).replace(/[&<>"']/g, character => escapes[character]);
export const text = value => escape(value).replaceAll('\n', '<br>');

export function safeUrl(raw) {
    return escape(sourceUrl(raw));
}

export function link(block, field, editing = false, key = 'button') {
    const href = safeUrl(block.url);
    if (href && block.button) return '<a class="button" href="' + href + '">' + field(key) + '</a>';
    return editing ? '<span class="button">' + field(key) + '</span>' : '';
}

export function navLink(label, url, content = escape(label)) {
    const href = safeUrl(url);
    return href && label ? '<a href="' + href + '">' + content + '</a>' : '';
}

export function contactAddress(block,field) {
    const rows = [];
    const email = block.email?.trim();
    const phone = block.phone?.replace(/[ ().-]/g,'');
    function add(key,icon,url) {
        if (!block[key]) return;
        const content = iconMarkup(icon) + field(key,true);
        rows.push(url ? '<a href="' + escape(url) + '">' + content + '</a>' : '<span>' + content + '</span>');
    }
    add('email','Mail',/^[^\s<>@?&#]+@[^\s<>@?&#]+\.[^\s<>@?&#]+$/.test(email) && 'mailto:' + email);
    add('phone','Phone',/^\+?\d{1,32}$/.test(phone) && 'tel:' + phone);
    add('address','MapPin');
    return rows.length ? '<address class="contactAddress">' + rows.join('') + '</address>' : '';
}

export function mapEmbed(raw) {
    try {
        const url = new URL(raw.trim());
        if (url.origin === 'https://www.openstreetmap.org' && url.pathname === '/export/embed.html'
            && !url.username && !url.password) return escape(url.href);
    } catch {}
    return '';
}

function imageSource(url, previewImage) {
    const placeholder = libraryImage(url);
    if (placeholder) return escape(previewImage ? new URL(placeholder.src,location.href).href : placeholder.path);
    const source = previewImage ? previewImage(url) : url;
    return previewImage && /^data:image\/png;base64,iVBORw0KGgo[A-Za-z0-9+/]+={0,2}$/.test(source) ? source : safeUrl(source);
}

export function picture(url, alt, previewImage, style = null, lazy = true, priority = false) {
    const src = imageSource(url,previewImage);
    const asset = libraryImage(url);
    const dimensions = asset ? ' width="' + asset.width + '" height="' + asset.height + '"' : '';
    return src ? '<img' + (style ? ' class="builderStyledImage" style="' + imageVariables(style) + '"' : '') + ' src="' + src + '" alt="' + escape(alt)
        + '"' + dimensions + ' loading="' + (lazy ? 'lazy' : 'eager') + '"'
        + (priority ? ' fetchpriority="high"' : '') + ' decoding="async" referrerpolicy="no-referrer">' : '';
}

export function imageBackground(content,url,previewImage,style,lazy,priority) {
    const background = picture(url,'',previewImage,null,lazy,priority);
    if (!background) return content;
    const parallax = style.parallax ? ' data-image-parallax="' + style.parallax + '"' : '';
    return '<div class="builderImageBackground" style="' + imageVariables(style) + '"><div class="builderImageLayer" aria-hidden="true"'
        + parallax + '>' + background + '</div><div class="builderImageContent">' + content + '</div></div>';
}

export function mediaContent(block, previewImage, editing, field, lazy) {
    const slider = block.type === 'bannerSlider';
    const items = block.items.map((item,index) => {
        const poster = imageSource(item.poster,previewImage);
        const clip = libraryMedia(item.src);
        const video = clip?.video
            ? escape(previewImage ? new URL(clip.src,location.href).href : clip.path)
            : safeUrl(previewImage ? previewImage(item.src) : item.src);
        const style = item.kind === 'image' ? readImageStyle(item.imageStyle) : null;
        let media = '';
        if (item.kind === 'image' && !style?.background) media = picture(item.src,item.alt,previewImage,style,lazy);
        if (item.kind === 'video') media = video
            ? '<video controls playsinline ' + (lazy ? 'data-lazy-video preload="none"' : 'preload="metadata"') + ' src="' + video + '"' + (poster ? ' poster="' + poster + '"' : '') + '></video>'
            : picture(item.poster,'Video placeholder',previewImage,null,lazy);
        const badge = item.badge ? '<span class="siteBadge">' + escape(item.badge) + '</span>' : '';
        const price = item.price ? '<p class="planPrice">' + escape(item.price) + '</p>' : '';
        const description = item.text ? '<p>' + text(item.text) + '</p>' : '';
        const heading = item.heading ? '<h3>' + field('media-' + index + '-heading') + '</h3>' : '';
        const features = block.type === 'pricingGrid' ? (item.features ?? '').split('\n').map(line => line.trim()).filter(Boolean) : [];
        const featureList = features.length ? '<ul class="planFeatures">' + features.map(line => '<li>' + escape(line) + '</li>').join('') + '</ul>' : '';
        const copy = block.type === 'testimonialGrid'
            ? '<blockquote>' + description + '</blockquote>' + heading + badge
            : badge + heading + price + description + featureList + (item.button ? link(item,field,editing,'media-' + index + '-button') : '');
        if (block.type === 'accordion') {
            const label = item.heading ? field('media-' + index + '-heading') : 'Details ' + (index + 1);
            const answer = media + description + (item.button ? link(item,field,editing,'media-' + index + '-button') : '');
            return '<details class="guideEntry"' + (index === 0 && block.openFirst ? ' open' : '') + '><summary>' + label + '</summary><div>'
                + (style?.background ? imageBackground(answer,item.src,previewImage,style,lazy) : answer) + '</div></details>';
        }
        const content = media + (copy ? '<div class="mediaCopy">' + copy + '</div>' : '');
        return '<article class="card mediaItem">' + (style?.background
            ? imageBackground(content,item.src,previewImage,style,lazy) : content) + '</article>';
    }).join('');
    const title = (block.eyebrow ? '<p class="siteEyebrow">' + field('eyebrow') + '</p>' : '')
        + (block.heading ? '<h2>' + field('heading') + '</h2>' : '');
    if (slider) {
        const controls = block.items.length > 1 && !editing
            ? '<div class="mediaSliderControls"><button type="button" data-slide-prev aria-label="Previous banner">‹</button>'
                + '<span data-slide-status aria-live="polite">1 / ' + block.items.length + '</span>'
                + '<button type="button" data-slide-next aria-label="Next banner">›</button></div>' : '';
        return '<div class="mediaSlider" aria-label="Banner slider"><div class="mediaTrack" tabindex="0" aria-label="Banners">'
            + items + '</div>' + controls + '</div>';
    }
    const grid = '<div class="siteCollection collection-' + block.type + '"' + (block.type === 'timeline' && block.marker === 'dot' ? ' data-marker="dot"' : '') + '>' + title + '<div class="mediaGrid">' + items + '</div></div>';
    return block.sidebarTitle ? '<div class="sampleSidebarLayout">' + grid + articleSidebar(block,field) + '</div>' : grid;
}

export function articleSidebar(block,field) {
    return block.sidebarTitle ? '<aside class="surface"><h2>' + field('sidebarTitle') + '</h2><p>' + field('sidebarText',true) + '</p></aside>' : '';
}

export function hasRibbon(ribbon) {
    return ribbon?.variant && ribbon.variant !== 'off'
        && (ribbon.message || ribbon.email || ribbon.phone || ribbon.links?.some(item => item.label));
}

export function headerContent(block, previewImage, field, editing, switchAppearance, lazy, part) {
    const menu = readNavigation(block.navigation);
    const logo = menu?.logo ? picture(menu.logo,'',previewImage,null,false) : '';
    const logoOnly = logo && menu.logoOnly;
    const brand = '<strong' + (logoOnly ? ' class="siteBrandName"' : '') + '>' + field('heading') + '</strong>';
    const brandLink = menu?.brandUrl ? safeUrl(menu.brandUrl) : '';
    const brandMarkup = brandLink ? '<a class="siteBrand" href="' + brandLink + '">' + logo + brand + '</a>'
        : '<span class="siteBrand">' + logo + brand + '</span>';
    const editBrand = editing ? '<button type="button" data-edit-brand aria-label="Edit brand logo" title="Edit brand logo">'
        + iconMarkup('Image') + '</button>' : '';
    const indicator = menu?.dropdownIcon === 'none' || !menu ? '' :
        '<span class="siteDropdownIndicator" aria-hidden="true">' + iconMarkup(menu.dropdownIcon) + '</span>';
    const iconOnLeft = indicator && menu.dropdownIconPosition === 'left';
    const itemLink = (item,key) => navLink(item.label,item.url,field(key))
        || (editing ? '<span class="siteMenuLabel">' + field(key) + '</span>' : '');
    function dropdown(item,key,nested = false) {
        if (!(item.children?.length || item.image)) return itemLink(item,key);
        const mega = !nested && (item.dropdownLayout || menu.dropdownLayout) === 'mega';
        const dropdownClass = 'siteDropdown' + (menu.trigger === 'hover' ? ' dropdown-hover' : '')
            + (nested ? ' siteDropdownNested' : mega ? ' siteDropdownMega' : '');
        const label = '<span class="siteDropdownLabel">' + field(key) + '</span>';
        const summary = iconOnLeft ? '<summary class="dropdown-icon-left">' + indicator + label : '<summary>' + label + indicator;
        const image = item.image ? picture(item.image,item.imageAlt,previewImage,null,lazy) : '';
        const items = item.children.map((child,index) => {
            const childKey = key + '-' + index;
            if (!mega) return dropdown(child,childKey,true);
            const title = itemLink(child,childKey) || '<strong>' + field(childKey) + '</strong>';
            return '<div>' + title + child.children.map((link,linkIndex) => itemLink(link,childKey + '-' + linkIndex)).join('') + '</div>';
        }).join('');
        return '<details class="' + dropdownClass + '">' + summary + '</summary><div>'
            + navLink(item.label,item.url,field(key)) + items + image + '</div></details>';
    }
    const action = menu?.action.label ? link({button:menu.action.label,url:menu.action.url},field,editing,'menu-action') : '';
    const links = (menu ? [...menu.items.map((item,index) => dropdown(item,'menu-' + index)),action]
        : [navLink(block.button,block.url,field('button')),navLink(block.secondButton,block.secondUrl,field('secondButton')),
            navLink(block.thirdButton,block.thirdUrl,field('thirdButton'))]).filter(Boolean);
    const spacing = Object.entries({...menu?.spacing,...(menu?.fontSize ? {menuFontSize:menu.fontSize} : {}),
        ...(menu?.logoHeight ? {brandLogoHeight:menu.logoHeight} : {})}).map(([key,value]) =>
        '--' + key.replace(/[A-Z]/g,character => '-' + character.toLowerCase()) + ':' + value + 'px').join(';');
    const searchInput = '<input type="search" aria-label="Search site" placeholder="Search site">';
    const searchSubmit = '<button type="submit" aria-label="Search">' + iconMarkup('Search') + '</button>';
    const search = menu?.search && menu.search !== 'none' ? '<div class="siteSearch search-' + menu.searchPosition + '" hidden>'
        + (menu.search === 'icon' ? '<button type="button" class="siteNavIcon" data-search-toggle aria-label="Search site" aria-expanded="false">'
            + iconMarkup('Search') + '</button>' : '')
        + '<form role="search"' + (menu.search === 'icon' ? ' hidden' : '') + '><div class="siteSearchField search-icon-' + menu.searchIconSide + '">'
        + (menu.searchIconSide === 'right' ? searchInput + searchSubmit : searchSubmit + searchInput) + '</div>'
        + '<ul class="siteSearchResults" hidden></ul><span class="siteSearchStatus" role="status"></span></form></div>' : '';
    const searchAt = position => menu?.searchPosition === position ? search : '';
    const ribbon = menu?.ribbon;
    function contactLink(key,url,icon) {
        if (!ribbon?.[key]) return '';
        const content = iconMarkup(icon) + field('ribbon-' + key);
        if (url) return '<a href="' + escape(url) + '">' + content + '</a>';
        return editing ? '<span class="siteRibbonLink">' + content + '</span>' : '';
    }
    const email = ribbon?.email?.trim() ?? '';
    const number = ribbon?.phone ?? '';
    const contact = contactLink('email',/^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/.test(email) ? 'mailto:' + email : '', 'Mail');
    const phone = contactLink('phone',/^[+\d ().-]+$/.test(number) && /\d/.test(number) ? 'tel:' + number.replace(/[^+\d]/g,'') : '', 'Phone');
    const utilityLinks = ribbon?.links.map((item,index) => {
        const content = field('ribbon-link-' + index);
        return navLink(item.label,item.url,content) || (editing ? '<span class="siteRibbonLink">' + content + '</span>' : '');
    }).join('') ?? '';
    const switcher = switchAppearance ? themeSwitchMarkup(switchAppearance) : '';
    const placement = switchAppearance?.themePlacement;
    const switchAt = position => placement === position ? switcher : '';
    const menuSlot = (position,index) => position?.startsWith('menu')
        ? Math.min(position === 'menu-start' ? 0 : position === 'menu-custom' ? index ?? links.length : links.length,links.length) : -1;
    const searchSlot = menuSlot(menu?.searchPosition,menu?.searchSlot);
    const themeSlot = menuSlot(placement,switchAppearance?.themeSlot);
    const pair = (searchMarkup,themeMarkup,themeFirst = false) =>
        (switchAppearance?.themeBeforeSearch ?? themeFirst) ? themeMarkup + searchMarkup : searchMarkup + themeMarkup;
    const showRibbon = ribbon?.variant !== 'off' && (ribbon?.message || contact || phone || utilityLinks
        || placement === 'topbar' && hasRibbon(ribbon));
    const inRibbon = !!switcher && (showRibbon || !!block.headerSource?.['top-bar'])
        && (block.layout === 'topbar' || placement === 'topbar');
    const ribbonLinks = (inRibbon ? switchAt('menu-start') : '') + contact + phone + utilityLinks
        + (inRibbon ? switchAt('menu') : '');
    const ribbonStyle = [
        ['--ribbon-radius',ribbon?.ribbonRadius],['--ribbon-gap',ribbon?.ribbonGap],['--ribbon-link-border',ribbon?.ribbonLinkBorder],
        ['--ribbon-font-size',ribbon?.ribbonFontSize ?? undefined],
    ].filter(([,value]) => value !== undefined).map(([name,value]) => name + ':' + value + 'px').join(';');
    const top = showRibbon
        ? '<div class="siteRibbon ribbon-' + ribbon.variant + '"' + (ribbon.hideOnScroll ? ' data-hide-ribbon' : '')
            + (ribbonStyle ? ' style="' + ribbonStyle + '"' : '') + '><div><div class="siteRibbonContent">'
            + (ribbon.message ? '<span>' + field('ribbon-message') + '</span>' : '')
            + (ribbonLinks ? '<nav aria-label="Contact and useful links">' + ribbonLinks + '</nav>' : '')
            + (inRibbon && !['menu','menu-start'].includes(placement) ? switcher : '')
            + '</div></div></div>' : '';
    const navigation = '<header class="siteNav siteHeader surface menu-' + (menu?.mode ?? 'standard') + '"' + (spacing ? ' style="' + spacing + '"' : '') + '>'
        + pair(searchAt('header-start'),inRibbon ? '' : switchAt('header-start'),true)
        + brandMarkup + editBrand + '<button type="button" class="siteMenuToggle siteNavIcon" aria-expanded="false" aria-label="Open navigation menu" hidden>'
        + iconMarkup('Menu') + iconMarkup('X') + '</button>'
        + '<nav class="siteNavigation" aria-label="Main navigation">' + [...links,''].map((item,index) =>
            pair(searchSlot === index ? search : '',themeSlot === index ? switcher : '',index === 0) + item).join('')
        + '</nav>' + pair(searchAt('header-end'),inRibbon ? '' : switchAt('header') + switchAt('topbar')) + '</header>';
    const fragment = (key,generated) => {
        const source = block.headerSource?.[key];
        return source === undefined ? generated : previewImage ? cleanSource(source,previewImage).html : source;
    };
    const ribbonHtml = fragment('top-bar',top);
    const navHtml = fragment('navigation',navigation);
    if (part === 'top-bar') return ribbonHtml;
    if (part === 'navigation') return navHtml;
    const html = block.layout === 'topbar' && (top || block.headerSource?.['top-bar'] !== undefined)
        ? ribbonHtml : ribbonHtml + navHtml;
    if (!switcher || !block.headerSource || html.includes('data-site-theme-switch')) return html;
    const parsed = document.createElement('template');
    parsed.innerHTML = html;
    const control = document.createElement('template');
    if (!placeThemeSwitch(control,parsed.content,switchAppearance)) {
        control.innerHTML = switcher;
        parsed.content.append(control.content);
    }
    return parsed.innerHTML;
}
