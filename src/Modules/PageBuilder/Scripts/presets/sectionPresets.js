import { libraryLayouts } from './libraryPresets.js';
import { defaultMedia } from '../media/media.js';
import { defaultFormFields } from '../forms/formFields.js';
import { starterNavigation } from '../navigation/navigation.js';
import { samplePhotos } from '../../../MediaLibrary/Scripts/mediaLibrary.js';

const variants = {
    hero:[
        ['Minimal hero','hero','minimal'], ['Magazine hero','splitHero','reverse'],
        ['Full-bleed hero','splitHero','cover'], ['Product launch hero','splitHero','product'],
        ['Studio hero','splitHero','editorial'], ['Event hero','hero','banner'],
        ['Portfolio hero','splitHero','stacked'], ['Statement hero','hero','statement'],
        ['Split-screen hero','splitHero','split'], ['Quiet hero','hero','framed'],
    ],
    pricing:[
        ['Side-by-side plans','pricingGrid','comparison'], ['Featured plan','pricingGrid','featured'],
        ['Starter and Pro','pricingGrid','duo'], ['Single offer','pricing','framed'],
        ['Compact pricing rows','pricingGrid','list'], ['Agency packages','pricingGrid','editorial'],
        ['Enterprise quotes','pricingGrid','stacked'], ['Membership tiers','pricingGrid','cards'],
        ['Usage-based pricing','pricingGrid','compact'], ['Annual plans','pricingGrid','outline'],
    ],
    form:[
        ['Quick inquiry form','form','compact'], ['Project brief form','form','split'],
        ['Support request form','form','duo'], ['Book a consultation','form','editorial'],
        ['Wholesale application','form','framed'], ['Event registration','form','statement'],
        ['Press inquiry','form','outline'], ['Partnership inquiry','form','reverse'],
        ['Feedback form','form','stacked'], ['Request a quote','form','banner'],
    ],
    catalog:[
        ['Product card grid','productGrid','cards'], ['Product list with images','productGrid','list'],
        ['Two-column catalog','productGrid','duo'], ['Featured product grid','productGrid','featured'],
        ['Compact product shelf','productGrid','compact'], ['Editorial catalog','productGrid','editorial'],
        ['Product lookbook','productGrid','cover'], ['Framed collection','productGrid','outline'],
        ['Stacked product cards','productGrid','stacked'], ['Image-first collection','productGrid','tiles'],
    ],
    product:[
        ['Product detail with image left','product','split'], ['Product detail with image right','product','reverse'],
        ['Image-first product detail','product','stacked'], ['Full-bleed product detail','product','cover'],
        ['Product spotlight banner','product','banner'], ['Minimal product detail','product','minimal'],
        ['Framed product detail','product','framed'], ['Editorial product detail','product','editorial'],
        ['Compact product detail','product','compact'], ['Centered product presentation','product','statement'],
    ],
    reviews:[
        ['Review card grid','testimonialGrid','cards'], ['Featured customer review','testimonialGrid','featured'],
        ['Two-up reviews','testimonialGrid','duo'], ['Review excerpts','testimonialGrid','compact'],
        ['Review list','testimonialGrid','list'], ['Framed review cards','testimonialGrid','outline'],
        ['Editorial testimonials','testimonialGrid','editorial'], ['Stacked testimonials','testimonialGrid','stacked'],
        ['Customer spotlight','testimonialGrid','split'], ['Single customer quote','quote','statement'],
    ],
    cta:[
        ['Split call to action','cta','split'], ['Full-width action banner','cta','banner'],
        ['Centered invitation','cta','statement'], ['Minimal call to action','cta','minimal'],
        ['Call to action with image','cta','cover'], ['Framed invitation','cta','framed'],
        ['Compact action bar','cta','compact'], ['Editorial invitation','cta','editorial'],
        ['Two-action call to action','cta','duo'], ['Outline action card','cta','outline'],
    ],
    menu:[
        ['Compact menu','header','compact'], ['Centered menu','header','statement'],
        ['Framed navigation','header','framed'], ['Logo and action menu','header','split'],
        ['Menu with utility links','header','outline'], ['Catalog navigation','header','editorial'],
        ['Click-only dropdown menu','header','minimal'], ['Multi-level menu','header','stacked'],
        ['Mega menu','header','duo'], ['Mega menu with image','header','cover'],
    ],
};

