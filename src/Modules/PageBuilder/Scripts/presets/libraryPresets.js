import { defaultMedia, studioVideo } from '../media/media.js';
import { starterNavigation } from '../navigation/navigation.js';
import { builtInImages } from '../../../MediaLibrary/Scripts/mediaLibrary.js';

const item = (asset,heading,text = '',button = '',url = '') => ({
    kind:'image',src:'placeholder:' + asset,alt:builtInImages.find(image => image.id === asset)?.alt ?? '',
    heading,text,button,url,
});

const topBars = [
    ['Contact strip','split','Talk to our team',[['Help center','contact.html']],true],
    ['Centered announcement','centered','The fall collection is here',[['See what’s new','product-list.html']]],
    ['Support and order bar','dark','Customer service hours · 9 am–5 pm',[['Order history','order-history.html'],['Contact','contact.html']],true],
    ['Promotional offer bar','accent','Save 15% on your first order',[['Shop the offer','product-list.html']]],
    ['Event announcement','gradient','Studio open house · June 12',[['Book your place','contact.html']]],
    ['Quick links bar','pills','Visit the studio',[['Our work','portfolio.html'],['Book a visit','contact.html']]],
    ['Delivery notice','outlined','Complimentary delivery on orders over $50',[['Shipping details','contact.html']]],
    ['Publication notice','minimal','A new issue is out',[['Read the journal','blog-list.html']]],
    ['Opening hours and location','stacked','Open daily from 10 am to 6 pm',[['Plan your visit','contact.html']],true],
    ['Store shortcuts','chips','Shop and account',[['Catalog','product-list.html'],['Account','account.html'],['Cart','cart.html']]],
].map(([name,variant,message,links,contact]) => [name,'header',{
    layout:'topbar',heading:message,navigation:{
        ...starterNavigation(),items:[],action:{label:'',url:''},
        ribbon:{variant,message,hideOnScroll:false,links:links.map(([label,url]) => ({label,url})),
            ...(contact ? {email:'hello@example.com',phone:'+1 202 555 0100'} : {})},
    },
}]);

const banners = [
    ['Editorial banner slider','banner-split',[
        item('hero-banner-architecture','Design for the everyday','A closer look at the way we work.','Read the story','about.html'),
        item('people-team-portrait','Meet the studio','The people behind the work.','About us','about.html'),
    ]],
    ['Wide landscape slider','banner-wide',[
        item('hero-banner-architecture','Go a little farther','Explore spaces and materials.','Explore','about.html'),
        item('hero-banner-gradient-mesh','A different perspective','Find a place to unwind.','See spaces','about.html'),
    ]],
    ['Product launch slider','banner-reverse',[
        item('product-skincare-serum','The everyday skincare edit','Meet the essentials for a simple routine.','View collection','product-list.html'),
        item('blog-cover-remote-workspace','Make time for yourself','A quieter start to the day.','Browse products','product-list.html'),
    ]],
    ['Campaign overlay slider','banner-overlay',[
        item('hero-banner-architecture','Make time for the outdoors','A new collection for longer days.','Shop now','product-list.html'),
        item('hero-banner-gradient-mesh','A brighter season','Find something worth keeping.','Browse the collection','product-list.html'),
    ]],
    ['Compact offers slider','banner-compact',[
        {kind:'text',heading:'Free delivery over $50',text:'See current shipping options.',button:'Delivery details',url:'contact.html'},
        {kind:'text',heading:'New arrivals this week',text:'Browse what just landed.',button:'See new arrivals',url:'product-list.html'},
    ]],
    ['Photo showcase slider','banner-photo',[
        item('hero-banner-architecture','Morning light'),item('hero-banner-gradient-mesh','Light and texture'),item('people-designer-portrait','Studio portrait'),
    ]],
    ['Event schedule slider','banner-center',[
        {kind:'text',heading:'Design workshop',text:'Saturday · 10 am',button:'Reserve a place',url:'contact.html'},
        {kind:'text',heading:'Studio tour',text:'Sunday · 2 pm',button:'Book a visit',url:'contact.html'},
    ]],
    ['Video and image slider','banner-wide',[
        studioVideo,
        item('service-design-collaboration','Meet the makers','A look at the people and process.','Our story','about.html'),
    ]],
    ['Portfolio split slider','banner-split',[
        item('portfolio-brand-packaging','Northline visual identity','Brand design and art direction.','See the project','project-details.html'),
        item('portfolio-3d-editorial','Field Notes campaign','Photography and editorial design.','See the portfolio','portfolio.html'),
    ]],
].map(([name,layout,items]) => [name,'bannerSlider',{layout,items}]);

