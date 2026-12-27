import { readFooterGroups } from '../footer/footerGroups.js';
import { readDelivery } from '../forms/formDelivery.js';
import { readFooterOptions } from '../footer/footerOptions.js';
import { readNavigation } from '../navigation/navigation.js';
import { validIcon, iconTargets, readIconLayout } from '../components/elementIcons.js';
import { fieldAcceptsIcon, fieldIcon } from '../components/inlineFields.js';
import { readImageStyle } from '../media/imageStyle.js';
import { defaultFormFields, readFormFields, readFormLayout } from '../forms/formFields.js';
import { defaultMedia, mediaBlocks, readMedia } from '../media/media.js';
import { embedBlocks } from '../media/embeds.js';
import { cleanSource, sourceLimit } from '../source/sourceHtml.js';
import { readMotion } from '../canvas/motion.js';
import { sectionLayouts } from '../presets/sectionPresets.js';
import { blockGradients, readGradient, readTheme } from '../themes/theme.js';
import { readBlockSpacing } from '../canvas/blockSpacing.js';

export const maxBlocks = 80;
export const validAnchor = id => typeof id === 'string' && /^[a-z][a-z0-9-]{0,63}$/.test(id);
export const blocks = {
    ...mediaBlocks,
    ...embedBlocks,
    notFound:{label:'404 recovery',fields:{heading:'Page not found',text:'Return to the homepage to keep exploring.',button:'Go to homepage',
        url:'index.html',secondButton:'',secondUrl:'',image:'',alt:''}},
    icon: {label:'Icon',fields:{}},
    splitHero: {label:'Editorial hero', fields:{eyebrow:'Independent studio', heading:'Make space for what’s next',
        text:'Introduce your work with a clear story and a strong call to action.', button:'Explore our work',url:'services.html',
        secondButton:'Get in touch',secondUrl:'contact.html',image:'placeholder:blog-cover-abstract-3d',alt:'Abstract shapes'}},
    hero: {label:'Hero', fields:{heading:'Your next great idea', text:'Introduce the page in one or two sentences.', button:'Learn more', url:'#details'}},
    heading: {label:'Heading', fields:{heading:'Section heading', level:'h2'}},
    text: {label:'Text', fields:{text:'Write your content here.'}},
    image: {label:'Image', fields:{url:'', alt:'', caption:''}},
    button: {label:'Button', fields:{button:'Learn more', url:'#details'}},
    columns: {label:'Columns', fields:{heading:'First column', text:'Add details here.', secondHeading:'Second column', secondText:'Add more details here.',image:'',alt:''}},
    quote: {label:'Quote', fields:{text:'Add a quote.', caption:''}},
    divider: {label:'Divider', fields:{}},
    spacer: {label:'Spacer', fields:{size:'medium'}},
    header: {label:'Header', fields:{heading:'Your brand', button:'Home', url:'home.html', secondButton:'About', secondUrl:'about.html', thirdButton:'Contact', thirdUrl:'contact.html'}},
    footer: {label:'Footer', fields:{image:'',alt:'',email:'',phone:'',address:'',caption:'',heading:'Your brand', text:'A short note about your business.', button:'Contact', url:'contact.html', secondButton:'Home', secondUrl:'home.html',thirdButton:'',thirdUrl:''}},
    cta: {label:'Call to action', fields:{heading:'Ready to get started?', text:'Tell visitors what to do next.', button:'Get started', url:'contact.html',secondButton:'',secondUrl:'',image:'',alt:''}},
    contact: {label:'Contact details', fields:{heading:'Get in touch', text:'Tell us how we can help.', email:'hello@example.com', phone:'', address:''}},
    form: {label:'Contact form', fields:{heading:'Send a message', text:'We’d like to hear from you.', button:'Send message', action:''}},
    newsletter: {label:'Newsletter', fields:{heading:'Stay in the loop', text:'Get updates in your inbox.', button:'Subscribe', action:''}},
    map: {label:'Map', fields:{heading:'Find us', address:'Add your address', url:'', mapUrl:''}},
    pricing: {label:'Pricing card', fields:{heading:'Starter', price:'$19', text:'Describe what’s included.', button:'Choose plan', url:'contact.html'}},
    product: {label:'Product card', fields:{heading:'Featured product', price:'$24', text:'Describe your product.', image:'', alt:'', button:'View product', url:'',details:''}},
    article: {label:'Article', fields:{heading:'Article title',eyebrow:'Journal',text:'Start writing your story.',image:'',alt:'',sidebarTitle:'',sidebarText:''}},
    faq: {label:'FAQ', fields:{heading:'Frequently asked questions', question:'What is included?', text:'Add an answer.', secondHeading:'How can I get started?', secondText:'Add a second answer.'}},
    stats: {label:'Statistics', fields:{heading:'12+', text:'Years of experience', secondHeading:'500+', secondText:'Customers served'}},
};

