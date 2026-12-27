import { starterNavigation } from '../navigation/navigation.js';
import { readFormFields } from '../forms/formFields.js';
import { newBlock } from '../layouts/layout.js';
import { readMedia, studioVideo } from '../media/media.js';
import { componentCategory } from '../components/componentCategories.js';
import { sectionPresets } from './sectionPresets.js';
import { libraryPresets } from './libraryPresets.js';
import { samplePageBlocks, samplePageNames, serviceHighlights, starterPages } from './samplePages.js';

const block = (type, fields = {}) => {
    const item = {...newBlock(type),...fields};
    if (fields.items) item.items = readMedia(fields.items,type);
    if (fields.formFields) item.formFields = readFormFields(fields.formFields,type);
    return item;
};
const errorPages = {
    '404-minimal': {name:'404 · Minimal',layout:'statement',heading:'Page not found',
        text:'This address may have changed. Start again from the homepage.'},
    '404-field-guide': {name:'404 · Field guide',layout:'split',heading:'Off the marked trail',
        text:'There’s no page at this address. Head back to the starting point and choose a new route.',
        image:'placeholder:hero-banner-architecture',alt:'Sunlit modern architecture',button:'Back to the start'},
    '404-editorial': {name:'404 · Editorial',layout:'editorial',heading:'A missing page',
        text:'The link you followed leads to an empty space in this edition. The front page is a good place to pick up the thread.',
        button:'Read the front page'},
    '404-orbit': {name:'404 · Out of orbit',layout:'split',heading:'This page drifted away',
        text:'The address you followed doesn’t have a page. Head back home to get your bearings.',
        image:'placeholder:animated-svg-404-astronaut',alt:'An astronaut floating among stars',button:'Return home'},
};
const errorFields = ({name,...fields}) => fields;
export const componentPresets = [
    ...Object.values(errorPages).map(preset => [preset.name,'notFound',errorFields(preset)]),
    ['Service overview','featureGrid',{layout:'cards',eyebrow:'Services',heading:'How we can help',items:serviceHighlights()}],
    ['Project milestones','featureGrid',{layout:'comparison',eyebrow:'Our process',heading:'From brief to launch',items:[
        {kind:'text',badge:'01',heading:'Discovery',text:'Agree on scope, audience, and what success looks like.'},
        {kind:'text',badge:'02',heading:'Design and review',text:'Review the page structure and visual direction before production.'},
        {kind:'text',badge:'03',heading:'Launch and handover',text:'Check the site on real devices and hand over the editing workflow.'},
    ]}],
    ['Team introduction','mediaCard',{layout:'editorial',items:[{kind:'image',src:'placeholder:service-design-collaboration',alt:'Designers collaborating on a project',
        heading:'Meet the team',text:'Get to know the people behind the work and how we collaborate with clients.',button:'About us',url:'about.html'}]}],
    ['Announcement bar','cta',{layout:'topbar',heading:'Free shipping on orders over $50',text:'',button:'Shop now',url:'product-list.html'}],
    ['Utility bar','header',{layout:'topbar',heading:'Customer support',button:'Contact',url:'contact.html',secondButton:'',thirdButton:''}],
    ['One-column content','columns',{layout:'one-column',heading:'A studio by the water',text:'Our workshop sits on the harbor. We make small editions of the photographs and objects that begin here.'}],
    ['Two equal columns','columns',{layout:'two-columns',heading:'In the workshop',text:'Follow a piece from the first pencil sketch to the final proof.',secondHeading:'In the field',secondText:'Walk the coast with the photographers behind this edition.'}],
    ['Two columns with a narrow left column','columns',{layout:'narrow-left',heading:'Studio notes',text:'From the spring edition',secondHeading:'Working with daylight',secondText:'We returned to the same window over six mornings to see how the light changed the print.'}],
    ['Two columns with a narrow right column','columns',{layout:'narrow-right',heading:'The print room',text:'We lay the proofs side by side before choosing the paper for each edition.',secondHeading:'Materials',secondText:'Matte cotton paper and pigment inks.'}],
    ['Image left with text','columns',{layout:'image-left',image:'placeholder:hero-banner-architecture',alt:'Sunlit modern architecture',heading:'Light and structure',text:'A photographic study of light across modern architecture.'}],
    ['Image right with text','columns',{layout:'image-right',image:'placeholder:portfolio-studio-interior',alt:'Daylight in a studio',heading:'Inside the workshop',text:'Take a look at the space where each edition starts.'}],
    ['Centered image with text','columns',{layout:'image-center',align:'center',image:'placeholder:blog-cover-remote-workspace',alt:'Coffee and a notebook',heading:'Notes from the table',text:'An open sketchbook, a cup of coffee and the beginnings of a new collection.'}],
    ['Editorial hero','splitHero',{heading:'Inside the print studio',text:'Meet the artists turning field sketches into small editions on paper.',
        image:'placeholder:portfolio-studio-interior',alt:'A modern studio interior',button:'Our process',url:'about.html'}],
    ['Dropdown navigation','header',{heading:'Studio North',navigation:{...starterNavigation(),logo:'placeholder:site-logo-geometric-mark'}}],
    ['Feature grid','featureGrid'], ['Pricing plans','pricingGrid'], ['Customer stories','testimonialGrid'],
    ['Brand strip','brandStrip'], ['Portfolio grid','portfolioGrid'],
    ['Heading','heading',{heading:'Behind the collection'}],
    ['Text','text',{text:'Each piece begins as a sketch from a walk along the harbor. Back in the studio, we build the image one layer of ink at a time.'}],
    ['Button','button',{button:'Visit the studio',url:'contact.html'}], ['Image','image',{url:'placeholder:portfolio-studio-interior',alt:'Daylight in a studio'}],
    ['Quote','quote',{text:'The best part of a small edition is getting to know every print by hand.'}],
    ['Icon','icon'], ['Divider','divider'], ['Spacer','spacer'],
    ['Image gallery','imageGallery'], ['Video gallery','videoGallery'],
    ['Image card','mediaCard'], ['Video card','mediaCard',{items:[studioVideo]}],
    ['YouTube video','youtubeEmbed'], ['Instagram post or Reel','instagramEmbed'], ['X post','xEmbed'],
    ['Banner slider','bannerSlider'],
    ['Site header','header',{heading:'Studio North',navigation:{...starterNavigation(),logo:'placeholder:brand-logo-monogram'}}],
    ['Site footer','footer',{heading:'Studio North',text:'Independent printmaking and photography.',email:'studio@example.com',caption:'© Studio North'}],
    ['Hero with action','hero',{heading:'A new edition from the coast',text:'Explore a series of fine art prints from the northern shoreline.',button:'Browse prints',url:'product-list.html'}],
    ['Centered hero','hero',{align:'center',heading:'Make your next move',text:'Join a small group workshop on preparing your first print edition.',button:'Ask about dates',url:'contact.html'}],
    ['Call to action','cta',{align:'center',heading:'Have a project in mind?',text:'Send a brief and let’s talk about scope and timing.',button:'Contact the studio',url:'contact.html'}],
    ['Contact form','form'], ['Contact details','contact',{heading:'Contact the studio',text:'For commissions, print orders and studio visits, reach us Monday through Friday.',
        email:'studio@example.com',phone:'+1 202 555 0146',address:'Washington, DC · By appointment'}],
    ['Newsletter signup','newsletter',{heading:'A letter from the studio',text:'Get a monthly note with new editions, workshop dates and photographs from the field.'}],
    ['Location map','map',{heading:'Meet us at the park',address:'Bryant Park, New York City',url:'https://www.openstreetmap.org/#map=17/40.7536/-73.9836'}],
    ['Feature cards','columns',{heading:'Small editions',text:'Each print is signed and numbered in the studio.',secondHeading:'Custom framing',secondText:'Choose natural oak or black ash with a cut-to-size mount.'}],
    ['Testimonial','quote',{text:'The team showed us how the prints would look in our space before we chose the frames.',caption:'Morgan Lee · Interior designer'}],
    ['Pricing card','pricing',{heading:'Studio membership',text:'Monthly print critiques, access to the reference library and early workshop booking.',price:'$19 / month',button:'Ask about membership'}],
    ['Product spotlight','product',{layout:'split',heading:'Ceramic desk lamp',text:'Warm light and a sculptural ceramic base for your desk or bedside table.',
        image:'placeholder:product-ceramic-desk-lamp',alt:'A sculptural ceramic desk lamp',price:'$28',url:'product.html'}],
    ['Frequently asked questions','faq',{question:'Can I visit the studio?',text:'Yes. Contact us to book a weekday visit and tell us which prints you’d like to see.',
        secondHeading:'Do you accept commissions?',secondText:'Send a brief with your preferred size, timing and budget. We’ll reply with a proposal.'}],
    ['Key numbers','stats'], ['Image feature','image',{url:'placeholder:hero-banner-architecture',alt:'Sunlit modern architecture',caption:'A study of light and materials.'}],
    ...libraryPresets,
].map(([name,type,fields]) => ({name,type,category:componentCategory({type,...fields}),create:() => block(type,structuredClone(fields))}));
componentPresets.push(...sectionPresets.map(({category,name,type,fields}) =>
    ({category,name,type,create:() => block(type,structuredClone(fields))})));

