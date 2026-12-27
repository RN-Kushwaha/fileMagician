export const footerStyles = `
.siteFooter.siteNav{
    container:footer / inline-size;display:grid;grid-template-columns:minmax(0,1fr);align-items:start;
    gap:clamp(24px,4vw,50px);--divider:color-mix(in srgb,currentColor 19%,transparent);
}
.footerMain{display:grid;align-items:start;gap:28px clamp(16px,3vw,44px);grid-template-columns:minmax(0,1fr)}
.footerMain>*,.siteFooter :is(nav,form,fieldset,input,button){min-width:0;max-width:100%;overflow-wrap:anywhere}
.siteFooter h3{color:inherit;background:none;line-height:1.25;margin:0}
.footerIdentity strong{display:block;font:750 clamp(1.45rem,3vw,2.25rem)/1.1 var(--heading-family,system-ui);letter-spacing:-.035em;text-wrap:balance}
.footerIdentity>img{display:block;width:auto;max-width:min(180px,100%);height:40px;object-fit:contain;margin-bottom:14px}
.siteFooter p{margin:10px 0 0;max-width:40ch;text-wrap:pretty;font-size:.95em}
.footerIdentity .contactAddress{margin-top:14px;font-size:.94em}
.siteFooter.siteNav .footerDirectory{display:block}
.footerDirectory h3{font-size:.86rem;letter-spacing:.025em;margin:0 0 10px}
.footerDirectory ul,.footerPayments{list-style:none;margin:0;padding:0}
.footerDirectory li a{display:inline-block;padding-block:5px;font-size:.94em}
.siteFooter a{text-underline-offset:.23em}
.siteFooter a:hover{text-decoration:underline}
.siteFooter :is(a,input,button):focus-visible{outline:2px solid currentColor;outline-offset:3px}
.footerUtility{display:flex;align-items:center;flex-wrap:wrap;gap:14px 24px;padding-top:22px;border-top:1px solid var(--divider)}
.siteFooter .footerUtility nav{display:flex;flex-wrap:wrap;gap:8px 18px;font-size:.88em}
.footerUtility small{font-size:.82em}
.footerUtility small+nav{margin-inline-start:auto}
.siteFooter .footerSocial{display:flex;flex-wrap:wrap;gap:8px;margin-top:18px}
.footerSocial a,.footerTop{display:grid;place-items:center;color:inherit;min-width:38px;min-height:38px;border-radius:50%;border:1px solid var(--divider)}
.footerSocial a:hover,.footerTop:hover{background:var(--divider);color:inherit}
.social-square a{border-radius:9px}
.social-plain a{border:0}
.footerUtility .footerTop{margin-inline-start:auto;min-height:44px;min-width:44px}
.footerTop .builderElementIcon{margin:0}
.siteFooter [data-brand-icon],.siteFooter [data-brand-icon] svg{display:block;width:1.1rem;height:1.1rem}
.footerPayments{display:flex;gap:6px;flex-wrap:wrap;max-width:100%}
.footerPayments li{display:grid;place-items:center;width:43px;height:29px;background:white;color:#172337;border:1px solid #1522361f;border-radius:5px}
.footerPayments [data-brand-icon],.footerPayments [data-brand-icon] svg{width:34px;height:23px}
.footerPayments [data-brand-icon=Visa]{color:#162882}
.footerPayments [data-brand-icon=PayPal]{color:#004b91}
.footerPayments [data-brand-icon="American Express"]{color:#076bb1}
.footerPayments [data-brand-icon=Stripe]{color:#5741cd}
.footerSignup{display:grid;gap:16px;align-items:center;text-align:start}
.footerSignup h3{font-size:1.25em;letter-spacing:-.02em;text-wrap:balance}
.footerSignup p{font-size:.92em}
.footerSignup fieldset{display:flex;gap:8px;flex-wrap:wrap;border:0;padding:0;margin:0}
.footerSignup input{flex:2 1 180px;background:var(--input);color:var(--ink);font:inherit;border:1px solid var(--border);border-radius:var(--button-radius);padding:10px 14px;min-height:46px}
.footerSignup input::placeholder{color:color-mix(in srgb,var(--ink) 72%,var(--input));opacity:1}
.footerSignup .button{display:flex;align-items:center;justify-content:center;gap:10px;flex:auto;margin:0;min-height:46px;white-space:normal;cursor:pointer}
.footerSignup :disabled{cursor:default;opacity:1}
.footerSignup.signup-above{border-bottom:1px solid var(--divider);padding-bottom:clamp(22px,3vw,36px)}
.footerSignup.signup-below{border-top:1px solid var(--divider);padding-top:clamp(22px,3vw,36px)}
.footerSignup:not(.signup-column) h3{font-size:clamp(1.5rem,3.4vw,2.5rem);letter-spacing:-.04em}
@container footer (min-width:380px){
    .footerMain{grid-template-columns:repeat(2,minmax(0,1fr))}
    .footerIdentity,.signup-column{grid-column:1/-1}
}
@container footer (min-width:680px){
    .footerMain{grid-template-columns:var(--footer-columns,repeat(auto-fit,minmax(160px,1fr)))}
    .footerIdentity,.signup-column{grid-column:auto}
    .footerSignup:not(.signup-column){grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:36px}
}
.section-footer-dark .siteFooter{background:#121d2e;color:#f7f9fe}
.section-footer-accent .siteFooter{background:var(--button);color:var(--button-ink)}
:is(.section-footer-dark,.section-footer-accent) .siteFooter a{color:inherit}
.section-footer-dark .footerDirectory a{color:#cdd6e4}
.section-footer-dark .footerDirectory h3{font-size:.76em;text-transform:uppercase;letter-spacing:.1em}
.section-footer-dark .footerSignup .button{background:#b1e4dc;color:#102729}
.section-footer-accent .footerSignup .button{background:var(--button-ink);color:var(--button)}
.section-footer-rule .footerIdentity strong,.section-footer-accent .footerIdentity strong{font-size:clamp(2rem,5vw,4.5rem)}
.section-footer-rule .siteFooter{background:transparent;border-block:2px solid currentColor}
.section-footer-rule .footerDirectory li{border-top:1px solid var(--divider);padding-block:5px}
.section-footer-framed .siteFooter{border:1px solid var(--border);box-shadow:inset 4px 0 var(--accent)}
.section-footer-framed .footerDirectory{padding:16px;border:1px solid var(--divider);border-radius:var(--site-footer-radius,0px)}
.surface.siteFooter{border-radius:var(--site-footer-radius,0px)}
.siteFooter img{border-radius:0}
.section-footer-pills :is(.footerDirectory,.footerUtility nav) a{display:inline-flex;margin-block:3px;padding:6px 14px;border:1px solid var(--divider);border-radius:999px}
.section-footer-pills .footerDirectory ul{display:flex;gap:4px;flex-wrap:wrap}
.section-footer-minimal .siteFooter{background:transparent}
.section-footer-minimal .footerIdentity strong{font-size:1.2em}
:is(.section-footer-center,.section-footer-stacked) .footerMain{text-align:center}
:is(.section-footer-center,.section-footer-stacked) :is(.footerIdentity img,.footerIdentity p){margin-inline:auto}
:is(.section-footer-center,.section-footer-stacked) :is(.footerUtility,.footerSocial){justify-content:center}
.section-footer-center .footerDirectory ul{display:flex;flex-wrap:wrap;justify-content:center;gap:4px 22px}
.section-footer-center .footerIdentity strong{font-family:Georgia,serif;font-size:clamp(2rem,5vw,4.25rem)}
.section-footer-stacked .footerMain:not([style]) .footerIdentity{grid-column:1/-1}
@container footer (min-width:680px){
    .section-footer-stacked .footerMain:not([style]){grid-template-columns:repeat(2,minmax(0,1fr))}
}
.section-footer-stacked .footerIdentity strong{font-family:Georgia,serif;font-weight:500}
`;