export const initialLayout = () => ({
    version:1, title:'Untitled page', accent:'#415ac9', background:'#f8fafc', ink:'#18243a',
    blocks:[newBlock('hero'), newBlock('columns')],
});

export function newBlock(type) {
    const block = {type, align:'left', ...blocks[type].fields};
    if (type === 'icon') block.icons = {standalone:'Star'};
    if (['form','newsletter'].includes(type)) block.formFields = defaultFormFields(type);
    if (Object.hasOwn(mediaBlocks,type)) block.items = defaultMedia(type);
    return block;
}

export function readLayout(raw) {
    const data = JSON.parse(raw);
    if (data?.version !== 1 || !Array.isArray(data.blocks) || data.blocks.length > maxBlocks) {
        throw new Error('Choose a page-builder JSON layout with up to 80 blocks.');
    }
    const page = {...initialLayout(), blocks:[]};
    if (typeof data.title === 'string') page.title = data.title.slice(0,120);
    page.motion = readMotion(data.motion);
    page.theme = readTheme(data.theme ?? {...data, link:data.accent, button:data.accent});
    for (const key of ['accent', 'background', 'ink']) page[key] = page.theme[key];
    for (const item of data.blocks) {
        if (!item || !Object.hasOwn(blocks, item.type)) throw new Error('The layout contains an unsupported block.');
        const block = newBlock(item.type);
        for (const key of Object.keys(blocks[item.type].fields)) {
            if (typeof item[key] === 'string') block[key] = item[key].slice(0, /url|action|image/i.test(key) ? 2000 : 4000);
        }
        block.align = ['left','center','right'].includes(item.align) ? item.align : 'left';
        if (sectionLayouts.has(item.layout)) block.layout = item.layout;
        if (item.type === 'accordion' && item.openFirst === true) block.openFirst = true;
        if (item.type === 'timeline' && item.marker === 'dot') block.marker = 'dot';
        const spacing = readBlockSpacing(item.spacing);
        if (Object.keys(spacing).length) block.spacing = spacing;
        if (validAnchor(item.anchor)) block.anchor = item.anchor;
        if (block.type === 'image' || Object.hasOwn(block,'image')) {
            const imageStyle = readImageStyle(item.imageStyle);
            if (imageStyle) block.imageStyle = imageStyle;
        }
        if (item.type === 'heading' && !['h2','h3','h4'].includes(block.level)) block.level = 'h2';
        if (item.type === 'spacer' && !['small','medium','large'].includes(block.size)) block.size = 'medium';
        for (const key of Object.keys(blockGradients)) {
            const gradient = readGradient(item[key]);
            if (gradient) block[key] = gradient;
        }
        if (Object.hasOwn(mediaBlocks,item.type)) block.items = readMedia(item.items,item.type,validIcon);
        if (item.type === 'footer' && Array.isArray(item.groups)) block.groups = readFooterGroups(item.groups);
        if (item.type === 'footer' && item.footerOptions) block.footerOptions = readFooterOptions(item.footerOptions);
        if (item.type === 'header') {
            const navigation = readNavigation(item.navigation,validIcon);
            if (navigation) block.navigation = navigation;
            for (const part of ['navigation','top-bar']) {
                if (typeof item.headerSource?.[part] === 'string') {
                    (block.headerSource ??= {})[part] = cleanSource(item.headerSource[part].slice(0,sourceLimit)).html;
                }
            }
        }
        if (['form','newsletter'].includes(item.type)) {
            if (item.delivery) block.delivery = readDelivery(item.delivery);
            block.formFields = readFormFields(item.formFields,item.type);
            if (item.formLayout) block.formLayout = readFormLayout(item.formLayout,block.layout);
        }
        if (item.icons) {
            const icons = Object.fromEntries(Object.keys(iconTargets).filter(key => validIcon(item.icons[key])
                && (key === 'standalone' ? item.type === 'icon' : Object.hasOwn(blocks[item.type].fields,key)))
                .map(key => [key,item.icons[key]]));
            if (Object.keys(icons).length) block.icons = icons;
        }
        if (item.iconLayout && typeof item.iconLayout === 'object') {
            const entries = Object.entries(item.iconLayout).slice(0,256)
                .filter(([key]) => fieldAcceptsIcon(block,key) && fieldIcon(block,key));
            if (entries.length) block.iconLayout = Object.fromEntries(entries.map(([key,value]) => [key,readIconLayout(value)]));
        }
        const motion = readMotion(item.motion);
        if (motion || item.motion === false) block.motion = motion || false;
        if (typeof item.html === 'string') block.html = cleanSource(item.html.slice(0,sourceLimit)).html;
        page.blocks.push(block);
    }
    return page;
}
