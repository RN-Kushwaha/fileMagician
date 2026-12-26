import { readFooterGroups } from './footerGroups.js';
import { deliveryAttributes, readDelivery, startForms } from './formDelivery.js';
import { readFooterOptions, renderFooter } from './footerOptions.js';
import { readNavigation, startMenus } from './navigation.js';
import { pageMetadata, placeThemeSwitch, readAppearance, siteAdditions, themeSwitchMarkup } from './publishing.js';
import { showLiveInsights, startEmbeds, startLazyMedia, startSiteFeatures, startThemeSwitch } from './siteFeatures.js';
import { iconMarkup, validIcon, iconTargets, readIconLayout } from './elementIcons.js';
import { fieldAcceptsIcon, fieldIcon, inlineField } from './inlineFields.js';
import { imageVariables, readImageStyle, startImageParallax } from './imageStyle.js';
import { defaultFormFields, readFormFields, readFormLayout, renderFormFields } from './formFields.js';
import { defaultMedia, mediaBlocks, readMedia, startSliders } from './media.js';
import { embedBlocks, readEmbed } from './embeds.js';
import { cleanSource, sourceLimit, sourceUrl } from './sourceHtml.js';
import { blockMotion, startPageMotion, motionStyles, readMotion } from './motion.js';
import { libraryImage, sampleVideo } from './placeholderImages.js';
import { sectionLayouts } from './sectionPresets.js';
import { sectionStyles } from './sectionStyles.js';
import { footerStyles } from './footerStyles.js';
import { formStyles } from './formStyles.js';
import { blockGradients, buttonSizes, defaultTheme, gradientCss, readGradient, readTheme, typefaces } from './theme.js';
import { pageRegions, pageRegionSource } from './siteLayouts.js';
import { blockSpacingFields, readBlockSpacing } from './blockSpacing.js';

export const maxBlocks = 80;
const validAnchor = id => typeof id === 'string' && /^[a-z][a-z0-9-]{0,63}$/.test(id);
export const blocks = {
    ...mediaBlocks,
    ...embedBlocks,
    notFound:{label:'404 recovery',fields:{heading:'Page not found',text:'Return to the homepage to keep exploring.',button:'Go to homepage',
        url:'index.html',secondButton:'',secondUrl:'',image:'',alt:''}},
    icon: {label:'Icon',fields:{}},
    splitHero: {label:'Editorial hero', fields:{eyebrow:'Independent studio', heading:'Make space for what’s next',
        text:'Introduce your work with a clear story and a strong call to action.', button:'Explore our work',url:'services.html',
        secondButton:'Get in touch',secondUrl:'contact.html',image:'placeholder:blog-cover-abstract-3d',alt:'Abstract shapes'}},
    hero: {label:'Hero', fields:{heading:'Your next great idea', text:'Introduce the page in one or two sentences.', button:'Learn more', url:'#details'}},
    heading: {label:'Heading', fields:{heading:'Section heading', level:'h2'}},
    text: {label:'Text', fields:{text:'Write your content here.'}},
    image: {label:'Image', fields:{url:'', alt:'', caption:''}},
    button: {label:'Button', fields:{button:'Learn more', url:'#details'}},
    columns: {label:'Columns', fields:{heading:'First column', text:'Add details here.', secondHeading:'Second column', secondText:'Add more details here.',image:'',alt:''}},
    quote: {label:'Quote', fields:{text:'Add a quote.', caption:''}},
    divider: {label:'Divider', fields:{}},
    spacer: {label:'Spacer', fields:{size:'medium'}},
    header: {label:'Header', fields:{heading:'Your brand', button:'Home', url:'home.html', secondButton:'About', secondUrl:'about.html', thirdButton:'Contact', thirdUrl:'contact.html'}},
    footer: {label:'Footer', fields:{image:'',alt:'',email:'',phone:'',address:'',caption:'',heading:'Your brand', text:'A short note about your business.', button:'Contact', url:'contact.html', secondButton:'Home', secondUrl:'home.html',thirdButton:'',thirdUrl:''}},
    cta: {label:'Call to action', fields:{heading:'Ready to get started?', text:'Tell visitors what to do next.', button:'Get started', url:'contact.html',secondButton:'',secondUrl:'',image:'',alt:''}},
    contact: {label:'Contact details', fields:{heading:'Get in touch', text:'Tell us how we can help.', email:'hello@example.com', phone:'', address:''}},
    form: {label:'Contact form', fields:{heading:'Send a message', text:'We’d like to hear from you.', button:'Send message', action:''}},
    newsletter: {label:'Newsletter', fields:{heading:'Stay in the loop', text:'Get updates in your inbox.', button:'Subscribe', action:''}},
    map: {label:'Map', fields:{heading:'Find us', address:'Add your address', url:'', mapUrl:''}},
    pricing: {label:'Pricing card', fields:{heading:'Starter', price:'$19', text:'Describe what’s included.', button:'Choose plan', url:'contact.html'}},
    product: {label:'Product card', fields:{heading:'Featured product', price:'$24', text:'Describe your product.', image:'', alt:'', button:'View product', url:'',details:''}},
    article: {label:'Article', fields:{heading:'Article title',eyebrow:'Journal',text:'Start writing your story.',image:'',alt:'',sidebarTitle:'',sidebarText:''}},
    faq: {label:'FAQ', fields:{heading:'Frequently asked questions', question:'What is included?', text:'Add an answer.', secondHeading:'How can I get started?', secondText:'Add a second answer.'}},
    stats: {label:'Statistics', fields:{heading:'12+', text:'Years of experience', secondHeading:'500+', secondText:'Customers served'}},
};

export const initialLayout = () => ({
    version:1, title:'Untitled page', accent:'#415ac9', background:'#f8fafc', ink:'#18243a',
    blocks:[newBlock('hero'), newBlock('columns')],
});

export function newBlock(type) {
    const block = {type, align:'left', ...blocks[type].fields};
    if (type === 'icon') block.icons = {standalone:'Star'};
    if (['form','newsletter'].includes(type)) block.formFields = defaultFormFields(type);
    if (Object.hasOwn(mediaBlocks,type)) block.items = defaultMedia(type);
    return block;
}

export function readLayout(raw) {
    const data = JSON.parse(raw);
    if (data?.version !== 1 || !Array.isArray(data.blocks) || data.blocks.length > maxBlocks) {
        throw new Error('Choose a page-builder JSON layout with up to 80 blocks.');
    }
    const page = {...initialLayout(), blocks:[]};
    if (typeof data.title === 'string') page.title = data.title.slice(0,120);
    page.motion = readMotion(data.motion);
    page.theme = readTheme(data.theme ?? {...data, link:data.accent, button:data.accent});
    for (const key of ['accent', 'background', 'ink']) page[key] = page.theme[key];
    for (const item of data.blocks) {
        if (!item || !Object.hasOwn(blocks, item.type)) throw new Error('The layout contains an unsupported block.');
        const block = newBlock(item.type);
        for (const key of Object.keys(blocks[item.type].fields)) {
            if (typeof item[key] === 'string') block[key] = item[key].slice(0, /url|action|image/i.test(key) ? 2000 : 4000);
        }
        block.align = ['left','center','right'].includes(item.align) ? item.align : 'left';
        if (sectionLayouts.has(item.layout)) block.layout = item.layout;
        if (item.type === 'accordion' && item.openFirst === true) block.openFirst = true;
        if (item.type === 'timeline' && item.marker === 'dot') block.marker = 'dot';
        const spacing = readBlockSpacing(item.spacing);
        if (Object.keys(spacing).length) block.spacing = spacing;
        if (validAnchor(item.anchor)) block.anchor = item.anchor;
        if (block.type === 'image' || Object.hasOwn(block,'image')) {
            const imageStyle = readImageStyle(item.imageStyle);
            if (imageStyle) block.imageStyle = imageStyle;
        }
        if (item.type === 'heading' && !['h2','h3','h4'].includes(block.level)) block.level = 'h2';
        if (item.type === 'spacer' && !['small','medium','large'].includes(block.size)) block.size = 'medium';
        for (const key of Object.keys(blockGradients)) {
            const gradient = readGradient(item[key]);
            if (gradient) block[key] = gradient;
        }
        if (Object.hasOwn(mediaBlocks,item.type)) block.items = readMedia(item.items,item.type,validIcon);
        if (item.type === 'footer' && Array.isArray(item.groups)) block.groups = readFooterGroups(item.groups);
        if (item.type === 'footer' && item.footerOptions) block.footerOptions = readFooterOptions(item.footerOptions);
        if (item.type === 'header') {
            const navigation = readNavigation(item.navigation,validIcon);
            if (navigation) block.navigation = navigation;
            for (const part of ['navigation','top-bar']) {
                if (typeof item.headerSource?.[part] === 'string') {
                    (block.headerSource ??= {})[part] = cleanSource(item.headerSource[part].slice(0,sourceLimit)).html;
                }
            }
        }
        if (['form','newsletter'].includes(item.type)) {
            if (item.delivery) block.delivery = readDelivery(item.delivery);
            block.formFields = readFormFields(item.formFields,item.type);
            if (item.formLayout) block.formLayout = readFormLayout(item.formLayout,block.layout);
        }
        if (item.icons) {
            const icons = Object.fromEntries(Object.keys(iconTargets).filter(key => validIcon(item.icons[key])
                && (key === 'standalone' ? item.type === 'icon' : Object.hasOwn(blocks[item.type].fields,key)))
                .map(key => [key,item.icons[key]]));
            if (Object.keys(icons).length) block.icons = icons;
        }
        if (item.iconLayout && typeof item.iconLayout === 'object') {
            const entries = Object.entries(item.iconLayout).slice(0,256)
                .filter(([key]) => fieldAcceptsIcon(block,key) && fieldIcon(block,key));
            if (entries.length) block.iconLayout = Object.fromEntries(entries.map(([key,value]) => [key,readIconLayout(value)]));
        }
        const motion = readMotion(item.motion);
        if (motion || item.motion === false) block.motion = motion || false;
        if (typeof item.html === 'string') block.html = cleanSource(item.html.slice(0,sourceLimit)).html;
        page.blocks.push(block);
    }
    return page;
}

