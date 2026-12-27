import { deliveryAttributes } from '../forms/formDelivery.js';
import { renderFooter } from '../footer/footerOptions.js';
import { themeSwitchMarkup } from '../publishing/publishing.js';
import { iconMarkup, readIconLayout } from '../components/elementIcons.js';
import { fieldAcceptsIcon, fieldIcon, inlineField } from '../components/inlineFields.js';
import { readImageStyle } from '../media/imageStyle.js';
import { defaultFormFields, readFormLayout, renderFormFields } from '../forms/formFields.js';
import { mediaBlocks } from '../media/media.js';
import { readEmbed } from '../media/embeds.js';
import { cleanSource } from '../source/sourceHtml.js';
import { blockMotion } from '../canvas/motion.js';
import { sectionLayouts } from '../presets/sectionPresets.js';
import { gradientCss } from '../themes/theme.js';
import { blockSpacingFields, readBlockSpacing } from '../canvas/blockSpacing.js';
import { articleSidebar, contactAddress, escape, headerContent, imageBackground, link, mapEmbed,
    mediaContent, navLink, picture, safeUrl, text } from './content.js';
import { validAnchor } from './blockModel.js';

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
