import { deliveryAttributes, readDelivery } from '../forms/formDelivery.js';
import { brandIcon, paymentIcons, socialIcons } from '../components/brandIcons.js';
import { iconMarkup } from '../components/elementIcons.js';
import { sourceUrl } from '../source/sourceHtml.js';

export const newsletterPositions = {off:'Hidden',above:'Above columns',column:'In a column',below:'Below columns'};
export const socialStyles = {round:'Circles',square:'Rounded squares',plain:'Icons only'};

export function readFooterOptions(value) {
    const string = (item,fallback = '',max = 2000) => typeof item === 'string' ? item.slice(0,max) : fallback;
    const socials = {};
    for (const key of Object.keys(socialIcons)) {
        const url = string(value?.socials?.[key]);
        if (url) socials[key] = url;
    }
    return {
        columns:Number.isInteger(value?.columns) && value.columns >= 1 && value.columns <= 6 ? value.columns : 0,
        widths:Array.from({length:6},(_,i) => {
            const width = value?.widths?.[i];
            return Number.isInteger(width) && width >= 1 && width <= 9 ? width : 1;
        }),
        socials,
        socialStyle:typeof value?.socialStyle === 'string' && Object.hasOwn(socialStyles,value.socialStyle) ? value.socialStyle : 'round',
        payments:Object.keys(paymentIcons).filter(name => Array.isArray(value?.payments) && value.payments.includes(name)),
        backToTop:value?.backToTop === true,
        newsletter:typeof value?.newsletter === 'string' && Object.hasOwn(newsletterPositions,value.newsletter) ? value.newsletter : 'off',
        signupTitle:string(value?.signupTitle,'Join the newsletter',120),
        signupText:string(value?.signupText,'Monthly news and early access to new releases.',400),
        signupButton:string(value?.signupButton,'Subscribe',60),
        delivery:readDelivery(value?.delivery),
        signupAction:string(value?.signupAction),
        signupName:string(value?.signupName,'email',80),
    };
}

export function profileUrl(value) {
    const url = sourceUrl(value);
    if (!/^https?:\/\//i.test(url)) return '';
    try {
        const parsed = new URL(url);
        return parsed.username || parsed.password ? '' : parsed.href;
    } catch { return ''; }
}

export function signupUrl(value) {
    const url = sourceUrl(value);
    if (/^https?:/i.test(url)) return profileUrl(url);
    return /^[?#]/.test(url) ? '' : url;
}

function newsletter(options,preview,escape) {
    if (options.newsletter === 'off') return '';
    const action = !preview && (options.delivery.mode === 'php' ? 'forms.php' : signupUrl(options.signupAction));
    const title = escape(options.signupTitle);
    const submit = escape(options.signupButton.trim() || 'Subscribe');
    const copy = '<div>' + (title ? '<h3>' + title + '</h3>' : '')
        + (options.signupText ? '<p>' + escape(options.signupText) + '</p>' : '') + '</div>';
    const email = '<input type="email" name="' + escape(options.signupName.trim() || 'email')
        + '" autocomplete="email" aria-label="Email address" placeholder="Email address" required>';
    const button = '<button class="button" type="submit">' + submit + iconMarkup('ArrowRight') + '</button>';
    const attributes = action ? ' method="post" action="' + escape(action) + '"' : '';
    return '<form class="footerSignup signup-' + options.newsletter + '" aria-label="' + (title || 'Newsletter') + '"' + deliveryAttributes(options.delivery,'newsletter',escape) + attributes + '>'
        + copy + '<fieldset' + (action ? '' : ' disabled') + '>' + email + button + '</fieldset></form>';
}

export function renderFooter(block,identity,directory,primary,caption,preview,escape) {
    const options = readFooterOptions(block.footerOptions);
    const signup = newsletter(options,preview,escape);
    const socialLinks = Object.entries(options.socials).map(([name,value]) => {
        const url = profileUrl(value);
        return url ? '<a href="' + escape(url) + '" aria-label="' + name + '" title="' + name + '">' + brandIcon(name) + '</a>' : '';
    }).join('');
    const socials = socialLinks ? '<nav class="footerSocial social-' + options.socialStyle + '" aria-label="Social media">' + socialLinks + '</nav>' : '';
    const badges = options.payments.map(name => '<li aria-label="' + name + '" title="' + name + '">' + brandIcon(name) + '</li>').join('');
    const payments = badges ? '<ul class="footerPayments" aria-label="Accepted payments">' + badges + '</ul>' : '';
    const top = options.backToTop ? '<a class="footerTop" href="#" aria-label="Back to top" title="Back to top">' + iconMarkup('ArrowUp') + '</a>' : '';
    const utility = (caption ? '<small>' + caption + '</small>' : '')
        + (primary ? '<nav aria-label="Footer navigation">' + primary + '</nav>' : '') + payments + top;
    const widths = options.widths.slice(0,options.columns).map(size => 'minmax(0,' + size + 'fr)').join(' ');
    const columns = widths ? ' style="--footer-columns:' + widths + '"' : '';
    return '<footer class="siteNav surface siteFooter">'
        + (options.newsletter === 'above' ? signup : '')
        + '<div class="footerMain"' + columns + '><div class="footerIdentity">' + identity + socials + '</div>'
        + directory + (options.newsletter === 'column' ? signup : '') + '</div>'
        + (options.newsletter === 'below' ? signup : '')
        + (utility ? '<div class="footerUtility">' + utility + '</div>' : '') + '</footer>';
}
