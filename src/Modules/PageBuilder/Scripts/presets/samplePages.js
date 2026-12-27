import { defaultMedia } from '../media/media.js';
import { sectionPresets } from './sectionPresets.js';

export const samplePageNames = {
    'blog-list':'Blog listing', 'blog-list-sidebar':'Blog listing with sidebar',
    'blog-details':'Blog article', 'blog-details-sidebar':'Blog article with sidebar',
    'product-list':'Product listing', 'cart':'Cart', 'checkout':'Checkout', 'account':'Account',
    'order-history':'Order history', 'privacy-policy':'Privacy policy',
    'portfolio':'Portfolio', 'projects':'Projects', 'project-details':'Project case study', 'skills':'Skills', 'hire-me':'Hire me',
    'book-list':'Book catalog', 'book-details':'Book details', 'reading-list':'Reading list', 'book-events':'Book events',
    'brand-story':'Brand story', 'brand-guidelines':'Brand guidelines', 'campaign':'Brand campaign',
    'landing':'Single-page site',
};

export const starterPages = {
    services:['home','services','about','contact'],
    shop:['home','product-list','product','cart','checkout','account','order-history','contact','privacy-policy'],
    blog:['home','blog-list','blog-list-sidebar','blog-details','blog-details-sidebar','about','contact'],
    portfolio:['home','about','portfolio','projects','project-details','skills','hire-me','contact'],
    bookstore:['home','book-list','book-details','reading-list','book-events','cart','checkout','contact','privacy-policy'],
    branding:['home','brand-story','brand-guidelines','campaign','project-details','contact'],
    single:['home'],
};

const sidebar = {sidebarTitle:'About the journal',sidebarText:'Notes on design, fieldwork and the ideas we keep coming back to.\n\nTopics\nDesign process\nField notes\nInterviews'};
const article = {heading:'A walk away from the usual',eyebrow:'Field Notes · 4 min read',image:'placeholder:hero-banner-architecture',
    alt:'Sunlit modern architecture',text:'We left early, before the trail filled up. Without a fixed route, we had time to notice the quieter parts of the landscape.\n\nThe first hour\nWe followed the creek and stopped whenever the light changed. The best photographs came from those pauses.\n\nWhat we brought back\nA few sketches, a full notebook and a reminder to make room for unplanned work.'};
const book = {heading:'Notes from the North',eyebrow:'Fiction',price:'$18',image:'placeholder:404-lost-compass',alt:'An illustrated compass',
    text:'A collection of quiet stories about place, memory and the people who stay with us.',details:'Paperback · 240 pages\nAuthor: Sam Ellis',button:'View cart',url:'cart.html'};

export function serviceHighlights() {
    return [
        {kind:'image',src:'placeholder:service-design-collaboration',alt:'Design collaboration',heading:'Website design',text:'A responsive site with clear navigation and room for your content.'},
        {kind:'image',src:'placeholder:service-team-workshop',alt:'A team workshop',heading:'Content planning',text:'Turn your ideas into a page structure and a practical writing checklist.'},
        {kind:'image',src:'placeholder:service-cloud-infrastructure',alt:'Cloud infrastructure illustration',heading:'Ongoing support',text:'Keep your site current with regular updates and a clear handover.'},
    ];
}

