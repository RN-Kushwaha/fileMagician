import { readAppearance } from '../publishing/publishing.js';
import { motionStyles } from '../canvas/motion.js';
import { readTheme } from './theme.js';
import { pageStyles, themeVariables } from './pageStyles.js';

export const editingStyles = `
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
