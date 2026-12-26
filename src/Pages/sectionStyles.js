export const sectionStyles = `
.section-topbar :is(.siteHeader,.sampleCta){padding:6px 12px;border-radius:var(--topbar-radius,var(--site-topbar-radius,0px))}
.section-topbar .sampleCta>div{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:5px 12px}
.section-topbar .sampleCta :is(h2,.button){font-size:var(--topbar-font-size,.9rem);margin:0}
.section-topbar .sampleCta p:empty{display:none}
.section-banner-wide .mediaItem img{aspect-ratio:2/1}
.section-banner-photo .mediaItem img{aspect-ratio:3/2}
.section-banner-photo .mediaCopy{padding-block:8px}
.section-banner-overlay .mediaItem:has(>img){display:grid}
.section-banner-overlay .mediaItem:has(>img)>*{grid-area:1/1}
.section-banner-overlay .mediaItem:has(>img)>.mediaCopy{align-self:end;background:#101828d9;color:#fff}
.section-banner-overlay .mediaCopy h3{color:inherit}
.section-banner-center .mediaCopy{text-align:center;padding:clamp(20px,6vw,48px)}
.section-banner-compact .mediaCopy{display:flex;align-items:center;flex-wrap:wrap;gap:4px 12px;padding:10px 14px}
.section-banner-compact .mediaCopy > *{margin:0}
.section-photo-wide img{width:100%;aspect-ratio:16/9;object-fit:cover}
.section-text-lead p{font-size:clamp(1.1rem,calc(var(--font-scale,1)*3vw),1.4rem);max-width:65ch}
.section-text-small p{font-size:.875rem}
.section-button-outline .button{background:transparent;color:var(--link);border:1px solid currentColor}
.section-button-outline .button:hover{background:var(--card-hover)}
.section-rule-dashed hr{border-block-start-style:dashed}
.section-rule-accent hr{width:64px;border-block-start:3px solid var(--accent)}
@media(min-width:601px){
    :is(.section-banner-split,.section-banner-reverse) .mediaItem:has(>img){display:grid;grid-template-columns:repeat(2,minmax(0,1fr));align-items:center}
    .section-banner-reverse .mediaItem:has(>img)>img{order:1}
}
.section-one-column>.columns,.section-image-center>.columns{grid-template-columns:minmax(0,1fr)}
.section-image-center .columnImage{max-width:700px;width:100%;margin-inline:auto}
.columnImage img{display:block;width:100%}
@media(min-width:601px){
    .section-narrow-left>.columns{grid-template-columns:minmax(0,1fr) minmax(0,2fr)}
    .section-narrow-right>.columns{grid-template-columns:minmax(0,2fr) minmax(0,1fr)}
    :is(.section-image-left,.section-image-right)>.columns{align-items:center}
}
.sampleSidebarLayout{display:grid;grid-template-columns:minmax(0,1fr);gap:clamp(16px,4vw,48px);align-items:start}
.sampleArticle{max-width:74ch;margin-inline:auto}.sampleArticle h1{font-size:clamp(2rem,calc(var(--font-scale,1)*5vw),3.75rem)}.sampleArticle img{display:block;width:100%;margin-block:20px}
.sampleSidebarLayout aside h2{font-size:1.15em}.sampleOfferDetails{padding-top:12px;border-top:1px solid var(--border);margin-top:16px}
.section-minimal>:is(.surface,.card){background:transparent;border:none;padding-inline:0}
.section-framed>:is(.surface,.card,.contactForm),.section-outline>:is(.surface,.card,.contactForm),.section-outline .mediaItem{border:1px solid var(--border)}
.section-framed>:is(.surface,.card,.contactForm){box-shadow:inset 5px 0 var(--accent)}
.section-outline .mediaItem,.section-outline>.contactForm{background:transparent}
.section-statement>:is(.surface,.card,blockquote,.contactForm){text-align:center;padding-block:clamp(24px,6vw,64px)}
.align-right .siteActions{justify-content:flex-end}
.align-center .siteActions,.section-statement :is(.siteActions,.siteHeader){justify-content:center}
.section-statement :is(.sampleOffer img,.contactForm .button){margin-inline:auto}
.section-statement blockquote{font-size:clamp(1.375rem,calc(var(--font-scale,1)*4vw),2.5rem);border:0}
.section-banner>:is(.surface,.card,.contactForm){padding:clamp(18px,3vw,32px);background:var(--card-hover);border-inline-start:5px solid var(--accent)}
.section-compact>:is(.surface,.card,.contactForm){padding:12px}
.section-compact :is(.mediaCopy,.siteHeader nav){padding:8px;gap:6px}
.section-compact .siteHeader nav > a{font-size:.875em}
.section-compact .mediaGrid,.section-tiles .mediaGrid{grid-template-columns:repeat(auto-fit,minmax(min(100%,140px),1fr))}
.section-tiles .mediaCopy{padding:10px}.section-tiles .mediaItem img{aspect-ratio:1;object-fit:contain}
.section-featured .mediaItem:first-child{outline:2px solid var(--accent);outline-offset:-2px}
.section-stacked .mediaGrid,.section-list .mediaGrid{grid-template-columns:minmax(0,1fr)}
.section-comparison .mediaGrid{gap:1px;background:var(--border);border:1px solid var(--border);border-radius:var(--card-radius);overflow:hidden}
.section-comparison .mediaItem{border-radius:0}
.section-editorial :is(.splitHero,.sampleOffer) h1,.section-editorial :is(.sampleOffer,.sampleCta) h2{font-family:var(--heading-family,Georgia,serif);font-weight:500}
.section-editorial .siteEyebrow,.section-editorial .siteHeader{border-block-end:1px solid var(--border)}
:is(.section-split,.section-reverse,.section-editorial,.section-compact,.section-banner)>.sampleOffer:has(>img){
    display:grid;grid-template-columns:minmax(0,1fr);align-items:center;gap:clamp(16px,4vw,42px)}
.section-reverse :is(.sampleOffer,.splitHero)>img{order:-1}
.section-split>.sampleOffer>img{order:-1}
.section-reverse>.sampleOffer>img{order:1}
.section-stacked>.splitHero,.section-cover>.splitHero{grid-template-columns:minmax(0,1fr)}
.section-cover>.splitHero{padding:0;overflow:hidden}
.section-cover>.splitHero>div{padding:clamp(20px,4vw,44px)}
.section-cover :is(.splitHero,.sampleOffer,.sampleCta)>img{width:100%;aspect-ratio:16/9;object-fit:cover;grid-row:1;margin-bottom:12px}
.section-cover>.splitHero>img{margin:0;border-radius:0}
.section-product>.splitHero>img,.sampleOffer>img{width:100%;max-height:420px;object-fit:contain}
.section-stacked>.sampleOffer{max-width:760px;margin-inline:auto}
.section-duo .siteActions{gap:16px}
.section-reverse>.contactForm>.button{justify-self:end}
.section-compact .contactForm textarea{min-height:3.5rem}

.section-duo .mediaGrid,.section-editorial .mediaGrid,.section-featured .mediaGrid{grid-template-columns:minmax(0,1fr)}
@media(min-width:601px){
    .section-duo .mediaGrid{grid-template-columns:repeat(2,minmax(0,1fr))}
    :is(.section-list,.section-split) .mediaItem:has(img){display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);gap:12px;align-items:center}
    .section-list .mediaCopy{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;column-gap:12px}
    .section-list .mediaCopy :is(p,blockquote){grid-column:1/-1}
    :is(.section-split,.section-reverse,.section-editorial,.section-compact,.section-banner)>.sampleOffer:has(>img){
        grid-template-columns:repeat(2,minmax(0,1fr))}
    .section-compact>.sampleOffer:has(>img){grid-template-columns:minmax(0,1fr) minmax(0,2fr)}
    :is(.section-split,.section-compact) .sampleCta>div{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:0 12px;align-items:center}
    :is(.section-split,.section-compact) .sampleCta p{grid-row:2}
    :is(.section-split,.section-compact) .sampleCta .siteActions{grid-column:2;grid-row:1/3}
    .section-cover :is(.splitHero,.sampleOffer,.sampleCta)>img{aspect-ratio:3/1}
}
@media(min-width:801px){
    .sampleSidebarLayout{grid-template-columns:minmax(0,3fr) minmax(160px,1fr)}
    .section-featured .mediaGrid,.section-editorial .mediaGrid{grid-template-columns:repeat(3,minmax(0,1fr))}
    :is(.section-featured,.section-editorial) .mediaGrid:has(> .mediaItem:only-child){grid-template-columns:minmax(0,1fr)}
    :is(.section-featured,.section-editorial) .mediaGrid:has(> .mediaItem:nth-child(4):last-child){grid-template-columns:repeat(2,minmax(0,1fr))}
    :is(.section-featured,.section-editorial) .mediaGrid:has(> :last-child:nth-child(3n+2)) > .mediaItem:first-child{grid-column:span 2}
}

.siteCollection.collection-accordion .mediaGrid,.siteCollection.collection-timeline .mediaGrid{
    grid-template-columns:minmax(0,1fr);gap:0
}
.collection-accordion .guideEntry{border-block-start:1px solid var(--border)}
.collection-accordion .guideEntry:last-child{border-block-end:1px solid var(--border)}
.guideEntry summary{display:flex;align-items:center;justify-content:space-between;gap:16px;min-height:48px;
    padding:16px 4px;cursor:pointer;font-weight:650;list-style:none}
.guideEntry summary::-webkit-details-marker{display:none}
.guideEntry summary::after{content:"+";color:var(--link);font:1.4em/1 system-ui}
.guideEntry[open]>summary::after{content:"−"}
.guideEntry summary:focus-visible{outline:2px solid var(--accent);outline-offset:-2px}
.guideEntry>div{max-width:72ch;padding:0 4px 20px}
.guideEntry>div :is(img,video){max-width:100%;max-height:22rem}
.collection-timeline .mediaGrid{counter-reset:stage}
.collection-timeline .mediaItem{position:relative;counter-increment:stage;margin-inline-start:18px;
    border:0;border-inline-start:1px solid var(--border);border-radius:0;padding-inline-start:28px;background:transparent;overflow:visible}
.collection-timeline .mediaItem::before{content:counter(stage,decimal-leading-zero);position:absolute;
    inset-inline-start:-18px;inset-block-start:14px;display:grid;place-items:center;width:36px;height:36px;
    border:1px solid var(--border);border-radius:50%;background:var(--background);color:var(--link);font-size:.8em;font-weight:700}
.collection-timeline[data-marker=dot] .mediaItem::before{content:"";width:12px;height:12px;inset-inline-start:-7px;
    inset-block-start:22px;background:var(--accent);border:2px solid var(--background)}
.collection-timeline .mediaItem:last-child{border-inline-start-color:transparent}
.collection-timeline .mediaCopy{max-width:70ch}
.siteCollection h2,.sampleCta h2,.splitHero h1{text-wrap:balance}
.siteCollection .mediaCopy p,.sampleArticle p{text-wrap:pretty}
@media(min-width:801px){
    :is(.collection-accordion,.collection-timeline){display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.65fr);column-gap:clamp(24px,5vw,72px);grid-template-rows:min-content min-content 1fr;align-content:start}
    :is(.collection-accordion,.collection-timeline)>:is(.siteEyebrow,h2){grid-column:1;align-self:start}
    :is(.collection-accordion,.collection-timeline)>.mediaGrid{grid-column:2;grid-row:1/span 3;margin:0}
}

.errorRecovery{display:grid;align-content:center;gap:clamp(18px,4vw,48px);padding:clamp(24px,6vw,88px);min-height:min(72svh,700px);background:var(--card);border-radius:var(--card-radius)}
.errorCode{font:750 clamp(3rem,10vw,8rem)/.85 var(--heading-family,system-ui);letter-spacing:-.06em;color:var(--link)}
.errorCopy{min-width:0}.errorCopy h1{font-size:clamp(2rem,5vw,4rem);text-wrap:balance}.errorCopy p{max-width:48ch;margin-block:1rem}
.errorRecovery img{width:100%;height:clamp(180px,27vw,380px);object-fit:cover}
.section-statement .errorRecovery{text-align:center;justify-items:center}.section-statement .errorCopy p{margin-inline:auto}
.section-editorial .errorRecovery{background:transparent;border-block:2px solid var(--ink);border-radius:0}
.section-editorial .errorCopy h1{font-family:Georgia,serif;font-weight:500}
@media(min-width:701px){
    .section-split .errorRecovery:has(img){grid-template-columns:1fr 1fr}
    .section-split .errorRecovery img{grid-column:2;grid-row:1/span 2;align-self:center}
    .section-editorial .errorRecovery{grid-template-columns:1fr 2fr;align-items:baseline}
}

.contactDetails{display:grid;gap:clamp(16px,4vw,56px);align-items:center}
.contactAddress{display:grid;gap:6px;font-style:normal;overflow-wrap:anywhere}
.contactAddress>:is(a,span){display:block;padding-block:4px;text-underline-offset:4px}
.contactAddress .builderElementIcon{margin-inline-end:.6em}
@media(min-width:701px){
    .contactDetails:has(address){grid-template-columns:minmax(0,1fr) minmax(0,1fr)}
    .contactDetails address{border-inline-start:1px solid var(--border);padding-inline-start:clamp(20px,4vw,56px)}
}

.planFeatures{list-style:none;margin:16px 0;padding:12px 0 0;border-top:1px solid var(--border)}
.planFeatures li{display:flex;align-items:baseline;gap:.6em;padding-block:.25em}
.planFeatures li::before{content:"";flex:none;width:.42em;height:.42em;background:var(--accent);border-radius:50%;align-self:center}
.collection-testimonialGrid blockquote{font-size:clamp(1rem,1.8vw,1.35rem);line-height:1.48;text-wrap:pretty}
.collection-testimonialGrid .mediaCopy h3{font-size:1rem}
.collection-productGrid .planPrice{font-size:1.12em;font-weight:650;font-variant-numeric:tabular-nums}
section:not(.section-list,.section-split) :is(.collection-pricingGrid,.collection-productGrid,.collection-articleGrid) .mediaItem{display:flex;flex-direction:column}
section:not(.section-list,.section-split) :is(.collection-pricingGrid,.collection-productGrid,.collection-articleGrid) .mediaCopy{display:flex;flex:1;flex-direction:column}
section:not(.section-list,.section-split) :is(.collection-pricingGrid,.collection-productGrid,.collection-articleGrid) .mediaCopy>.button{margin-top:auto;align-self:var(--action-align,flex-start)}
.align-center{--action-align:center}.align-right{--action-align:flex-end}
:is(.collection-articleGrid,.collection-productGrid) .mediaCopy p{margin:6px 0 14px}
.section-cover .collection-productGrid .mediaGrid{grid-template-columns:repeat(auto-fit,minmax(min(100%,360px),1fr))}
.section-cover .collection-productGrid .mediaItem img{aspect-ratio:5/4}
.section-tiles .collection-imageGallery .mediaItem img{object-fit:cover}
.columns article>.price{font-size:clamp(2.25rem,6vw,4.5rem);line-height:1.1;letter-spacing:-.045em;color:var(--link);font-variant-numeric:tabular-nums}
section>blockquote{max-width:60ch;margin-inline:auto;padding:10px clamp(16px,3vw,40px)}
section>blockquote>p{font:500 clamp(1.25rem,2.4vw,2rem)/1.42 var(--heading-family,Georgia,serif);text-wrap:pretty;margin:0}
section>blockquote>footer{margin-top:1em;font-size:.92rem;font-weight:600}
.sampleArticle>p:not(.siteEyebrow){max-width:66ch;line-height:1.75;margin-block:1.05em}
.sampleArticle>h1{max-width:20ch;text-wrap:balance}
.faqPanel summary{min-height:44px;padding-block:12px;font-weight:650;cursor:pointer}
.faqPanel details{border-block-start:1px solid var(--border)}
.faqPanel details>p{margin:0 0 16px;max-width:60ch}
.contactForm :is(input,select,textarea):focus-visible,.faqPanel summary:focus-visible,.footerUtility a:focus-visible,.footerDirectory a:focus-visible{outline:2px solid currentColor;outline-offset:2px}
@media(min-width:701px){
    .contactForm[data-form-kind=newsletter]{grid-template-columns:minmax(0,1fr) auto;align-items:end;gap:10px 16px}
    .contactForm[data-form-kind=newsletter]>:is(h2,p){grid-column:1/-1}
    .contactForm[data-form-kind=newsletter]>.button{margin:0}
}
`;