export function samplePageBlocks(type, industry, profile, block) {
    const hero = (heading,text,button = '',url = '') => block('hero',{heading,text,button,url,layout:'minimal'});
    const cta = (heading,text,button,url) => block('cta',{heading,text,button,url,layout:'banner'});
    const copy = (heading,text) => [block('heading',{heading}),block('text',{text})];
    const sample = (name,overrides = {}) => {
        const preset = sectionPresets.find(item => item.name === name);
        return block(preset.type,{...structuredClone(preset.fields),...overrides});
    };
    const posts = (showSidebar = false) => block('articleGrid',{
        ...(showSidebar ? sidebar : {}),layout:showSidebar ? 'list' : 'editorial',
        items:defaultMedia('articleGrid').map(item => ({...item,url:showSidebar ? item.url.replace('blog-details.html','blog-details-sidebar.html') : item.url})),
    });
    const catalog = isBooks => sample('Product card grid',isBooks ? {heading:'Browse books',eyebrow:'Bookshop',
        items:[
            {kind:'image',src:'placeholder:404-lost-compass',alt:'An illustrated compass',heading:book.heading,price:'$18',text:'Short fiction',button:'View book',url:'book-details.html'},
            {kind:'image',src:'placeholder:blog-cover-design-swatches',alt:'A collection of color swatches',heading:'An Atlas of Color',price:'$26',text:'Art and design',button:'View book',url:'book-details.html'},
            {kind:'image',src:'placeholder:people-designer-portrait',alt:'Portrait of a designer',heading:'West of Here',price:'$16',text:'Essays',button:'View book',url:'book-details.html'},
        ]} : {heading:'Shop all products'});
    const work = () => block('portfolioGrid',{layout:'editorial',items:defaultMedia('portfolioGrid')});
    const journalSections = () => [
        block('columns',{anchor:'design-process',layout:'image-right',image:'placeholder:blog-cover-remote-workspace',alt:'A desk arranged for remote work',
            heading:'How ideas take shape',text:'We started with a page of rough sketches and tested the smallest version first.'}),
        block('columns',{anchor:'studio',layout:'image-left',image:'placeholder:portfolio-studio-interior',alt:'Sunlit studio',
            heading:'A closer look at the studio',text:'A shared wall holds work in progress so that everyone can see what’s being tested.'}),
    ];
    const form = (name,heading) => sample(name,{heading,text:'Send an inquiry after you connect a form endpoint.'});
    const itemName = industry === 'bookstore' ? book.heading : profile.product;
    const price = industry === 'bookstore' ? '$18' : '$28';
    const priceSummary = block('columns',{heading:'Order summary',text:`1 × ${itemName} · ${price}\nSubtotal · ${price}`,secondHeading:'Delivery',
        secondText:'Shipping and applicable taxes are calculated by your store at checkout.'});
    const home = () => {
        const header = block('splitHero',{heading:profile.hero,text:profile.detail,layout:'editorial'});
        switch (industry) {
            case 'services': return [{...header,eyebrow:'Independent web studio',layout:'split',image:'placeholder:hero-banner-saas-studio',
                alt:'A modern software design studio',button:'View services',url:'services.html',secondButton:'Discuss a project',secondUrl:'contact.html'},
                block('featureGrid',{eyebrow:'Services',heading:'What we can help with',items:serviceHighlights()}),
                block('columns',{layout:'image-left',image:'placeholder:service-design-collaboration',alt:'A team reviewing designs around a table',
                    heading:'A clear process from day one',text:'We agree on scope and timing before work begins, then review the site with you before it goes live.'}),
                sample('Studio project timeline'),cta('Tell us what you need','Share your goals and timeline so we can suggest a starting point.','Start an inquiry','contact.html')];
            case 'blog': return [{...header,layout:'reverse',image:'placeholder:blog-cover-remote-workspace',alt:'A desk arranged for remote work',
                button:'Read the journal',url:'blog-list.html',secondButton:'About',secondUrl:'about.html'},posts(),sample('Editorial pitch guide'),block('newsletter')];
            case 'shop': return [{...header,layout:'product',button:'Browse products',url:'product-list.html',secondButton:'View cart',secondUrl:'cart.html',
                image:'placeholder:product-ceramic-desk-lamp',alt:'A sculptural ceramic desk lamp'},
                catalog(false),sample('Product care guide'),sample('Review card grid'),block('newsletter')];
            case 'portfolio': return [{...header,layout:'stacked',image:'placeholder:hero-banner-architecture',alt:'Contemporary architecture with warm surfaces',
                button:'View portfolio',url:'portfolio.html',secondButton:'Hire me',secondUrl:'hire-me.html'},
                work(),sample('Commission inquiry guide'),cta('Have a project in mind?','Tell me what you’re working on.','Start a project','hire-me.html')];
            case 'bookstore': return [{...header,button:'Browse books',url:'book-list.html',secondButton:'Upcoming events',secondUrl:'book-events.html',image:'placeholder:blog-cover-remote-workspace',alt:'A desk arranged for remote work'},
                catalog(true),sample('Reading circle agenda'),cta('Find your next read','Explore the books our staff are recommending.','Read the list','reading-list.html')];
            case 'branding': return [{...header,image:'placeholder:portfolio-brand-packaging',alt:'A coordinated set of branded packaging',
                button:'Meet the brand',url:'brand-story.html',secondButton:'Brand guidelines',secondUrl:'brand-guidelines.html'},
                ...copy('What we stand for','Careful work, clear language and design built to last.'),block('brandStrip'),sample('Brand toolkit index'),work()];
            case 'single': return [{...header,image:'placeholder:animated-svg-hero-waves',alt:'Flowing abstract waves',button:'Learn more',url:'#details'},
                block('featureGrid',{anchor:'details'}),sample('Two-up reviews',{anchor:'reviews'}),
                block('pricingGrid',{anchor:'pricing',items:defaultMedia('pricingGrid').map(item => ({...item,url:'#contact'}))}),
                sample('Commission inquiry guide'),block('form',{anchor:'contact'})];
        }
        return null;
    };
    const templates = {
        home,
        services:() => industry === 'services' ? [hero('Design and support','Choose the kind of help that fits your project.'),
            block('featureGrid',{heading:'Services',items:serviceHighlights()}),
            block('faq',{heading:'Before we start',question:'What should I bring to the first meeting?',text:'Your goals, any existing website, and a rough idea of timing.',
                secondHeading:'Can you help after launch?',secondText:'Yes. We can agree on an ongoing support plan or hand the site over to your team.'}),
            cta('Discuss your project','Let’s talk through the scope and timing.','Get in touch','contact.html')] : null,
        contact:() => industry === 'services' ? [hero('Contact the studio','Share a little about your project and the help you’re looking for.'),
            form('Project brief form','Project inquiry')] : null,
        'blog-list':() => [hero('Journal','The latest stories, interviews and field notes.'),posts()],
        'blog-list-sidebar':() => [hero('Journal','Browse stories and recurring topics.'),posts(true)],
        'blog-details':() => [block('article',article),...journalSections(),cta('Keep reading','Find more stories in the journal.','Browse articles','blog-list.html')],
        'blog-details-sidebar':() => [block('article',{...article,...sidebar}),...journalSections(),cta('Keep reading','Find more stories and notes.','Browse articles','blog-list-sidebar.html')],
        'product-list':() => [hero('Shop all products','Find the essentials for work and everyday life.'),catalog(false)],
        product:() => industry === 'shop' ? [sample('Product detail with image left',{heading:profile.product}),sample('Review card grid'),
            ...copy('Delivery and returns','Add delivery estimates, available regions and the returns window.'),cta('Continue shopping','See what else is in the collection.','Browse products','product-list.html')] : null,
        cart:() => [hero('Your cart','Review the items in this sample order.'),priceSummary,
            cta('Ready to check out?','Review your order and delivery details.','Continue to checkout','checkout.html')],
        checkout:() => [hero('Checkout','Review the order and add delivery details.'),priceSummary,block('form',{heading:'Delivery details',
            text:'Sample checkout layout. Connect your commerce platform before accepting orders.',button:'Submit order',formFields:[
                {type:'text',name:'name',label:'Full name',required:true},
                {type:'email',name:'email',label:'Email',required:true},
                {type:'text',name:'address',label:'Delivery address',required:true},
                {type:'text',name:'postal_code',label:'Postal code',required:true},
            ]})],
        account:() => [hero('Your account','A sample account dashboard for your store.'),block('columns',{heading:'Profile',text:'Name and contact details appear here.',
            secondHeading:'Addresses',secondText:'Saved delivery addresses appear here.'}),cta('Past purchases','View sample orders and delivery status.','Order history','order-history.html')],
        'order-history':() => [hero('Order history','Sample purchases and status.'),block('columns',{heading:'Order #1042 · Delivered',text:`1 × ${itemName} · ${price}`,
            secondHeading:'Order #1048 · In progress',secondText:'2 items · $42'}),cta('Need help with an order?','Tell us what you need.','Contact us','contact.html')],
        'privacy-policy':() => [hero('Privacy policy','An outline to complete with your actual data practices.'),
            ...copy('Information you collect','Describe information customers provide and data your site collects automatically.'),
            ...copy('How you use and retain information','Document your purposes, retention periods, service providers and customer choices.'),
            ...copy('Contact and requests','Add the contact details customers should use for privacy questions.')],
        portfolio:() => [hero('Portfolio','A selection of commissioned and independent work.'),work()],
        projects:() => [hero('Projects','Browse the work by project.'),{...work(),layout:'list'}],
        'project-details':() => [block('article',{heading:'Building an identity for Northline',anchor:'northline',eyebrow:'Case study · Brand identity',image:'placeholder:portfolio-brand-packaging',
            alt:'Coordinated boxes and printed packaging',text:'The brief\nCreate a clear identity for a small team expanding into new markets.\n\nThe work\nWe built a flexible type system, a compact palette and a guide the team could use in-house.'}),
            block('columns',{anchor:'coast',layout:'image-left',image:'placeholder:hero-banner-architecture',alt:'Sunlit modern architecture',
                heading:'A quieter coast',text:'We shot the campaign from a single stretch of coast, following the changing light from dawn until midday.'}),
            block('columns',{anchor:'first-cup',layout:'image-right',image:'placeholder:blog-cover-remote-workspace',alt:'A desk arranged for remote work',
                heading:'The first cup',text:'We paired photographs of familiar objects with short interviews about how people begin their mornings.'}),
            cta('Working on something similar?','I’d like to hear about it.',
                industry === 'branding' ? 'Get in touch' : 'Hire me',industry === 'branding' ? 'contact.html' : 'hire-me.html')],
        skills:() => [hero('Skills and services','Ways I can help your team.'),block('featureGrid',{heading:'What I do',items:[
            {kind:'text',heading:'Brand identity',text:'Visual systems, identity guidelines and art direction.'},
            {kind:'text',heading:'Web design',text:'Responsive interfaces, content structure and prototypes.'},
            {kind:'text',heading:'Design support',text:'Site reviews, component libraries and documentation.'},
        ]}),cta('Start a conversation','Tell me what you need.','Hire me','hire-me.html')],
        'hire-me':() => [hero('Hire me','Share your goals, timing and the kind of help you need.'),form('Project brief form','Project inquiry'),block('contact')],
        'book-list':() => [hero('Book catalog','Browse staff picks, new releases and favorite backlist titles.'),catalog(true)],
        'book-details':() => [block('product',{...book,layout:'split'}),...copy('About the author','Add a short biography and a link to the author’s other titles.'),sample('Two-up reviews')],
        'reading-list':() => [hero('Reading list','Books we’re reading this month.'),{...catalog(true),heading:'Staff recommendations',layout:'list'}],
        'book-events':() => [hero('Book events','Meet authors and talk about books.'),block('columns',{heading:'Author reading',text:'Thursday · 6:00 pm',
            secondHeading:'Monthly book club',secondText:'Saturday · 11:00 am'}),form('Event registration','Reserve a place')],
        'brand-story':() => [block('article',{heading:'A brand with a clear point of view',eyebrow:'Our story',image:'placeholder:service-design-collaboration',
            alt:'The design team discussing their work',text:'Why we started\nWe wanted to make useful things with a clear purpose.\n\nHow we work\nWe listen closely, test ideas early and leave room for the work to evolve.'}),
            cta('See the design system','Explore the identity principles and examples.','Brand guidelines','brand-guidelines.html')],
        'brand-guidelines':() => [hero('Brand guidelines','A starting point for consistent visuals and voice.'),block('imageGallery'),
            block('columns',{heading:'Visual identity',text:'Add logo, color, typography and spacing rules.',secondHeading:'Voice and tone',secondText:'Write clearly and choose concrete examples.'})],
        campaign:() => [block('splitHero',{heading:'A campaign for better everyday choices',image:'placeholder:hero-banner-gradient-mesh',alt:'Abstract pastel gradient',layout:'cover',
            button:'Get in touch',url:'contact.html',secondButton:'Read the brand story',secondUrl:'brand-story.html'}),
            block('bannerSlider',{items:defaultMedia('bannerSlider').map(item => ({...item,button:'Read the brand story',url:'brand-story.html'}))}),
            block('featureGrid')],
        landing:() => samplePageBlocks('home','single',profile,block),
    };
    return templates[type]?.() ?? null;
}
