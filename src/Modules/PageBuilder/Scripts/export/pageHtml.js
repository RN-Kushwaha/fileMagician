import { startForms } from '../forms/formDelivery.js';
import { startMenus } from '../navigation/navigation.js';
import { pageMetadata, placeThemeSwitch, readAppearance, siteAdditions, themeSwitchMarkup } from '../publishing/publishing.js';
import { showLiveInsights, startEmbeds, startLazyMedia, startSiteFeatures, startThemeSwitch } from '../publishing/siteFeatures.js';
import { startImageParallax } from '../media/imageStyle.js';
import { startSliders } from '../media/media.js';
import { embedBlocks } from '../media/embeds.js';
import { cleanSource } from '../source/sourceHtml.js';
import { blockMotion, startPageMotion } from '../canvas/motion.js';
import { defaultTheme, readTheme } from '../themes/theme.js';
import { pageRegions, pageRegionSource } from '../layouts/siteLayouts.js';
import { editingStyles, siteStyles } from '../themes/siteStyles.js';
import { escape, hasRibbon } from '../layouts/content.js';
import { renderBlock } from '../layouts/render.js';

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