export const pageTypes = {home:'Home', about:'About us', contact:'Contact us', services:'Services', pricing:'Pricing', product:'Product page',...samplePageNames,...Object.fromEntries(Object.entries(errorPages).map(([id,preset]) => [id,preset.name]))};
export const industries = {
    general: {label:'General business', brand:'Your business', hero:'Make something useful', feature:'How we can help', detail:'Discover our services', product:'Featured offering'},
    shop: {label:'Shop', brand:'Everyday Supply', hero:'Find your new favorites', feature:'Shop the collection', detail:'Explore essentials and new arrivals.', product:'Ceramic desk lamp'},
    blog: {label:'Blog', brand:'Field Notes', hero:'Stories worth reading', feature:'Latest articles', detail:'Read essays, guides, and interviews.', product:'The reader’s edition'},
    portfolio: {label:'Portfolio', brand:'Studio North', hero:'Selected work, thoughtfully made', feature:'Selected projects', detail:'Explore the process and finished work.', product:'Brand identity package'},
    bookstore: {label:'Bookstore', brand:'The Reading Room', hero:'Find your next great read', feature:'Bookshelf highlights', detail:'Browse staff picks and upcoming releases.', product:'The latest staff pick'},
    branding: {label:'Branding', brand:'Common Ground', hero:'Good ideas, made clear', feature:'Our approach', detail:'A brand for practical design and careful work.', product:'Brand toolkit'},
    single: {label:'Single-page site', brand:'Northline Studio', hero:'Give your next idea a home', feature:'What we do', detail:'Design and development for independent teams.', product:'Launch package'},
    medical: {label:'Medical store', brand:'Care Supply', hero:'Everyday care essentials', feature:'Browse care supplies', detail:'Explore first aid, daily care, and home supplies.', product:'Home first-aid kit'},
    services: {label:'Service business',brand:'Fieldwork Studio',hero:'A clearer website for your business',feature:'Design and support',
        detail:'Website design, content planning, and ongoing support for small teams.',product:'Website design'},
};