const escapes = {'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'};
const escape = text => String(text).replace(/[&<>"']/g, character => escapes[character]);
const text = value => escape(value).replaceAll('\n', '<br>');

function safeUrl(raw) {
    return escape(sourceUrl(raw));
}

function link(block, field, editing = false, key = 'button') {
    const href = safeUrl(block.url);
    if (href && block.button) return '<a class="button" href="' + href + '">' + field(key) + '</a>';
    return editing ? '<span class="button">' + field(key) + '</span>' : '';
}

function navLink(label, url, content = escape(label)) {
    const href = safeUrl(url);
    return href && label ? '<a href="' + href + '">' + content + '</a>' : '';
}

function contactAddress(block,field) {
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

function mapEmbed(raw) {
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

function picture(url, alt, previewImage, style = null, lazy = true, priority = false) {
    const src = imageSource(url,previewImage);
    const asset = libraryImage(url);
    const dimensions = asset ? ' width="' + asset.width + '" height="' + asset.height + '"' : '';
    return src ? '<img' + (style ? ' class="builderStyledImage" style="' + imageVariables(style) + '"' : '') + ' src="' + src + '" alt="' + escape(alt)
        + '"' + dimensions + ' loading="' + (lazy ? 'lazy' : 'eager') + '"'
        + (priority ? ' fetchpriority="high"' : '') + ' decoding="async" referrerpolicy="no-referrer">' : '';
}

function imageBackground(content,url,previewImage,style,lazy,priority) {
    const background = picture(url,'',previewImage,null,lazy,priority);
    if (!background) return content;
    const parallax = style.parallax ? ' data-image-parallax="' + style.parallax + '"' : '';
    return '<div class="builderImageBackground" style="' + imageVariables(style) + '"><div class="builderImageLayer" aria-hidden="true"'
        + parallax + '>' + background + '</div><div class="builderImageContent">' + content + '</div></div>';
}

function mediaContent(block, previewImage, editing, field, lazy) {
    const slider = block.type === 'bannerSlider';
    const items = block.items.map((item,index) => {
        const poster = imageSource(item.poster,previewImage);
        const video = item.src === 'placeholder:' + sampleVideo.id
            ? escape(previewImage ? new URL(sampleVideo.src,location.href).href : sampleVideo.path)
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

function articleSidebar(block,field) {
    return block.sidebarTitle ? '<aside class="surface"><h2>' + field('sidebarTitle') + '</h2><p>' + field('sidebarText',true) + '</p></aside>' : '';
}

function hasRibbon(ribbon) {
    return ribbon?.variant && ribbon.variant !== 'off'
        && (ribbon.message || ribbon.email || ribbon.phone || ribbon.links?.some(item => item.label));
}

function headerContent(block, previewImage, field, editing, switchAppearance, lazy, part) {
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

export function blockContent(block, previewImage = null, editing = false, themeControl = '', lazy = true, part, priority = false) {
    if (typeof block.html === 'string') return previewImage ? cleanSource(block.html,previewImage).html : block.html;
    const field = (key, multiline = false) => {
        const slot = inlineField(block,key);
        const raw = slot?.target[slot.property] ?? '';
        const options = readIconLayout(block.iconLayout?.[key]);
        const icon = iconMarkup(fieldIcon(block,key,slot),options,editing && fieldAcceptsIcon(block,key,slot) ? key : undefined);
        const value = multiline ? text(raw) : escape(raw);
        const inside = icon && options.position === 'inside';
        const letters = inside ? Array.from(String(raw)) : [];
        const offset = options.offset ?? Math.ceil(letters.length / 2);
        const format = multiline ? text : escape;
        const content = inside ? format(letters.slice(0,offset).join('')) + icon + format(letters.slice(offset).join('')) : value;
        const label = editing ? '<span data-field="' + key + '"' + (multiline ? ' data-multiline' : '')
            + (fieldAcceptsIcon(block,key,slot) ? ' data-icon-slot' : '')
            + (inside ? ' data-icon-offset="' + offset + '"' : '')
            + ' tabindex="0" title="Double-click or press Enter to edit">' + content + '</span>' : content;
        if (inside) return label;
        return options.position === 'after' ? label + icon : icon + label;
    };
    const style = readImageStyle(block.imageStyle);
    const source = block.type === 'image' ? block.url : block.image;
    const primaryImage = () => !source || style?.background ? '' : picture(source,block.alt,previewImage,style,lazy,priority);
    if (Object.hasOwn(mediaBlocks,block.type)) return mediaContent(block,previewImage,editing,field,lazy);
    let content;
    switch (block.type) {
        case 'notFound':
            content = '<div class="errorRecovery"><div class="errorCode" aria-hidden="true">404</div><div class="errorCopy"><h1>'
                + field('heading') + '</h1><p>' + field('text',true) + '</p><div class="siteActions">'
                + link(block,field,editing) + navLink(block.secondButton,block.secondUrl,field('secondButton'))
                + '</div></div>' + primaryImage() + '</div>';
            break;
        case 'icon':
            content = iconMarkup(block.icons?.standalone);
            break;
        case 'splitHero':
            content = '<div class="splitHero surface"><div><p class="siteEyebrow">' + field('eyebrow') + '</p><h1>'
                + field('heading') + '</h1><p>' + field('text',true) + '</p><div class="siteActions">' + link(block,field,editing)
                + navLink(block.secondButton,block.secondUrl,field('secondButton')) + '</div></div>'
                + primaryImage() + '</div>';
            break;
        case 'hero':
            content = '<div class="hero surface"><h1>' + field('heading') + '</h1><p>' + field('text',true) + '</p>' + link(block,field,editing) + '</div>';
            break;
        case 'heading':
            content = '<' + block.level + '>' + field('heading') + '</' + block.level + '>';
            break;
        case 'text':
            content = '<p>' + field('text',true) + '</p>';
            break;
        case 'image': {
            const image = primaryImage();
            content = image || (style?.background && source) ? '<figure>' + image
                + (block.caption || editing ? '<figcaption>' + field('caption') + '</figcaption>' : '') + '</figure>' : '';
            break;
        }
        case 'button':
            content = link(block,field,editing);
            break;
        case 'columns': {
            const first = '<article><h2>' + field('heading') + '</h2><p>' + field('text',true) + '</p></article>';
            const image = block.layout?.startsWith('image-') ? primaryImage() : '';
            const second = image ? '<div class="columnImage">' + image + '</div>' : '<article><h2>' + field('secondHeading')
                + '</h2><p>' + field('secondText',true) + '</p></article>';
            content = '<div class="columns">' + (block.layout === 'image-left' || block.layout === 'image-center' ? second + first
                : first + (block.layout === 'one-column' ? '' : second)) + '</div>';
            break;
        }
        case 'quote':
            content = '<blockquote><p>' + field('text',true) + '</p>' + (block.caption || editing ? '<footer>' + field('caption') + '</footer>' : '') + '</blockquote>';
            break;
        case 'divider':
            content = '<hr>';
            break;
        case 'spacer':
            content = '<div class="space-' + block.size + '" aria-hidden="true"></div>';
            break;
        case 'header':
            content = headerContent(block,previewImage,field,editing,themeControl,lazy,part);
            break;
        case 'footer': {
            const groups = (block.groups ?? []).map((group,i) => {
                const links = group.links.map((item,j) => navLink(item.label,item.url,field('footer-' + i + '-' + j))).filter(Boolean);
                const title = group.title ? '<h3>' + field('footer-' + i + '-title') + '</h3>' : '';
                return links.length ? '<nav class="footerDirectory" aria-label="' + escape(group.title || 'Footer links ' + (i + 1)) + '">' + title + '<ul>'
                    + links.map(link => '<li>' + link + '</li>').join('') + '</ul></nav>' : '';
            }).join('');
            const primary = navLink(block.button,block.url,field('button')) + navLink(block.secondButton,block.secondUrl,field('secondButton'))
                + navLink(block.thirdButton,block.thirdUrl,field('thirdButton'));
            const identity = primaryImage()
                + '<strong>' + field('heading') + '</strong><p>' + field('text',true) + '</p>'
                + contactAddress(block,field);
            content = renderFooter(block,identity,groups,primary,block.caption && field('caption'),previewImage,escape);
            break;
        }
        case 'cta': {
            const switcher = block.layout === 'topbar' && themeControl ? themeSwitchMarkup(themeControl) : '';
            const placement = themeControl?.themePlacement;
            const insideMenu = switcher && ['menu-start','menu'].includes(placement);
            const actions = link(block,field,editing) + navLink(block.secondButton,block.secondUrl,field('secondButton'));
            content = '<div class="surface sampleCta">' + primaryImage() + '<div><h2>' + field('heading')
                + '</h2><p>' + field('text',true) + '</p>'
                + (insideMenu ? '<nav class="siteActions" aria-label="Top bar links">'
                    + (placement === 'menu-start' ? switcher + actions : actions + switcher) + '</nav>'
                    : (placement === 'header-start' ? switcher : '') + '<div class="siteActions">' + actions + '</div>'
                        + (placement === 'header-start' ? '' : switcher)) + '</div></div>';
            break;
        }
        case 'article': {
            const paragraphs = editing || fieldIcon(block,'text',inlineField(block,'text')) ? '<p>' + field('text',true) + '</p>'
                : block.text.split(/\n\s*\n/).filter(Boolean).map(part => '<p>' + text(part) + '</p>').join('');
            const article = '<article class="sampleArticle"><p class="siteEyebrow">' + field('eyebrow') + '</p><h1>' + field('heading') + '</h1>'
                + primaryImage() + paragraphs + '</article>';
            content = block.sidebarTitle ? '<div class="sampleSidebarLayout">' + article + articleSidebar(block,field) + '</div>' : article;
            break;
        }
        case 'contact':
            content = '<div class="surface contactDetails"><div><h2>' + field('heading') + '</h2><p>' + field('text',true)
                + '</p></div>' + contactAddress(block,field) + '</div>';
            break;
        case 'form':
        case 'newsletter': {
            const action = block.delivery?.mode === 'php' ? 'forms.php' : safeUrl(block.action);
            const canSubmit = action && !previewImage;
            content = '<form method="post" class="contactForm" data-form-kind="' + block.type + '"' + deliveryAttributes(block.delivery,block.type,escape) + (canSubmit ? ' action="' + action + '"' : '') + '><h2>'
                + field('heading') + '</h2><p>' + field('text',true) + '</p>'
                + renderFormFields(block.formFields ?? defaultFormFields(block.type),readFormLayout(block.formLayout,block.layout),escape)
                + '<button class="button" type="' + (canSubmit ? 'submit' : 'button') + '"' + (canSubmit || editing ? '' : ' disabled')
                + '>' + field('button') + '</button></form>';
            break;
        }
        case 'map': {
            const embed = mapEmbed(block.mapUrl);
            content = '<div class="surface"><h2>' + field('heading') + '</h2><address>' + field('address',true)
                + '</address>' + (!embed ? '' : lazy ? '<div class="siteMap" data-media-pending data-map-src="' + embed + '"></div>'
                    : '<iframe class="siteMap" title="Location map" sandbox="allow-scripts allow-same-origin" referrerpolicy="no-referrer" src="' + embed + '"></iframe>')
                + navLink('Open map',block.url || block.mapUrl) + '</div>';
            break;
        }
        case 'youtubeEmbed':
        case 'instagramEmbed':
        case 'xEmbed': {
            const embed = readEmbed(block.type,block.embedUrl);
            const provider = {youtubeEmbed:'YouTube',instagramEmbed:'Instagram',xEmbed:'X'}[block.type];
            const action = block.type === 'youtubeEmbed' ? 'Play on YouTube' : 'Load ' + provider + ' post';
            const player = embed && !editing
                ? '<div class="embedPlayer"><button type="button" class="button" data-embed-frame="'
                    + escape(embed.frame) + '" hidden>' + action + '</button></div>' : '';
            const link = embed ? '<a data-embed-link href="' + escape(embed.link) + '" target="_blank" rel="noopener noreferrer">Open on '
                + provider + '</a>' : '';
            const preview = editing ? '<p>' + (embed ? 'Open the page preview to load this embed.' : 'Paste a public ' + provider + ' URL in Block properties.') + '</p>' : '';
            content = '<div class="surface siteEmbed embed-' + block.type + '"><span class="siteBadge">' + provider + '</span>'
                + (block.heading ? '<h2>' + field('heading') + '</h2>' : '') + preview + player + link + '</div>';
            break;
        }
        case 'product':
        case 'pricing':
            content = '<article class="card sampleOffer">' + (block.type === 'product' ? primaryImage() : '')
                + '<div><h2>' + field('heading') + '</h2><strong class="price">' + field('price') + '</strong><p>'
                + field('text',true) + '</p>' + (block.details ? '<p class="sampleOfferDetails">' + field('details',true) + '</p>' : '')
                + link(block,field,editing) + '</div></article>';
            break;
        case 'faq':
            content = '<div class="surface faqPanel"><h2>' + field('heading') + '</h2><details open><summary>' + field('question')
                + '</summary><p>' + field('text',true) + '</p></details><details><summary>' + field('secondHeading')
                + '</summary><p>' + field('secondText',true) + '</p></details></div>';
            break;
        case 'stats':
            content = '<div class="columns"><article><strong class="price">' + field('heading') + '</strong><p>' + field('text',true)
                + '</p></article><article><strong class="price">' + field('secondHeading') + '</strong><p>' + field('secondText',true) + '</p></article></div>';
            break;
    }
    if (!style?.background || !source) return content;
    return imageBackground(content,source,previewImage,style,lazy,priority);
}

export function renderBlock(block, previewImage, editing = false, siteMotion = null, themeControl = '', lazy = true, priority = false) {
    const content = blockContent(block,previewImage,editing,themeControl,lazy,undefined,priority);
    const styles = [['backgroundGradient','--block-bg'],['buttonGradient','--block-button'],['textGradient','--block-text']]
        .map(([key,css]) => [css,gradientCss(block[key])]).filter(([,value]) => value);
    for (const [key,value] of Object.entries(readBlockSpacing(block.spacing))) {
        styles.push([blockSpacingFields[key][1],value + 'px']);
    }
    const standaloneBackground = block.backgroundGradient && !['hero','splitHero','header','footer','cta','contact','map','pricing','product','form','newsletter','columns','stats','faq',...Object.keys(mediaBlocks)].includes(block.type);
    const motion = editing ? null : blockMotion(block,siteMotion);
    if (motion) styles.push(['--motion-duration',motion.duration + 'ms'],['--motion-delay',motion.delay + 'ms']);
    const motionAttributes = motion ? ' data-motion="' + motion.effect + '" data-motion-trigger="' + motion.trigger + '"'
        + (motion.repeat ? ' data-motion-repeat' : '') : '';
    const layout = sectionLayouts.has(block.layout) ? ' section-' + block.layout : '';
    const sticky = block.type === 'header' && block.navigation?.sticky === true && typeof block.html !== 'string' ? ' siteStickyHeader' : '';
    const anchor = validAnchor(block.anchor) ? ' id="' + block.anchor + '"' : '';
    const chrome = block.layout === 'topbar' && ['header','cta'].includes(block.type) ? 'topbar'
        : ['header','footer'].includes(block.type) ? block.type : '';
    return '<section' + anchor + ' class="align-' + block.align + layout + sticky + (standaloneBackground ? ' blockBackground' : '') + '"' + motionAttributes
        + (chrome ? ' data-site-chrome="' + chrome + '"' : '')
        + (styles.length ? ' style="' + styles.map(([key,value]) => key + ':' + value).join(';') + '"' : '') + '>' + content + '</section>';
}

export function themeVariables(t, size = t.buttonSize) {
    const {buttonPadding,buttonSize,bodyTypeface,headingTypeface,...variables} = t;
    const preset = buttonSizes[size] ?? buttonSizes.normal;
    const padding = buttonPadding?.[size];
    return Object.entries(variables).map(([key,value]) => {
        const css = '--' + key.replace(/[A-Z]/g, character => '-' + character.toLowerCase());
        const setting = key.endsWith('Gradient') ? gradientCss(value) : typeof value === 'number' ? value + 'px' : value;
        return css + ':' + (setting || 'initial');
    }).join(';') + ';--heading-ink:' + (t.textGradient ? 'transparent' : 'var(--ink)')
        + ';--body-family:' + (typefaces[bodyTypeface]?.stack ?? typefaces.system.stack)
        + ';--heading-family:' + (typefaces[headingTypeface]?.stack ?? 'initial')
        + `;--button-padding-block:${padding?.block ?? preset.block}px;--button-padding-inline:${padding?.inline ?? preset.inline}px;--button-font-size:${preset.font}`;
}

export const buttonStyles = `
.button{display:inline-block;margin-top:8px;background:var(--block-button,var(--button-gradient,var(--button)));color:var(--button-ink);border:var(--button-border) solid var(--border);border-radius:var(--button-radius);text-decoration:none;padding:var(--button-padding-block) var(--button-padding-inline);font:650 var(--button-font-size)/1.4 var(--body-family,system-ui,sans-serif)}
.button:hover{background:var(--button-hover);color:var(--button-ink)}.button:disabled{opacity:.6}
`;

export function pageStyles(t) {
    const variables = themeVariables(t);
    return `:root,:host{${variables}}
*{box-sizing:border-box}body,.componentPreview{margin:0;background:var(--background);color:var(--ink);font:1rem/1.6 var(--body-family,system-ui,sans-serif);overflow-wrap:anywhere}
main{display:flow-root;width:min(100% - clamp(32px,7vw,96px),1180px);margin:auto;padding:0 0 clamp(36px,8vw,64px)}
.siteLayoutRegion{display:flow-root;width:min(100% - clamp(32px,7vw,96px),1180px);margin:auto}
main:has(+ [data-site-layout-region=footer]){padding-bottom:0}
[data-site-layout-region=footer]{padding-bottom:clamp(36px,8vw,64px)}
html[data-site-width=full] body>.siteLayoutRegion{width:100%;--site-gutter:clamp(16px,4vw,48px)}
[data-edit-layout]{display:block;margin-block:4px;border:1px solid var(--border);border-radius:6px;background:var(--card);color:var(--ink);font:600 12px system-ui;padding:5px 8px;cursor:pointer}
html[data-site-width=full] body>main{width:100%;--site-gutter:clamp(16px,4vw,48px)}
section{min-width:0;margin:0}.align-center{text-align:center}.align-right{text-align:right}
.builderElementIcon{display:inline-flex;width:1.12em;height:1.12em;vertical-align:-.12em;margin-inline-end:.3em}
.builderElementIcon:only-child{margin-inline-end:0}.builderElementIcon svg{width:100%;height:100%}
.builderElementIcon[data-icon-position=after]{margin-inline: .3em 0}
.builderElementIcon[data-icon-position=inside]{margin-inline:.26em}
@media(prefers-reduced-motion:no-preference){
    :is(.button,button,a) .builderElementIcon[data-icon-animation]{transition:transform .22s ease}
    :is(.button,button,a):is(:hover,:focus-visible) .builderElementIcon[data-icon-animation=nudge]{transform:translateX(4px)}
    :is(.button,button,a):is(:hover,:focus-visible) .builderElementIcon[data-icon-animation=lift]{transform:translateY(-4px)}
    :is(.button,button,a):is(:hover,:focus-visible) .builderElementIcon[data-icon-animation=scale]{transform:scale(1.25)}
    :is(.button,button,a):is(:hover,:focus-visible) .builderElementIcon[data-icon-animation=tilt]{transform:rotate(-16deg)}
    :is(.button,button,a):is(:hover,:focus-visible) .builderElementIcon[data-icon-animation=spin]{transform:rotate(360deg)}
}
h1,h2,h3,h4,p,figure{margin:0}h1,h2,h3,h4{line-height:1.13}h1{font-size:clamp(1.875rem,calc(var(--font-scale,1)*6.5vw),4.75rem);letter-spacing:-.045em}
p,figcaption,address{margin-top:8px}.surface,.blockBackground{padding:20px;border-radius:var(--card-radius);background:var(--block-bg,var(--section-gradient,var(--card)));border:var(--card-border) solid var(--border)}
.hero{padding:clamp(20px,6vw,72px)}
.hero p{font-size:clamp(1rem,calc(var(--font-scale,1)*2.3vw),1.5rem);margin-bottom:16px}
a{color:var(--link)}a:hover{color:var(--link-hover)}a:focus-visible,button:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
${buttonStyles}
.columns{display:grid;grid-template-columns:minmax(0,1fr);gap:14px}
.columns article,.card{padding:var(--card-padding-block,20px) var(--card-padding-inline,20px);border-radius:var(--card-radius);border:var(--card-border) solid var(--border);background:var(--block-bg,var(--card-gradient,var(--card)))}
.columns article:hover,.card:hover{background:var(--card-hover)}
.mediaGrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,180px),1fr));gap:14px;margin-top:8px}
.mediaItem.card{padding:0;min-width:0;overflow:hidden}.mediaItem :is(img,video){width:100%;display:block;aspect-ratio:16/9;object-fit:cover;border-radius:0}
.mediaItem video{background:#152032;object-fit:contain}.mediaCopy{padding:var(--card-padding-block,16px) var(--card-padding-inline,16px)}
.siteEmbed{display:grid;justify-items:start;gap:12px}.siteEmbed :is(h2,p){margin:0}
.embedPlayer{width:min(100%,760px)}.embedPlayer button[hidden]{display:none}
.embedPlayer iframe{display:block;width:100%;aspect-ratio:16/9;border:0;border-radius:var(--radius);background:var(--surface)}
:is(img,video,iframe,.siteMap)[data-media-pending]{background-image:var(--media-placeholder,linear-gradient(110deg,var(--card) 18%,var(--border) 50%,var(--card) 82%));background-size:cover;background-position:center}
.embed-instagramEmbed .embedPlayer,.embed-xEmbed .embedPlayer{width:min(100%,540px)}
.embed-instagramEmbed iframe,.embed-xEmbed iframe{aspect-ratio:auto;height:560px}
.siteCollection{padding-block:8px}.siteCollection h2{font-size:clamp(1.5rem,calc(var(--font-scale,1)*3vw),2.375rem);margin-block-end:12px}
.siteCollection .mediaCopy h3{margin-top:4px}.siteBadge{display:inline-block;font-size:.78em;font-weight:700;letter-spacing:.035em;color:var(--link)}
.collection-featureGrid .mediaCopy,.collection-pricingGrid .mediaCopy,.collection-testimonialGrid .mediaCopy{padding:var(--card-padding-block,clamp(16px,2.4vw,26px)) var(--card-padding-inline,clamp(16px,2.4vw,26px))}
.collection-pricingGrid article:has(.siteBadge){outline:1px solid var(--accent);outline-offset:-1px}
.collection-pricingGrid .planPrice{font-size:clamp(1.375rem,calc(var(--font-scale,1)*3vw),2.125rem);font-weight:750;letter-spacing:-.04em}
.collection-testimonialGrid .mediaItem img{width:48px;height:48px;border-radius:50%;margin:var(--card-padding-block,16px) var(--card-padding-inline,16px) 0;object-fit:cover}
.collection-testimonialGrid blockquote{padding:0;border:0;margin:0 0 12px}
.collection-brandStrip .mediaGrid{grid-template-columns:repeat(auto-fit,minmax(min(100%,128px),1fr));text-align:center}
.collection-brandStrip .mediaItem{background:transparent;border:1px solid var(--border)}
.collection-brandStrip .mediaItem img{width:min(150px,80%);height:48px;object-fit:contain;margin:14px auto 0}
.collection-portfolioGrid .mediaItem img{aspect-ratio:4/3}
.mediaTrack{display:flex;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:thin}.mediaTrack>.mediaItem{flex:0 0 100%;scroll-snap-align:start}
.mediaSliderControls{display:flex;gap:12px;justify-content:center;align-items:center;margin-top:6px}
.mediaSliderControls button{font:inherit;color:var(--ink);background:var(--card);border:1px solid var(--border);border-radius:var(--button-radius);width:32px;cursor:pointer}
img{max-width:100%;height:auto;vertical-align:middle;border-radius:var(--card-radius)}blockquote{margin:0;border-inline-start:3px solid var(--accent);padding:4px 16px}
.siteNav,.siteNav nav{display:flex;align-items:center;flex-wrap:wrap;gap:12px}.siteNav{justify-content:space-between}.siteNav a{text-decoration:none}
.siteBrand{display:flex;align-items:center;gap:9px;color:inherit;text-decoration:none;font-weight:700}
.siteBrandName{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
.siteBrand img{width:auto;height:auto;max-width:min(200px,40vw);max-height:var(--brand-logo-height,36px);object-fit:contain;border-radius:0}

.siteHeader{padding:var(--menu-padding-block,10px) var(--menu-padding-inline,12px);gap:8px;font-size:var(--menu-font-size,inherit);
    border-radius:var(--menu-radius,var(--site-header-radius,0px));position:relative;z-index:2}
.siteHeader:has(.siteDropdown[open],.siteThemePicker [aria-expanded=true],.siteSearch :is([aria-expanded=true],form:focus-within)){z-index:4}
.siteHeader .siteBrand{flex:1;min-width:0;line-height:1.2}
.siteHeader .siteBrand img{flex:none}
.siteStickyHeader,.siteLayoutRegion:has(> .siteStickyHeader){position:sticky;inset-block-start:0;z-index:10}
.siteLayoutRegion > .siteStickyHeader{position:relative;z-index:auto}
.siteStickyHeader > .siteHeader{background-color:var(--card)}
.siteHeader:has(> .siteSearch + .siteThemeSwitch,> .siteThemeSwitch + .siteSearch){justify-content:flex-start}
.siteHeader > .siteNavigation + :is(.siteSearch,.siteThemeSwitch):has(+ :is(.siteSearch,.siteThemeSwitch)){margin-inline-start:auto}

.siteRibbon{display:grid;grid-template-rows:1fr;transition:grid-template-rows .22s ease;overflow-anchor:none;color:var(--ink)}
.siteRibbon[data-collapsed]{grid-template-rows:0fr;visibility:hidden}
.siteRibbon>div{min-height:0;overflow:hidden}
.siteRibbonContent{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:2px 12px;padding:4px 10px;
    margin-block-end:var(--ribbon-gap,0px);border-radius:var(--topbar-radius,var(--ribbon-radius,var(--site-topbar-radius,0px)));
    background:var(--card);font-size:var(--ribbon-font-size,.85rem);text-align:start}
.siteRibbon nav{display:flex;flex-wrap:wrap;align-items:center;gap:2px 10px}
.siteRibbon :is(a,.siteRibbonLink){
    display:inline-flex;align-items:center;gap:.4em;min-height:36px;color:inherit;text-decoration:none;
    border:var(--ribbon-link-border,var(--ribbon-link-default,0px)) solid var(--border);border-radius:4px
}
.siteRibbon :is(a,.siteRibbonLink) > .builderElementIcon{flex:none;margin:0}
.siteRibbon a:hover{background:color-mix(in srgb,currentColor 10%,transparent)}
.ribbon-centered .siteRibbonContent{justify-content:center;text-align:center}
.ribbon-dark .siteRibbonContent{background:#18243a;color:#fff}
.ribbon-accent .siteRibbonContent{background:var(--button);color:var(--button-ink)}
.ribbon-gradient .siteRibbonContent{background:var(--section-gradient,linear-gradient(105deg,var(--card),var(--background)))}
.ribbon-pills a{border-radius:999px;background:var(--background);padding-inline:10px}
.ribbon-outlined .siteRibbonContent{background:transparent;border:1px solid var(--border)}
.ribbon-minimal .siteRibbonContent{background:transparent;border-bottom:1px solid var(--border)}
.ribbon-stacked .siteRibbonContent{flex-direction:column;align-items:center;text-align:center}
.ribbon-chips{--ribbon-link-default:1px}
.ribbon-chips :is(a,.siteRibbonLink){border-radius:4px;padding-inline:6px}
@media(prefers-reduced-motion:reduce){.siteRibbon{transition:none}}
.siteHeader .siteNavigation{order:1;flex:1 0 100%;min-width:0;align-items:stretch;flex-direction:column;gap:3px}
.siteHeader .siteNavigation > :is(a:not(.button),.siteMenuLabel),.siteHeader .siteDropdown summary{
    background:var(--background);border-radius:var(--item-radius,8px)}
.siteHeader .siteNavigation > :is(a:not(.button),.siteMenuLabel):hover,.siteHeader .siteDropdown summary:hover,
.siteHeader .siteDropdown[open] > summary{background:var(--card-hover)}
.siteHeader .siteDropdown > div{margin-block-start:4px}
.siteHeader .siteDropdown > div > img{display:block;margin-block-start:8px}

.siteHeader[data-menu-ready] .siteMenuToggle[aria-expanded=false] + .siteNavigation{display:none}
.siteHeader nav > :is(a:not(.button),.siteMenuLabel),.siteDropdown summary{padding:var(--item-padding-block,6px) var(--item-padding-inline,4px);border-radius:var(--item-radius,4px)}
.siteHeader .button{margin:0}
.siteHeader .siteNavigation > :is(a,.siteDropdown) :focus-visible,.siteHeader .siteNavigation > a:focus-visible{outline-offset:-2px}
.siteHeader.menu-bold{border-width:1px}
.siteDropdown{position:relative}.surface .siteDropdown{margin:0}
.siteDropdown summary{display:flex;align-items:center;justify-content:space-between;gap:.3em;list-style:none;cursor:pointer;color:var(--link)}
.siteDropdown summary.dropdown-icon-left{justify-content:flex-start}
.siteDropdown summary::-webkit-details-marker{display:none}
.siteDropdown summary .builderElementIcon{flex:none;width:1em;height:1em}
.siteDropdownIndicator{display:inline-flex;flex:none}.siteDropdown[open] > summary .siteDropdownIndicator{transform:rotate(180deg)}
.siteDropdown > div{position:static;z-index:5;min-width:0;padding:var(--dropdown-padding,6px);
    background:var(--background);border:1px solid var(--border);border-radius:var(--dropdown-radius,var(--site-header-radius,0px))}
.siteDropdown :is(a,.siteMenuLabel){display:block;padding:var(--item-padding-block,6px) var(--item-padding-inline,6px);border-radius:var(--item-radius,4px)}.siteDropdown a:hover{background:var(--card-hover)}
.siteDropdown > div > img{max-width:160px;aspect-ratio:4/3;object-fit:cover}
.siteDropdownNested > div{position:static;min-width:0;box-shadow:none;margin-inline-start:8px;border-width:0 0 0 1px;border-radius:var(--dropdown-radius,0)}
.siteDropdownMega{position:static}
.siteDropdownMega > div{display:grid;grid-template-columns:1fr;gap:12px;inset-inline:0;padding:var(--dropdown-padding,16px)}
.siteDropdownMega > div strong{display:block;padding:6px}
.siteHeader [hidden]{display:none!important}
.siteNavIcon{flex:none;display:inline-grid;place-items:center;width:44px;height:44px;padding:0;color:var(--ink);
    background:var(--background);border:1px solid var(--border);border-radius:var(--button-radius);cursor:pointer}
.siteNavIcon:hover,.siteNavIcon[aria-expanded=true]{background:var(--card-hover)}
.siteNavIcon .builderElementIcon{width:20px;height:20px;margin:0}
.siteMenuToggle > [data-fm-icon=X],.siteMenuToggle > svg{display:none;width:20px;height:20px}
.siteMenuToggle[aria-expanded=true] > [data-fm-icon=Menu]{display:none}
.siteMenuToggle[aria-expanded=true] > :is([data-fm-icon=X],svg){display:inline-flex}
.siteHeader:has(.siteMenuToggle[aria-expanded=true]) .siteNavigation{border-block-start:1px solid var(--border);padding-block-start:8px}
.siteHeader .siteNavigation > :is(a:not(.button),.siteMenuLabel),.siteHeader .siteDropdown summary{
    display:flex;align-items:center;min-height:44px;padding-inline:var(--item-padding-inline,10px)}
.siteHeader .siteDropdown a{display:flex;align-items:center;min-height:44px}
.siteHeader .siteNavigation > a.button{display:flex;align-items:center;justify-content:center;min-height:44px;margin-block-start:5px}
.siteSearch{position:relative;min-width:0;max-width:100%}
.siteSearch:is(.search-header-start,.search-header-end):not(:has([data-search-toggle])){flex:0 0 100%}
.siteSearch.search-header-end:not(:has([data-search-toggle])){order:2}
.siteSearchField{display:flex;align-items:center;color:var(--ink);background:var(--input);
    border:1px solid var(--border);border-radius:999px}
.siteSearchField:focus-within{border-color:var(--accent);box-shadow:0 0 0 2px color-mix(in srgb,var(--accent) 24%,transparent)}
.siteSearchField button{flex:none;display:grid;place-items:center;width:42px;height:42px;padding:0;border:0;border-radius:50%;
    background:transparent;color:inherit;cursor:pointer}
.siteSearchField button:hover{background:var(--card-hover)}
.siteSearchField button:focus-visible{outline:2px solid var(--accent);outline-offset:-3px}
.siteSearchField button .builderElementIcon{width:17px;height:17px;margin:0}
.siteSearchField input{appearance:none;flex:1;min-width:0;width:100%;min-height:42px;padding:4px 12px 4px 0;
    font:inherit;font-size:.9rem;color:inherit;background:transparent;border:0;outline:0}
.siteSearchField input::placeholder{color:color-mix(in srgb,var(--ink) 70%,transparent);opacity:1}
.siteSearchField.search-icon-right input{padding-inline:12px 0}
.siteSearchResults,.siteSearchStatus{margin:6px 0 0;padding:4px;background:var(--background);
    border:1px solid var(--border);border-radius:var(--form-radius)}
.siteSearchResults{list-style:none}
.siteSearchResults a{display:flex;align-items:center;min-height:44px;padding:6px 10px;border-radius:var(--item-radius,4px)}
.siteSearchResults a:hover{background:var(--card-hover)}
.siteSearchStatus{display:block;padding:8px 12px;font-size:.85em}
.siteSearchStatus:empty{display:none}
.siteSearchResults:not([hidden]) + .siteSearchStatus{position:absolute;width:1px;height:1px;padding:0;border:0;overflow:hidden;clip-path:inset(50%)}
@media(max-width:700px){
    .siteStickyHeader .siteNavigation{max-block-size:60dvh;overflow-y:auto}
    .siteHeader > .siteSearch:has([data-search-toggle]){position:static}
    .siteHeader > .siteSearch:has([data-search-toggle]) form{position:absolute;z-index:6;inset:100% 8px auto;
        padding:6px;background:var(--background);border:1px solid var(--border);border-radius:var(--form-radius)}
}
.splitHero{display:grid;grid-template-columns:minmax(0,1fr);gap:clamp(14px,4vw,45px);align-items:center;padding:clamp(20px,4vw,50px)}
.splitHero h1{font-size:clamp(2rem,calc(var(--font-scale,1)*5vw),3.875rem)}.splitHero img{width:100%;aspect-ratio:4/3;object-fit:cover}
.siteEyebrow{font-size:.78em;letter-spacing:.12em;text-transform:uppercase;font-weight:750;color:var(--link);margin:0 0 8px}
.siteActions{display:flex;align-items:baseline;flex-wrap:wrap;gap:12px}
@media(min-width:701px){
    .splitHero{grid-template-columns:minmax(0,1.1fr) minmax(0,1fr)}
    .siteHeader{padding:var(--menu-padding-block,12px) var(--menu-padding-inline,16px);gap:12px}
    .siteHeader .siteBrand{flex:0 1 auto}
    .siteHeader.menu-centered{justify-content:center}.siteHeader .siteMenuToggle{display:none}
    .siteHeader .siteNavigation,.siteHeader[data-menu-ready] .siteMenuToggle[aria-expanded=false] + .siteNavigation{
        display:flex;order:0;flex:0 1 auto;align-items:center;flex-direction:row;gap:6px 14px}
    .siteHeader:has(.siteMenuToggle[aria-expanded=true]) .siteNavigation{border:0;padding:0}
    .siteHeader .siteNavigation > :is(a:not(.button),.siteMenuLabel),.siteHeader .siteDropdown summary{min-height:0;padding-inline:var(--item-padding-inline,4px);background:transparent}
    .siteHeader .siteDropdown a{display:block;min-height:0}
    .siteHeader .siteDropdown > div{margin-block-start:0}
    .siteHeader .siteNavigation > a.button{display:inline-block;min-height:0;margin-block-start:0}
    .siteSearch:not(:has([data-search-toggle])){width:clamp(148px,18vw,230px)}
    .siteSearch:is(.search-header-start,.search-header-end):not(:has([data-search-toggle])){flex:0 1 auto;order:0}
    .siteSearch:has([data-search-toggle]) form,.siteSearchResults,.siteSearchStatus:not(:empty){position:absolute;z-index:6;
        inset-inline-end:0;width:min(260px,70vw);box-shadow:0 10px 24px #0002}
    .siteSearch:is(.search-header-start,.search-menu-start) :is(form,.siteSearchResults,.siteSearchStatus){inset-inline:0 auto}
    .siteSearch:has([data-search-toggle]) form{margin-block-start:4px;padding:6px;border:1px solid var(--border);
        border-radius:var(--form-radius);background:var(--background)}
    .siteSearch:has([data-search-toggle]) :is(.siteSearchResults,.siteSearchStatus){position:static;width:auto;box-shadow:none}
    .siteSearch .siteSearchResults:not([hidden]) + .siteSearchStatus{position:absolute;width:1px}
    .siteDropdown > div{position:absolute;top:100%;inset-inline-start:0;min-width:min(160px,calc(100vw - 20px));max-width:calc(100vw - 20px);box-shadow:0 10px 32px #18243a33}
    .siteDropdown[data-align-end] > div{inset-inline: auto 0}
    .siteDropdownNested > div{inset-block-start:0;inset-inline:100% auto;margin:0;
        width:max-content;max-width:min(260px,calc(100vw - 20px));border-width:1px;
        border-radius:var(--dropdown-radius,var(--site-header-radius,0px))}
    .siteDropdownNested[data-align-end] > div{inset-inline:auto 100%}
    .siteDropdownNested > summary .siteDropdownIndicator,
    .siteDropdownNested[open] > summary .siteDropdownIndicator{transform:rotate(-90deg)}
    .siteDropdownNested:dir(rtl) > summary .siteDropdownIndicator,
    .siteDropdownNested[data-align-end] > summary .siteDropdownIndicator{transform:rotate(90deg)}
    .siteDropdownNested:dir(rtl)[data-align-end] > summary .siteDropdownIndicator{transform:rotate(-90deg)}
    .siteDropdownMega > div{grid-template-columns:repeat(auto-fit,minmax(min(100%,135px),1fr))}
}
.contactForm{display:grid;gap:8px;background:var(--block-bg,var(--form));border:var(--form-border) solid var(--border);border-radius:var(--form-radius);padding:20px}
.contactForm label{display:grid;min-width:0;gap:4px}.contactForm .button{justify-self:start}.contactForm :is(input,textarea,select){width:100%;font:inherit;color:var(--ink);background:var(--input);padding:8px;border:var(--form-border) solid var(--border);border-radius:var(--form-radius)}
.formFieldsLayout{container:form-layout / inline-size}
.formFieldsGrid{display:grid;gap:10px 12px;grid-template-columns:minmax(0,1fr)}
.formFieldSlot{min-width:0;container:form-field / inline-size}
.contactForm fieldset{margin:0;min-width:0;border:0;padding:0}
.contactForm .formField > :is(input,select,textarea){min-width:0}
@container form-layout (min-width:460px){
    .formFieldsGrid{grid-template-columns:repeat(12,minmax(0,1fr))}
    .formColumns-2,.formColumns-3{--form-auto-span:6}
    .formFieldSlot{grid-column-end:span var(--form-span,var(--form-auto-span,12))}
    .formWidth-third,.formWidth-half{--form-span:6}
    .formWidth-twoThirds,.formWidth-full{--form-span:12}
    .formNewRow{grid-column-start:1}
    @media(min-width:460px){
        @container form-field (min-width:255px){
            .contactForm .formLabels-beside > .formField{
                grid-template-columns:minmax(5rem,1fr) minmax(0,2fr);align-items:start;gap:8px
            }
            .formLabels-beside .formField > span:first-child{padding-block-start:.55em}
        }
    }
}
@container form-layout (min-width:700px){
    .formColumns-3{--form-auto-span:4}
    .formWidth-third{--form-span:4}
    .formWidth-twoThirds{--form-span:8}
}
.contactForm :is(input,select):not([type=checkbox],[type=radio]),.contactForm .button,.mediaSliderControls button{min-height:44px}
.mediaSliderControls button{width:44px}
.contactForm textarea{min-height:6rem;resize:vertical}.price{display:block;font-size:1.75rem;margin-top:8px}.siteMap,.surface iframe{display:block;width:100%;min-height:280px;border:0}.surface details{margin-top:8px}
h1,h2,h3,h4{font-family:var(--heading-family,var(--body-family));background-image:var(--block-text,var(--text-gradient,none));background-clip:text;color:var(--heading-ink,var(--ink))}
section[style*="--block-text:"] :is(h1,h2,h3,h4,p,address,strong){background-image:var(--block-text);background-clip:text;color:transparent}
hr{border:0;border-top:1px solid var(--border)}.space-small{height:16px}.space-medium{height:32px}.space-large{height:64px}
@media(min-width:601px){.columns{grid-template-columns:repeat(2,minmax(0,1fr))}}
${sectionStyles}
${footerStyles}
${formStyles}
img.builderStyledImage{
    padding:var(--image-padding,0px);border:var(--image-border-width,0px) solid var(--image-border-color,var(--border));
    border-radius:var(--image-radius,var(--card-radius));opacity:var(--image-opacity,1);
    height:var(--image-height,auto);object-fit:var(--image-fit,contain);object-position:var(--image-position,center)
}
.builderStyledImage[style*="--image-height:"]{width:100%;height:var(--image-height);aspect-ratio:auto}
.builderImageBackground{
    position:relative;isolation:isolate;display:grid;align-items:center;overflow:hidden;
    min-height:var(--image-height,280px);padding:var(--image-padding,0px);
    border:var(--image-border-width,0px) solid var(--image-border-color,var(--border));border-radius:var(--image-radius,var(--card-radius))
}
.builderImageLayer{position:absolute;inset:calc(-1 * var(--image-parallax-inset,0px)) 0;z-index:-1;
    opacity:var(--image-opacity,1);transform:translateY(var(--image-parallax-offset,0px));pointer-events:none}
.builderImageLayer img{display:block;width:100%;height:100%;object-fit:var(--image-fit,cover);object-position:var(--image-position,center);border-radius:0}
.mediaItem .builderImageLayer img{aspect-ratio:auto;height:100%;object-fit:var(--image-fit,cover)}
.builderImageContent > :is(.surface,.card){background:transparent}
.builderImageContent .splitHero{grid-template-columns:minmax(0,1fr)}
@media(prefers-reduced-motion:reduce){.builderImageLayer{inset-block:0;transform:none}}
`;
}

const editingStyles = `
[data-edit-brand]{display:grid;place-items:center;flex:none;width:28px;height:28px;padding:4px;border:1px solid var(--border);border-radius:6px;background:var(--card);color:var(--ink);cursor:pointer}
[data-edit-brand]:hover{background:var(--card-hover)}[data-edit-brand] svg{width:16px;height:16px}
main > section{cursor:pointer}
main > section:not(.siteStickyHeader){position:relative}
html[data-source-open] main > section:hover,main > [data-selected]{outline:1px dashed var(--accent);outline-offset:3px}
main iframe{pointer-events:none}
main a{cursor:default}
[data-icon-drop]{outline:2px solid var(--accent);outline-offset:3px}
[data-edit-icon]{cursor:pointer;pointer-events:auto}
[data-edit-icon]:is(:hover,:focus-visible){outline:1px solid var(--accent);outline-offset:3px;border-radius:2px}
[data-field]{pointer-events:auto;cursor:text;border-radius:2px;white-space:pre-wrap}
[data-field]:empty{display:inline-block;min-width:2ch}
[data-field]:is(:hover,:focus-visible,[contenteditable]){outline:1px solid var(--accent);outline-offset:2px}
[data-field][contenteditable]{color:var(--ink);background:var(--background)}
[data-block-controls]{position:absolute;z-index:2;inset-block-start:0;inset-inline-end:0;display:flex;gap:1px;
    transform:translateY(-50%);padding:2px;border-radius:5px;background:var(--background);box-shadow:0 0 0 1px var(--border)}
main > section:first-child > [data-block-controls]{transform:none}
section:not(:hover):not(:focus-within):not([data-selected]) > [data-block-controls]{visibility:hidden}
[data-block-controls] button{display:grid;place-items:center;width:24px;height:24px;padding:0;border:0;border-radius:3px;
    color:var(--ink);background:transparent;cursor:pointer}
[data-block-controls] button:hover{color:var(--accent);background:var(--card-hover)}
[data-block-controls] [data-block-delete]:hover{color:#c2284b}[data-block-controls] [data-block-delete]:focus-visible{color:#c2284b}
[data-block-controls] button:disabled{opacity:.35;cursor:default}
[data-block-grip]{cursor:grab!important;touch-action:none}
[data-block-grip]:active{cursor:grabbing!important}
[data-block-controls] svg{width:15px;height:15px}
[data-control-grip]{cursor:grab!important;touch-action:none}
[data-placing-control] [data-control-grip]{cursor:grabbing!important}
[data-placing-control] [data-block-controls]{visibility:hidden}
[data-control-markers]{position:fixed;inset:0;z-index:30;pointer-events:none;overflow:hidden}
[data-control-slot]{position:absolute;transform:translate(-50%,-50%);border-radius:3px;background:var(--accent);opacity:.4}
[data-control-slot][data-drop-active]{opacity:1;box-shadow:0 0 0 3px var(--background)}
`;

export function siteStyles(theme, appearance) {
    const light = readTheme(theme);
    const {mode,dark,fontSize,componentRadius,componentPaddingBlock,componentPaddingInline,headerRadius,topBarRadius,footerRadius} = readAppearance(appearance);
    const palettes = `html:is([data-site-theme="light"],[data-site-theme="system"]){${themeVariables(light)};color-scheme:light}
html[data-site-theme="dark"]{${themeVariables(dark)};color-scheme:dark}
@media(prefers-color-scheme:dark){html[data-site-theme="system"]{${themeVariables(dark)};color-scheme:dark}}
` + (mode === 'system'
        ? `@media(prefers-color-scheme:dark){html:not([data-site-theme]){${themeVariables(dark)};color-scheme:dark}}`
        : '');
    return pageStyles(mode === 'dark' ? dark : light) + palettes + motionStyles + `
:root{color-scheme:${mode === 'dark' ? 'dark' : 'light'};font-size:${fontSize}px;--font-scale:${fontSize / 16};
    --site-component-radius:${componentRadius === null ? 'var(--card-radius)' : componentRadius + 'px'};
    --site-header-radius:${headerRadius}px;--site-topbar-radius:${topBarRadius}px;--site-footer-radius:${footerRadius}px;
    ${componentPaddingBlock === null ? '' : '--site-component-padding-block:' + componentPaddingBlock + 'px;'}
    ${componentPaddingInline === null ? '' : '--site-component-padding-inline:' + componentPaddingInline + 'px;'}}
body{overflow-x:clip}
body>main{--site-section-gap:clamp(20px,4vw,56px)}
body>[data-site-layout-region=header]+main>section:first-child{margin-block-start:clamp(12px,2vw,28px)}
body>main>section + section{margin-block-start:var(--site-section-gap)}
body>main>section:has(> h2) + section:has(> p){margin-block-start:8px}
body>main>section[id]{scroll-margin-top:clamp(96px,14vw,156px)}
body>[data-site-layout-region=footer]{margin-block-start:clamp(24px,5vw,72px);padding-block-end:clamp(16px,3vw,36px)}
body>[data-site-layout-region=header] .siteHeader{border-block-end:1px solid var(--border)}
body>[data-site-layout-region=footer] .siteFooter{border-block-start:1px solid var(--border);gap:16px 32px}
body .siteFooter p{max-inline-size:54ch}
body .splitHero p:not(.siteEyebrow),body .hero p{max-inline-size:56ch}
body :is(.align-center .splitHero,.align-center .hero) p{margin-inline:auto}
body .mediaGrid{gap:clamp(14px,2vw,28px)}
body section:not(.section-list) > .collection-portfolioGrid .mediaItem{display:flex;flex-direction:column}
body section:not(.section-list) > .collection-portfolioGrid .mediaCopy{
    display:flex;flex:1;flex-direction:column;align-items:flex-start;gap:6px
}
body section:not(.section-list) > .collection-portfolioGrid .mediaCopy > .button{margin-block-start:auto}
body .collection-portfolioGrid .mediaCopy > p{margin-block-end:10px}
.siteThemeSwitch,.siteContact,.sitePrivacy,.siteInsights{margin:12px auto;width:min(100% - 32px,1060px)}
.siteThemeSwitch{width:max-content;max-width:100%}
:is(header,.siteRibbonContent,.section-topbar .sampleCta) .siteThemeSwitch{margin:0;flex:none}.siteThemeSwitch[hidden]{display:none}
button.siteThemeSwitch,.siteThemeSwitch > [data-theme-trigger]{
    display:inline-flex;align-items:center;justify-content:center;gap:5px;min-width:44px;min-height:44px;padding:0 10px;
    color:var(--ink);background:var(--background);border:1px solid var(--border);border-radius:var(--button-radius);cursor:pointer
}
.siteThemeSwitch > [data-theme-trigger]:is(:hover,[aria-expanded=true]),button.siteThemeSwitch:hover{background:var(--card-hover)}
.siteNavigation > .siteThemeSwitch{align-self:flex-start}
@media(min-width:701px){.siteNavigation > .siteThemeSwitch{align-self:center}}
button.siteThemeSwitch[data-theme-borderless],.siteThemeSwitch[data-theme-borderless] > [data-theme-trigger]{border:0}
button.siteThemeSwitch[data-theme-shape=circle],.siteThemeSwitch[data-theme-shape=circle] > [data-theme-trigger]{
    width:44px;height:44px;padding:0;border-radius:50%
}
button.siteThemeSwitch[data-theme-shape=square],.siteThemeSwitch[data-theme-shape=square] > [data-theme-trigger]{border-radius:0}
.siteThemeSwitch[data-theme-shape=circle] [data-theme-trigger] > [data-fm-icon=ChevronDown]{display:none}
.siteThemeSwitch .builderElementIcon{margin:0;flex:none;width:18px;height:18px}
.siteThemeSwitch [data-fm-icon=ChevronDown]{width:14px;height:14px}
.siteThemeSwitch:not([data-theme-icon=light]) > [data-fm-icon=Sun],
.siteThemeSwitch:not([data-theme-icon=light]) [data-theme-trigger] > [data-fm-icon=Sun],
.siteThemeSwitch:not([data-theme-icon=dark]) > [data-fm-icon=Moon],
.siteThemeSwitch:not([data-theme-icon=dark]) [data-theme-trigger] > [data-fm-icon=Moon]{display:none}
.siteThemeChoices{
    position:fixed;inset:auto;z-index:20;box-sizing:border-box;margin:0;padding:5px;width:max-content;min-width:min(156px,calc(100vw - 16px));
    max-width:calc(100vw - 16px);max-height:calc(100dvh - 16px);overflow:auto;overscroll-behavior:contain;
    color:var(--ink);background:var(--background);border:1px solid var(--border);border-radius:var(--form-radius);
    box-shadow:0 8px 28px #0003
}
.siteThemeChoices > button{
    display:flex;align-items:center;gap:10px;width:100%;min-height:44px;padding:5px 10px;
    color:inherit;background:transparent;border:0;border-radius:4px;font:inherit;text-align:start;white-space:nowrap;cursor:pointer
}
.siteThemeChoices > button:is(:hover,[aria-pressed=true]){background:var(--card-hover)}
.siteThemeChoices > button[aria-pressed=true]::after{content:"✓";margin-inline-start:auto;padding-inline-start:8px;color:var(--link)}
.siteThemeChoices > button:focus-visible{outline:2px solid var(--accent);outline-offset:-2px}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section{padding-inline:var(--site-gutter)}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section:has(> :is(.surface,.contactForm,.siteRibbon,.sampleOffer,.builderImageBackground)){padding-inline:0}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section > :is(.surface,.contactForm,.sampleOffer,.builderImageBackground){padding-inline:var(--site-gutter)}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section > .siteRibbon .siteRibbonContent{padding-inline:var(--site-gutter)}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section > .siteHeader{padding-inline:max(var(--site-gutter),var(--menu-padding-inline,0px))}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section > .sampleOffer{padding-inline:max(var(--site-gutter),var(--card-padding-inline,0px))}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section > .builderImageBackground{padding-inline:max(var(--site-gutter),var(--image-padding,0px))}
html[data-site-width=full] body>:is(main,.siteLayoutRegion)>section > :is(.hero,.splitHero){padding-inline:max(var(--site-gutter),4vw)}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section{
    --component-corners:var(--component-radius,var(--site-component-radius));
    --component-vertical:var(--component-padding-block,var(--site-component-padding-block,var(--section-pad-block,clamp(18px,4vw,44px))));
    --component-horizontal:var(--component-padding-inline,var(--site-component-padding-inline,var(--section-pad-inline,clamp(16px,4vw,44px))));
    --component-inset:max(var(--site-gutter,0px),var(--component-horizontal))
}
html[data-site-width] body>main>section:has(> :is(.hero,.splitHero,.sampleCta)){
    --section-pad-block:clamp(28px,6vw,84px)
}
html[data-site-width] body>main>section:has(> :is(.siteCollection,.columns)){
    --section-pad-block:0px;--section-pad-inline:0px
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section:has(> .siteRibbon){
    --section-pad-block:4px;--section-pad-inline:12px
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section > :is(.surface,.contactForm,.sampleOffer,.builderImageBackground,.siteCollection,.columns),
html[data-site-width] body>:is(main,.siteLayoutRegion)>section > .siteRibbon .siteRibbonContent{
    padding-block:var(--component-vertical);padding-inline:var(--component-inset);
    border-radius:var(--component-corners)
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section > .siteHeader{
    padding-block:var(--component-padding-block,var(--menu-padding-block,var(--site-component-padding-block,14px)));
    padding-inline:max(var(--site-gutter,0px),var(--component-padding-inline,var(--menu-padding-inline,var(--site-component-padding-inline,14px))));
    border-radius:var(--component-radius,var(--menu-radius,var(--site-header-radius)))
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section > .siteRibbon .siteRibbonContent{
    border-radius:var(--topbar-radius,var(--ribbon-radius,var(--site-topbar-radius)))
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section[data-site-chrome=topbar] > :is(.siteHeader,.sampleCta),
html[data-site-width] body>:is(main,.siteLayoutRegion)>section[data-site-chrome=topbar] > .siteRibbon .siteRibbonContent{
    border-radius:var(--component-radius,var(--ribbon-radius,var(--site-topbar-radius)))
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section > .siteFooter{
    border-radius:var(--component-radius,var(--site-footer-radius))
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section:not(:has(> :is(.surface,.contactForm,.sampleOffer,.builderImageBackground,.siteCollection,.columns,.siteRibbon,.siteHeader))){
    padding-block:var(--component-padding-block,var(--site-component-padding-block,0px));
    padding-inline:max(var(--site-gutter,0px),var(--component-padding-inline,var(--site-component-padding-inline,0px)));
    border-radius:var(--component-corners)
}
html[data-site-width] body>:is(main,.siteLayoutRegion)>section[style*="--component-radius:"]:not([data-site-chrome]){--card-radius:var(--component-radius)}
html[data-site-width] body>main>.section-cover > .splitHero{padding:0}
html[data-site-width] body>main>.section-cover > .splitHero>div{padding:var(--component-vertical) var(--component-inset)}
.siteContact{display:flex;flex-wrap:wrap;gap:8px}
.siteContact a,.sitePrivacy button,.siteInsights button{font:inherit;color:var(--ink);background:var(--card);border:var(--form-border) solid var(--border);border-radius:var(--button-radius);padding:5px 12px;cursor:pointer}
.sitePrivacy,.siteInsights{box-sizing:border-box;background:var(--card);border:1px solid var(--border);border-radius:var(--card-radius);padding:12px}
.sitePrivacy label{display:block}.sitePrivacy button{margin:6px 6px 0 0}
.siteInsights{position:fixed;z-index:10;bottom:12px;right:12px;width:min(350px,calc(100% - 24px));max-height:45vh;overflow:auto;margin:0;box-shadow:0 8px 30px #0004}
.siteInsights small{display:block;margin-block:8px}
`;
}

export function siteScript() {
    return [startForms,startPageMotion,startSliders,startMenus,startImageParallax,startLazyMedia,startEmbeds,startThemeSwitch,startSiteFeatures,showLiveInsights].map(run => `(${run})(document);`).join('\n') + '\n';
}

export function pageHtml(page, previewImage = null, present = false, project = false, css = null) {
    const theme = readTheme(page.theme ?? {...defaultTheme,accent:page.accent,background:page.background,ink:page.ink,button:page.accent,link:page.accent});
    const editing = !!previewImage && !present;
    const site = page.site;
    const regions = page.contentOnly ? {header:[],footer:[]} : pageRegions(site,page);
    const customRegions = page.contentOnly ? {} : {
        header:pageRegionSource(site,page,'header'),footer:pageRegionSource(site,page,'footer'),
    };
    for (const key of ['header','footer']) if (customRegions[key] !== undefined) regions[key] = [];
    const combined = [...regions.header,...page.blocks,...regions.footer];
    const hasRuntime = !previewImage && (combined.some(block => blockMotion(block,page.motion))
        || readAppearance(page.site?.appearance).toggle
        || combined.some(block => !Object.hasOwn(block,'html') && (block.type === 'bannerSlider'
            || block.image || block.items?.some(item => item.src)
            || ['header','image','map'].includes(block.type) || Object.hasOwn(embedBlocks,block.type))));
    const appearance = readAppearance(site?.appearance);
    let leadImage = -1;
    if (!editing) {
        leadImage = combined.findIndex(block => !Object.hasOwn(block,'html') && block.type === 'splitHero' && block.image);
        if (leadImage < 0) leadImage = combined.findIndex(block =>
            !Object.hasOwn(block,'html') && (['article','product','cta','notFound'].includes(block.type) && block.image
                || block.type === 'image' && block.url));
    }
    const visitorToggle = appearance.toggle;
    let header = -1;
    if (visitorToggle && appearance.themePlacement !== 'below') {
        if (appearance.themePlacement === 'topbar') {
            header = combined.findIndex(block => typeof block.html !== 'string'
                && (block.type === 'header' && hasRibbon(block.navigation?.ribbon)
                    || block.type === 'cta' && block.layout === 'topbar'));
        }
        if (header === -1) header = combined.findIndex(block =>
            block.type === 'header' && block.layout !== 'topbar' && typeof block.html !== 'string');
        if (header === -1) header = combined.findIndex(block => block.layout === 'topbar'
            && ['header','cta'].includes(block.type) && typeof block.html !== 'string');
    }
    const style = css ?? siteStyles(theme,site?.appearance);
    const {mode} = appearance;
    const themeOverride = ['light','dark'].includes(page.previewTheme) ? ' data-site-theme="' + page.previewTheme + '"' : '';
    const searchableHeader = /\bsiteSearch\b/.test(customRegions.header ?? '') || combined.some(block => block.type === 'header'
        && (['icon','bar'].includes(block.navigation?.search) || /\bsiteSearch\b/.test(block.headerSource?.navigation ?? '')));
    const searchIndex = searchableHeader
        ? '<div data-site-search-index hidden>' + (site?.pages ?? [page]).map(item => {
            const terms = item.blocks.map(block => [block.heading,block.secondHeading].filter(Boolean).join(' ')).join(' ');
            const title = item.seo?.title || item.title;
            const href = item.id ? item.id + '.html' : '#';
            return '<a href="' + escape(href) + '" data-search-terms="' + escape(terms) + '">' + escape(title) + '</a>';
        }).join('') + '</div>' : '';
    const render = (block,index,editable) => renderBlock(block,previewImage,editable,page.motion,
        index === header ? appearance : null,appearance.lazy && index !== leadImage,index === leadImage);
    let themeInCustomHeader = false;
    const regionHtml = (key,offset) => {
        const custom = customRegions[key];
        if (custom === undefined && !regions[key].length) return '';
        let region = custom === undefined ? regions[key].map((block,index) => render(block,index + offset,false)).join('\n')
            : previewImage ? cleanSource(custom,previewImage).html : custom;
        if (key === 'header' && custom !== undefined && visitorToggle && header < 0) {
            const fragment = document.createElement('template');
            fragment.innerHTML = region;
            themeInCustomHeader = placeThemeSwitch(document.createElement('template'),fragment.content,appearance);
            region = fragment.innerHTML;
        }
        return '<div class="siteLayoutRegion" data-site-layout-region="' + key + '">'
            + (editing ? '<button type="button" data-edit-layout="' + key + '">Edit '
                + (page.overrides?.[key] ? 'page ' : 'shared ') + key + '</button>' : '')
            + region + '</div>';
    };
    const headerHtml = regionHtml('header',0);
    const footerHtml = regionHtml('footer',regions.header.length + page.blocks.length);
    const addTheme = header < 0 && !themeInCustomHeader;
    return `<!doctype html>
<html lang="en" data-site-mode="${mode}" data-site-width="${appearance.width}" data-motion-stagger="${appearance.motionStagger}"${themeOverride}>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
${site ? pageMetadata(page,site) : '<title>' + escape(page.title) + '</title>'}
${project ? '<link rel="stylesheet" href="css/site.css">\n<script src="js/site.js" defer></script>'
    : '<style>\n' + style.replace(/<\/style/gi,'<\\/style') + (editing ? editingStyles : '') + '</style>'}
</head>
<body>
${headerHtml}
<main>
${page.blocks.map((block,index) => render(block,index + regions.header.length,editing)).join('\n')}
</main>
${footerHtml}
${searchIndex}
${project && site ? siteAdditions(site,addTheme) : visitorToggle && addTheme ? themeSwitchMarkup(appearance) : ''}
${!project && hasRuntime ? '<script>' + siteScript() + '</script>' : ''}
</body>
</html>`;
}