// Two distinct menu configurations for each ribbon style.
const combinedMenus = [
    ['Split ribbon with contact links','split',4,'standard','bar','Summit Studio','Contact us'],
    ['Split ribbon with nested navigation','split',7,'centered','icon','Orbit Works','Book a visit'],
    ['Centered notice with compact menu','centered',0,'centered','none','Mosaic Press',''],
    ['Centered notice with mega menu','centered',8,'standard','bar','Current Supply','View catalog'],
    ['Dark utility ribbon with click menu','dark',6,'bold','icon','Beacon Support','Get help'],
    ['Dark utility ribbon with image mega menu','dark',9,'standard','bar','Summit Supply','Shop now'],
    ['Accent ribbon with catalog menu','accent',5,'bold','bar','Sprout Goods','Shop now'],
    ['Accent ribbon with centered menu','accent',1,'centered','none','Mosaic Market','Visit us'],
    ['Gradient ribbon with nested menu','gradient',7,'standard','icon','Orbit Studio','Get in touch'],
    ['Gradient ribbon with framed menu','gradient',2,'bold','none','Current Design','Request a quote'],
    ['Pill ribbon with compact menu','pills',0,'standard','icon','Sprout Co.',''],
    ['Pill ribbon with mega menu','pills',8,'centered','bar','Mosaic Collection','View catalog'],
    ['Outlined ribbon with click menu','outlined',6,'centered','none','Beacon Legal','Contact us'],
    ['Outlined ribbon with image mega menu','outlined',9,'bold','icon','Summit Outdoors','Explore'],
    ['Minimal ribbon with split menu','minimal',3,'standard','icon','Current Journal','Subscribe'],
    ['Minimal ribbon with nested menu','minimal',7,'bold','bar','Beacon Resources','Browse guides'],
    ['Stacked ribbon with catalog menu','stacked',5,'centered','bar','Sprout Pantry','View products'],
    ['Stacked ribbon with utility menu','stacked',4,'standard','none','Mosaic Community','Join us'],
    ['Separated ribbon links with compact menu','chips',0,'bold','none','Summit Desk',''],
    ['Separated ribbon links with click mega menu','chips',8,'standard','icon','Orbit Shop','View offers'],
];

export const sectionLayouts = new Set([
    ...Object.values(variants).flat().map(([, ,layout]) => layout),
    ...libraryLayouts,
    'topbar','one-column','two-columns','narrow-left','narrow-right','image-left','image-right','image-center',
]);

const formField = (type,label,name,placeholder = '',choices = '',required = true) =>
    ({type,label,name,placeholder,choices,required});
const formExtras = [
    [], [formField('url','Website','website','https://', '', false),formField('select','Budget','budget','','Under $5,000\n$5,000–$15,000\n$15,000+')],
    [formField('select','Topic','topic','','Orders\nAccount\nTechnical help'),formField('text','Reference number','reference','','',false)],
    [formField('date','Preferred date','date'),formField('tel','Phone','phone')],
    [formField('text','Company','company'),formField('url','Company website','website','https://')],
    [formField('number','Guests','guests','1'),formField('select','Session','session','','Morning\nAfternoon')],
    [formField('text','Publication','publication'),formField('date','Deadline','deadline')],
    [formField('select','Partnership type','partnership','','Co-marketing\nReseller\nSponsorship')],
    [formField('radio','Overall experience','rating','','Excellent\nGood\nCould be better')],
    [formField('select','Service','service','','Design\nDevelopment\nConsulting'),formField('date','Target date','target_date')],
];

