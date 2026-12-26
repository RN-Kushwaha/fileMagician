export const componentCategories = {
    top:'Top bars',menu:'Navigation',hero:'Heroes',banner:'Banner sliders',
    content:'Content and columns',media:'Images and video',catalog:'Product listings',product:'Product details',
    pricing:'Pricing',reviews:'Reviews',cta:'Calls to action',form:'Forms and contact',
    elements:'Basic elements',footer:'Footers',
};

export function componentCategory(block) {
    if (block.layout === 'topbar') return 'top';
    return ({
        notFound:'content',header:'menu',hero:'hero',splitHero:'hero',bannerSlider:'banner',
        columns:'content',featureGrid:'content',article:'content',articleGrid:'content',brandStrip:'content',
        timeline:'content',accordion:'content',portfolioGrid:'content',stats:'content',faq:'content',
        image:'media',imageGallery:'media',videoGallery:'media',mediaCard:'media',youtubeEmbed:'media',instagramEmbed:'media',xEmbed:'media',
        productGrid:'catalog',product:'product',pricing:'pricing',pricingGrid:'pricing',
        testimonialGrid:'reviews',quote:'reviews',cta:'cta',
        form:'form',newsletter:'form',contact:'form',map:'form',footer:'footer',
    })[block.type] ?? 'elements';
}