const featured = {
    general: () => [block('stats')],
    shop: () => [block('cta',{heading:'Shop new arrivals',text:'Browse the latest additions to the collection.',button:'Browse latest',url:'product.html'})],
    blog: () => [block('quote',{text:'Add a short excerpt from your latest story.',caption:'Editor’s pick'})],
    portfolio: () => [block('portfolioGrid'),block('cta',{heading:'Work with me',text:'Share a little about your project.'})],
    bookstore: () => [block('quote',{text:'Share a favorite line from this month’s featured book.',caption:'Bookseller’s pick'}),block('map',{heading:'Visit the bookshop'})],
    medical: () => [block('faq',{heading:'Store information',question:'Can I collect an order?',text:'Add your pickup hours and location.',
        secondHeading:'How can I ask about availability?',secondText:'Add your store contact details.'})],
};

export function pageChoices(industry) {
    const shared = ['home','about','contact','services','pricing','product'];
    const category = industry === 'single' ? ['landing'] : starterPages[industry] ?? [];
    return [...new Set([...category,...shared,...Object.keys(errorPages)])].map(id => [id,pageTypes[id]]);
}

export function sitePreset(industry, name, included = starterPages[industry]) {
    const ids = starterPages[industry].filter(id => included.includes(id));
    if (!ids.length) return [];
    const available = new Set(['index.html',...ids.map(id => id + '.html')]);
    const checkLink = url => typeof url === 'string' && /^[a-z0-9-]+\.html(?:[?#]|$)/i.test(url)
        && !available.has(url.split(/[?#]/,1)[0]) ? '' : url;
    const navigation = {...starterNavigation(),logo:sampleBrandLogo(industry)};
    if (industry === 'services') navigation.sticky = true;
    const link = id => ({label:pageTypes[id],url:id + '.html',children:[]});
    const secondary = ids.filter(id => id !== ids[0] && id !== 'contact');
    navigation.items = [{label:'Home',url:'index.html',children:[]},...secondary.slice(0,3).map(link)];
    if (secondary.length > 3) navigation.items.push({label:'More',url:'',children:secondary.slice(3).map(link)});
    navigation.action = ids.includes('contact') ? link('contact') : {label:'',url:''};
    if (industry === 'single') navigation.items = [
        {label:'Overview',url:'#details',children:[]},{label:'Reviews',url:'#reviews',children:[]},
        {label:'Pricing',url:'#pricing',children:[]},{label:'Contact',url:'#contact',children:[]},
    ];
    return ids.map(id => {
        const page = pagePreset(id,industry);
        page.blocks[0].heading = name;
        page.blocks[0].navigation = structuredClone(navigation);
        const footer = page.blocks.at(-1);
        footer.heading = name;
        footer.text = industries[industry].detail;
        footer.url = industry === 'single' ? '#contact' : 'contact.html';
        footer.secondUrl = 'index.html';
        const directory = secondary.map(link);
        footer.groups = directory.length ? [{title:industry === 'blog' ? 'Journal' : 'Explore',links:directory.slice(0,3)},
            ...(directory.length > 3 ? [{title:'More from ' + name,links:directory.slice(3)}] : [])] : [];
        footer.layout = {shop:'footer-dark',bookstore:'footer-stacked',blog:'footer-center',portfolio:'footer-rule',
            services:'footer-framed',branding:'footer-columns',single:'footer-minimal'}[industry];
        for (const block of page.blocks) {
            for (const key of ['url','secondUrl','thirdUrl']) {
                if (Object.hasOwn(block,key)) block[key] = checkLink(block[key]);
            }
            for (const item of block.items ?? []) {
                item.url = checkLink(item.url);
            }
        }
        return {id,...page};
    });
}

export const starterSiteTypes = Object.keys(starterPages);

function sampleBrandLogo(industry) {
    const marks = {shop:'site-logo-eco-leaf',blog:'brand-logo-monogram',portfolio:'site-logo-geometric-mark',
        branding:'brand-logo-monogram',bookstore:'site-logo-geometric-mark',services:'brand-logo-isometric-cube',single:'site-logo-orbit-mark'};
    return 'placeholder:' + (marks[industry] ?? 'site-logo-geometric-mark');
}

export function pagePreset(type, industry) {
    if (Object.hasOwn(errorPages,type)) return {title:pageTypes[type],seo:{noindex:true},
        blocks:[block('notFound',errorFields(errorPages[type]))]};
    const profile = industries[industry];
    const hero = (heading, text, button, url) => block('hero',{heading,text,button,url});
    const feature = block('columns',{heading:profile.feature,text:profile.detail,secondHeading:'Talk to us',secondText:'Get in touch with questions or feedback.'});
    const product = industry === 'shop' ? block('product',{
        ...sectionPresets.find(preset => preset.type === 'product').fields,
    }) : block('product',{heading:profile.product,text:profile.detail});
    const contact = block('contact',{heading:'Contact ' + profile.brand});
    const body = samplePageBlocks(type,industry,profile,block) ?? {
        home: () => [block('splitHero',{heading:profile.hero,text:profile.detail,button:'Explore',url:'services.html'}), feature,
            ...(industry === 'blog' || industry === 'portfolio' ? [] : [product]), ...(featured[industry]?.() ?? []), block('newsletter')],
        about: () => [hero('About ' + profile.brand,profile.detail,'Meet us','contact.html'), block('text',{text:'Tell the story behind ' + profile.brand + '.'}), feature],
        contact: () => [hero('Contact us','Get in touch with ' + profile.brand + '.','',''), contact,block('form'),block('map')],
        services: () => [hero(profile.feature,profile.detail,'Ask a question','contact.html'), feature,...(featured[industry]?.() ?? []),block('cta')],
        pricing: () => [hero('Simple pricing',profile.detail,'Contact us','contact.html'),block('pricingGrid'),block('faq')],
        product: () => [hero(profile.product,profile.detail,'Contact us','contact.html'),product,block('image',{caption:profile.product}),block('faq')],
    }[type]();
    const header = block('header',{heading:profile.brand});
    header.navigation = {...starterNavigation(),logo:sampleBrandLogo(industry),action:{label:'',url:''},
        items:[[header.button,header.url],[header.secondButton,header.secondUrl],[header.thirdButton,header.thirdUrl]]
            .filter(([label,url]) => label && url).map(([label,url]) => ({label,url,children:[]}))};
    return {title:pageTypes[type], blocks:[header, ...body, block('footer',{heading:profile.brand})]};
}