function menuVariant(index) {
    const navigation = starterNavigation();
    const marks = ['site-logo-geometric-mark','brand-logo-monogram','brand-logo-isometric-cube','horizontal-logo-atelier-studio','site-logo-orbit-mark'];
    navigation.logo = 'placeholder:' + marks[index % marks.length];
    const explore = navigation.items[1];
    if (index === 0) {
        navigation.items = [navigation.items[0],navigation.items[2]];
        navigation.action = {label:'',url:''};
    }
    if (index === 1) navigation.mode = 'centered';
    if (index === 2) navigation.mode = 'bold';
    if (index === 4) navigation.items.push({label:'Support',url:'contact.html',children:[]});
    if (index === 5) {
        explore.label = 'Shop';
        explore.children = [{label:'Products',url:'product-list.html'},{label:'Cart',url:'cart.html'}];
    }
    if (index === 6) navigation.trigger = 'click';
    if (index >= 7) {
        explore.children = [
            {label:'Shop',url:'product-list.html',children:[{label:'Featured product',url:'product.html'},{label:'Cart',url:'cart.html'}]},
            {label:'Resources',url:'blog-list.html',children:[{label:'Latest article',url:'blog-details.html'},{label:'Contact us',url:'contact.html'}]},
        ];
    }
    if (index >= 8) navigation.dropdownLayout = 'mega';
    if (index === 9) {
        explore.image = 'placeholder:product-ceramic-desk-lamp';
        explore.imageAlt = 'A sculptural ceramic desk lamp';
    }
    return navigation;
}

function fieldsFor(category,type,index,name) {
    const products = ['Ceramic desk lamp','Wireless headphones','Daily face serum','Pocket speaker'];
    const assets = ['product-ceramic-desk-lamp','product-wireless-headphones','product-skincare-serum','product-minimal-device'];
    const descriptions = ['Sculptural ceramic lamp on a neutral plinth','Over-ear wireless headphones','Face serum in a glass dropper bottle','Compact speaker with a metallic finish'];
    const copy = ['Warm light and a sculptural ceramic base for a desk or bedside table.','Soft over-ear cushions and a streamlined design for everyday listening.','A lightweight serum for a simple daily routine.','A compact speaker that goes from shelf to workbench.'];
    switch (category) {
        case 'hero': {
            const asset = {1:'blog-cover-remote-workspace',2:'hero-banner-architecture',3:'product-skincare-serum',
                4:'hero-banner-saas-studio',6:'portfolio-brand-packaging',8:'animated-svg-hero-waves'}[index];
            const photo = samplePhotos.find(item => item.id === asset);
            return {heading:['Less noise. More focus.','Stories worth a closer look','Go a little farther','The daily skincare edit',
                'Design for the everyday','A day for new ideas','Selected work','Make room for something better','A clearer way to work','A place to begin'][index],
                text:['An independent workspace for ideas, drafts and the work in between.','Field notes, interviews and reporting from our contributors.','Discover quiet spaces designed around light and texture.','A considered selection for your morning routine.','Inside the workshop where each collection begins.','Join the team for an afternoon of talks and open studios.','Recent commissions in photography, identity and art direction.','Discover the next collection for your home.','Plan the brief, review the work and hand it over together.','Explore our practice and find the right starting point.'][index],
                ...(photo ? {image:'placeholder:' + photo.id,alt:photo.alt} : {})};
        }
        case 'pricing': {
            if (type === 'pricing') return {heading:'Complete package',price:'$249',text:'A one-time payment for the complete toolkit.'};
            const items = defaultMedia(type).slice(0,index === 2 ? 2 : 3);
            return {heading:index === 9 ? 'Annual memberships' : index === 8 ? 'Pay for what you use' : 'Choose a plan',items:items.map((item,position) => ({
                ...item,
                ...(index === 6 ? {price:'Custom quote',button:'Talk to sales'} : {}),
                ...(index === 8 ? {price:['$0.02 / action','$0.05 / action','Volume pricing'][position]} : {}),
                ...(index === 9 ? {price:['$190 / year','$490 / year','$990 / year'][position]} : {}),
            }))};
        }
        case 'form': {
            const [nameField,email,message] = defaultFormFields('form');
            return {heading:['Send a message','Tell us about your project','How can we help?','Arrange a consultation','Become a stockist','Reserve your place','Contact the press desk','Work with our team','Share your experience','Request an estimate'][index],
                text:['Send your question to the studio.','Share the audience, deliverables and timing you have in mind.','Tell us what you tried and where you got stuck.','Choose a time and tell us what you’d like to discuss.','Introduce your shop and the collection you’re interested in.','Leave your details for the event organizer.','Include your publication and deadline.','Outline the partnership you have in mind.','Tell us what worked and what you would change.','Describe the work so we can prepare an estimate.'][index],
                button:['Send message','Send project brief','Request support','Request a consultation','Send stockist inquiry','Request a place','Send press inquiry','Propose a partnership','Send feedback','Request an estimate'][index],
                formFields:[...(index === 0 ? [email] : [nameField,email]),...formExtras[index],{...message,placeholder:'Tell us what you need'}]};
        }
        case 'catalog':
            return {heading:'Shop the collection',items:products.slice(0,index === 2 ? 2 : 4).map((heading,position) => ({
                kind:'image',src:'placeholder:' + assets[position],heading,
                alt:descriptions[position],
                text:copy[position],
                price:['$28','$22','$18','$14'][position],badge:position === 0 ? 'New arrival' : '',button:'View product',url:'product.html',
            }))};
        case 'product':
            return {heading:products[index % products.length],image:'placeholder:' + assets[index % 4],alt:descriptions[index % 4],
                text:copy[index % 4],
                details:['Material · Glazed ceramic\nFinish · Matte','Fit · Over-ear\nConnectivity · Bluetooth',
                    'Size · 30 mL\nPackaging · Glass bottle','Finish · Brushed metal\nConnectivity · Bluetooth'][index % 4],
                price:['$28','$22','$18','$14'][index % products.length],button:'View cart',url:'cart.html'};
        case 'reviews':
            return type === 'quote' ? {text:'A thoughtful design that makes our daily work much easier.',caption:'Morgan Lee, founder'}
                : {heading:'Customer stories',items:defaultMedia(type).slice(0,index === 2 ? 2 : index === 8 ? 1 : 3).map((item,position) =>
                    ({...item,badge:index === 3 ? ['Studio workflow','Design review','Team handover'][position] : item.badge}))};
        case 'cta':
            return {heading:['Let’s build something together','Find your next favorite','Make the first move','Need a hand?',
                'Take the scenic route','Ready when you are','Get updates','Bring your idea to life','Choose your next step','Talk with our team'][index],
                text:['Tell the studio about your audience and the work you have in mind.','Explore the latest prints and everyday objects from our shop.','Send us a short brief and we’ll get back to you about the next step.','Ask a question about an order, a return or a product.','Read the field notes behind our latest coastal photographs.','Tell us your timing so we can discuss availability.','Catch up with new stories from the studio.','See how we take a commission from sketchbook to launch.','Explore our work or get to know the people who made it.','Send a question directly to the studio.'][index],
                button:['Start a project','Browse the collection','Send a brief','Contact support','Read the story','Check availability','Read the journal','Explore our process','Explore our work','Get in touch'][index],
                url:['contact.html','product-list.html','contact.html','contact.html','blog-details.html','contact.html','blog-list.html','about.html','portfolio.html','contact.html'][index],
                ...(index === 4 ? {image:'placeholder:hero-banner-architecture',alt:'Sunlit modern architecture'} : {}),
                ...(index === 8 ? {secondButton:'Read our story',secondUrl:'about.html'} : {})};
        case 'menu':
            return {navigation:menuVariant(index)};
    }
}