const media = [
    ['Two-image gallery','imageGallery',{layout:'duo',heading:'Side by side',items:[item('404-lost-compass','Landscape'),item('blog-cover-abstract-3d','Color study')]}],
    ['Square gallery tiles','imageGallery',{layout:'tiles',heading:'Gallery wall',items:defaultMedia('imageGallery')}],
    ['Editorial image gallery','imageGallery',{layout:'editorial',heading:'Recent work',items:[item('hero-banner-architecture','Featured photograph'),...defaultMedia('imageGallery')]}],
    ['Image gallery with descriptions','imageGallery',{layout:'list',heading:'From the archive',items:[
        item('hero-banner-architecture','Field Notes','Photographs exploring light and materials.'),item('people-engineer-portrait','Studio portraits','The people behind the work.'),
    ]}],
    ['Video playlist with posters','videoGallery',{layout:'stacked',heading:'Watch the series',items:[
        {...studioVideo,heading:'Inside the studio',text:'A short film from the workshop.'},
    ]}],
    ['Wide captioned photo','image',{layout:'photo-wide',url:'placeholder:hero-banner-architecture',alt:'Sunlit modern architecture',caption:'Field notes on light and materials.'}],
];

const group = (title,...links) => ({title,links:links.map(([label,url]) => ({label,url}))});
const shopLinks = group('Shop',['Collection','product-list.html'],['Featured product','product.html']);
const orderLinks = group('Customer care',['Order history','order-history.html'],['Visit your cart','cart.html']);
const studioLinks = group('Inside the studio',['Our approach','about.html'],['Selected work','projects.html']);
const journalLinks = group('Read',['Latest stories','blog-list.html'],['From the archive','blog-details.html']);
const studioSocials = {Instagram:'https://www.instagram.com/',LinkedIn:'https://www.linkedin.com/',Pinterest:'https://www.pinterest.com/'};
const shopPayments = ['Visa','Mastercard','American Express','PayPal','Apple Pay'];
const footerDetails = {
    'footer-minimal':{caption:'© Studio North. All rights reserved.',text:'Design and art direction.',footerOptions:{backToTop:true}},
    'footer-center':{image:'placeholder:site-logo-eco-leaf',groups:[journalLinks],caption:'An independent journal',
        footerOptions:{columns:1,socialStyle:'plain',socials:{Instagram:studioSocials.Instagram,Threads:'https://www.threads.com/'}}},
    'footer-columns':{groups:[shopLinks,orderLinks],caption:'© Everyday Supply',
        footerOptions:{columns:3,widths:[2,1,1],payments:shopPayments,backToTop:true}},
    'footer-dark':{image:'placeholder:horizontal-logo-vertex-cloud-dark',groups:[shopLinks,orderLinks],email:'shop@example.com',caption:'© Common Ground',
        footerOptions:{columns:3,widths:[2,1,1],newsletter:'above',signupTitle:'First look at the collection',
            signupText:'Get studio notes, release dates and early access to limited editions.',signupButton:'Join the list',
            socials:{Instagram:studioSocials.Instagram,Facebook:'https://www.facebook.com/',TikTok:'https://www.tiktok.com/'},payments:shopPayments,backToTop:true}},
    'footer-accent':{image:'placeholder:horizontal-logo-atelier-studio',groups:[studioLinks],caption:'Independent design practice',
        footerOptions:{columns:2,widths:[2,1],socials:studioSocials,backToTop:true}},
    'footer-framed':{email:'studio@example.com',phone:'+1 202 555 0146',address:'Portland, OR · By appointment',groups:[studioLinks],
        footerOptions:{columns:3,widths:[3,2,3],newsletter:'column',signupTitle:'Studio dispatch',signupText:'New commissions and open studio dates, once a month.'}},
    'footer-stacked':{groups:[group('On the shelves',['Browse books','book-list.html'],['Staff picks','reading-list.html']),
        group('In the shop',['Reading circle','book-events.html'],['Ask a bookseller','contact.html'])],
        footerOptions:{newsletter:'below',signupTitle:'The Sunday reading list',signupText:'Three books and a note from our booksellers every Sunday.'}},
    'footer-pills':{image:'placeholder:brand-logo-monogram',groups:[journalLinks],email:'editors@example.com',
        footerOptions:{socials:studioSocials,socialStyle:'square'}},
    'footer-rule':{groups:[studioLinks],caption:'Photography · Identity · Editorial',email:'commissions@example.com',
        footerOptions:{columns:2,widths:[3,2],socials:studioSocials,socialStyle:'plain',backToTop:true}},
};

