import { sectionStyles } from '../layouts/sectionStyles.js';
import { footerStyles } from '../footer/footerStyles.js';
import { formStyles } from '../forms/formStyles.js';
import { buttonSizes, gradientCss, typefaces } from './theme.js';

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