const entry = (heading,text,badge = '') => ({kind:'text',heading,text,badge});

export const sectionPresets = [
    {category:'form',name:'Workshop registration',type:'form',fields:{
        heading:'Reserve a studio session',text:'Pick a workshop and a time. We’ll email you the materials list.',
        button:'Request a place',formLayout:{columns:2,choices:'pills'},formFields:[
            ...defaultFormFields('form').slice(0,2),
            {...formField('select','Workshop','workshop','Choose a workshop','Screen printing\nBookbinding\nStudio photography'),width:'full'},
            formField('radio','Preferred session','session','','Morning\nAfternoon\nEvening'),
            {...formField('checkbox','Email me about upcoming workshops','updates','','',false),width:'full'},
        ]}},
    {category:'content',name:'Studio project timeline',type:'timeline',fields:{
        eyebrow:'Working together',heading:'From first conversation to launch',items:defaultMedia('timeline')}},
    {category:'content',name:'Visitor questions',type:'accordion',fields:{items:defaultMedia('accordion')}},
    {category:'content',name:'Product care guide',type:'accordion',fields:{
        eyebrow:'Care guide',heading:'Looking after your canvas tote',items:[
            entry('Everyday cleaning','Brush away dry dirt first. Dab small marks with a damp cloth and let the canvas air dry.'),
            entry('Storage between outings','Empty the inside pockets and fold the bag loosely. Store it somewhere dry.'),
            entry('A loose seam or handle?','Send a close-up of the stitching when you contact us so we can suggest the right repair.'),
        ]}},
    {category:'content',name:'Reading circle agenda',type:'timeline',fields:{
        eyebrow:'At the bookshop',heading:'An evening around one book',items:[
            entry('Pick a passage','Bring a line that stayed with you. We open by reading a few aloud.','Opening'),
            entry('Compare notes','Explore a character, setting or decision that divided the room.','Discussion'),
            entry('Choose the next read','Share a recommendation and help choose the title for our next meeting.','Closing'),
        ]}},
    {category:'content',name:'Commission inquiry guide',type:'accordion',fields:{
        eyebrow:'Commissions',heading:'Before we start a project',items:[
            entry('What goes in the brief?','Tell us who the work is for, where it will appear and which deliverables you need.'),
            entry('How does the estimate work?','We review the brief and agree on scope, usage and timing before booking production.'),
            entry('Who reviews the first edit?','Nominate one contact to gather feedback so revisions arrive in a single round.'),
        ]}},
    {category:'content',name:'Editorial pitch guide',type:'accordion',fields:{
        eyebrow:'Contributors',heading:'Pitch a field note',items:[
            entry('Start with a scene','Describe one place, person or moment you can report on firsthand.'),
            entry('Tell us why now','Include the question behind the story and what you hope to learn.'),
            entry('Send a short outline','Share a working title, a paragraph of your idea and a link to previous work.'),
        ]}},
    {category:'content',name:'Brand toolkit index',type:'featureGrid',fields:{
        eyebrow:'Resources',heading:'Inside the brand toolkit',items:[
            {...entry('Identity','Logo treatments, spacing and examples for small screens.','01'),button:'View guidelines',url:'brand-guidelines.html'},
            {...entry('Voice','The story and language behind the identity.','02'),button:'Read our story',url:'brand-story.html'},
            {...entry('In use','See how the system carries across a campaign.','03'),button:'Explore campaign',url:'campaign.html'},
        ]}},
    ...Object.entries(variants).flatMap(([category,entries]) =>
        entries.map(([name,type,layout],index) => ({category,name,type,fields:{layout,...fieldsFor(category,type,index,name)}}))),
    ...combinedMenus.map(([name,variant,base,mode,search,heading,action],index) => {
        const navigation = menuVariant(base);
        const logoName = heading.split(' ')[0];
        const logos = {Summit:'brand-logo-isometric-cube',Orbit:'site-logo-orbit-mark',Mosaic:'brand-logo-monogram',
            Current:'site-logo-orbit-mark',Beacon:'site-logo-geometric-mark',Sprout:'site-logo-eco-leaf'};
        const catalog = [5,8,9].includes(base);
        Object.assign(navigation,{
            mode,search,logo:'placeholder:' + logos[logoName],
            logoOnly:false,
            action:{label:action,url:action ? (catalog ? 'product-list.html' : 'contact.html') : ''},
            trigger:name.includes('click') ? 'click' : navigation.trigger,
            dropdownIcon:index % 3 === 0 ? 'ArrowDown' : 'ChevronDown',
            dropdownIconPosition:index % 4 === 0 ? 'left' : 'right',
            ribbon:{
                variant, hideOnScroll:index % 4 !== 1,
                message:catalog ? 'Free shipping on orders over $50' : 'Open Monday to Friday',
                email:index % 2 === 0 ? 'hello@example.com' : '',
                phone:index % 2 === 0 ? '+1 202 555 0100' : '',
                links:catalog ? [{label:'Order help',url:'contact.html'},{label:'Cart',url:'cart.html'}]
                    : [{label:'Hours',url:'about.html'},{label:'Contact',url:'contact.html'}],
            },
        });
        return {category:'menu',name,type:'header',fields:{heading,navigation}};
    }),
];
