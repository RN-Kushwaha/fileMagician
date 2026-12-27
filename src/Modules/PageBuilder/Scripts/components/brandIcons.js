import { faInstagram, faFacebookF, faXTwitter, faLinkedinIn, faYoutube, faPinterestP, faTiktok, faGithub, faThreads, faBluesky,
    faCcVisa, faCcMastercard, faCcAmex, faCcDiscover, faCcPaypal, faApplePay, faGooglePay, faCcStripe } from '@fortawesome/free-brands-svg-icons';

export const socialIcons = {
    Instagram:faInstagram, Facebook:faFacebookF, X:faXTwitter, LinkedIn:faLinkedinIn, YouTube:faYoutube,
    Pinterest:faPinterestP, TikTok:faTiktok, GitHub:faGithub, Threads:faThreads, Bluesky:faBluesky,
};
export const paymentIcons = {
    Visa:faCcVisa, Mastercard:faCcMastercard, 'American Express':faCcAmex, Discover:faCcDiscover,
    PayPal:faCcPaypal, 'Apple Pay':faApplePay, 'Google Pay':faGooglePay, Stripe:faCcStripe,
};
const brands = {...socialIcons,...paymentIcons};

// Only restore known, bundled paths when a generated footer passes through the HTML editor.
export function brandIcon(name) {
    if (!Object.hasOwn(brands,name)) return '';
    const [width,height,,,path] = brands[name].icon;
    return '<span data-brand-icon="' + name + '" aria-hidden="true">'
        + '<svg viewBox="0 0 ' + width + ' ' + height + '" fill="currentColor" focusable="false">'
        + '<!-- Font Awesome Free by Fonticons, Inc. https://fontawesome.com/ | CC BY 4.0 https://creativecommons.org/licenses/by/4.0/ -->'
        + '<path d="' + path + '"></path></svg></span>';
}