const footers = [
    ['Minimal legal footer','footer-minimal','Studio North','© Studio North. All rights reserved.',['Privacy','privacy-policy.html'],['','']],
    ['Centered brand footer','footer-center','Field Notes','Stories from the studio.',['About','about.html'],['Journal','blog-list.html']],
    ['Three-column footer','footer-columns','Everyday Supply','Useful goods for everyday life.',['Products','product-list.html'],['Order help','contact.html'],['Account','account.html']],
    ['Dark shop footer','footer-dark','Common Ground','Shop online or visit the studio.',['Shop','product-list.html'],['Account','account.html'],['Privacy','privacy-policy.html']],
    ['Accent footer with links','footer-accent','Beacon Studio','Design and development for small teams.',['Services','services.html'],['Work','portfolio.html'],['Contact','contact.html']],
    ['Framed contact footer','footer-framed','Orbit Studio','Start a project or ask a question.',['Hire me','hire-me.html'],['About','about.html']],
    ['Stacked bookstore footer','footer-stacked','The Reading Room','Independent books and good conversation.',['Books','book-list.html'],['Events','book-events.html'],['Contact','contact.html']],
    ['Footer with pill links','footer-pills','Mosaic Press','Independent publishing and design.',['Journal','blog-list.html'],['Contact','contact.html'],['About','about.html']],
    ['Portfolio footer with a link row','footer-rule','Studio North','Selected work and independent projects.',['Portfolio','portfolio.html'],['Skills','skills.html'],['Hire me','hire-me.html']],
].map(([name,layout,heading,text,[button,url],[secondButton,secondUrl],[thirdButton,thirdUrl] = ['','']]) =>
    [name,'footer',{layout,heading,text,button,url,secondButton,secondUrl,thirdButton,thirdUrl,...footerDetails[layout]}]);

const elements = [
    ['Centered subheading','heading',{level:'h2',align:'center',heading:'A closer look'}],
    ['Small section heading','heading',{level:'h4',heading:'Further reading'}],
    ['Article lead','text',{layout:'text-lead',text:'A short introduction to the story that follows.'}],
    ['Muted fine print','text',{layout:'text-small',text:'Availability and delivery times vary by region.'}],
    ['Centered action button','button',{align:'center',button:'See what’s new',url:'product-list.html'}],
    ['Outline action button','button',{layout:'button-outline',button:'Get in touch',url:'contact.html'}],
    ['Dashed divider','divider',{layout:'rule-dashed'}],
    ['Short accent divider','divider',{layout:'rule-accent'}],
    ['Large spacer','spacer',{size:'large'}],
];

export const libraryPresets = [...topBars,...banners,...media,...footers,...elements];
export const libraryLayouts = libraryPresets.map(([, ,fields]) => fields.layout).filter(Boolean);
