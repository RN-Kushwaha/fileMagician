import { readImageStyle } from './imageStyle.js';

export const mediaBlocks = {
    accordion:{label:'Accordion',fields:{eyebrow:'Visitor guide',heading:'Plan your visit'}},
    timeline:{label:'Timeline',fields:{eyebrow:'Process',heading:'How the work unfolds'}},
    imageGallery:{label:'Image gallery', fields:{heading:'Image gallery'}},
    videoGallery:{label:'Video gallery', fields:{heading:'Video gallery'}},
    mediaCard:{label:'Media card', fields:{}},
    bannerSlider:{label:'Banner slider', fields:{}},
    featureGrid:{label:'Feature grid', fields:{eyebrow:'Why choose us',heading:'Made for the way you work'}},
    pricingGrid:{label:'Pricing plans', fields:{eyebrow:'Plans',heading:'Choose what fits'}},
    testimonialGrid:{label:'Customer stories', fields:{eyebrow:'Testimonials',heading:'Trusted by small teams'}},
    brandStrip:{label:'Brand strip',fields:{eyebrow:'Partners',heading:'In good company'}},
    portfolioGrid:{label:'Portfolio grid',fields:{eyebrow:'Selected work',heading:'Recent projects'}},
    productGrid:{label:'Product listing',fields:{eyebrow:'Shop',heading:'Browse the collection'}},
    articleGrid:{label:'Article listing',fields:{eyebrow:'Journal',heading:'Recent stories',sidebarTitle:'',sidebarText:''}},

};

const image = (title, asset, alt) => ({
    badge:'',price:'',kind:'image', src:'placeholder:' + asset, alt, heading:title, text:'', button:'', url:'', poster:'',
});
export const studioVideo = {...image('Studio reel','portfolio-studio-interior',''),kind:'video',src:'placeholder:studio-reel',poster:'placeholder:portfolio-studio-interior'};

export function defaultMedia(type) {
    const card = (heading,text,badge = '',price = '') => ({...image(heading,'empty-state-folder',''),kind:'text',src:'',heading,text,badge,price});
    switch (type) {
        case 'accordion': return [
            card('When should I arrive?','Allow ten minutes before your session to check in and settle in.'),
            card('What should I bring?','Bring your booking confirmation. A digital copy on your phone is fine.'),
            card('Can I change my booking?','Contact the team with your booking reference and preferred new date.'),
        ];
        case 'timeline': return [
            card('Set the direction','Bring your brief, examples and constraints. Together we agree on the audience and priorities.','Discovery'),
            card('Review a working draft','Explore layouts with real content and leave feedback directly on the draft.','Design'),
            card('Prepare for handover','Walk through the finished site and practice publishing your first update.','Delivery'),
        ];
        case 'featureGrid': return [
            card('Start in minutes','A clear setup path with everything you need to get started.','Setup'),
            card('Make it your own','Choose the layout and details that suit your workflow.','Flexibility'),
            card('Get help when it matters','Find answers and reach a person when you need one.','Support'),
        ];
        case 'pricingGrid': return [
            {...card('Starter','The essentials for an independent project.','','$19 / month'),features:'One workspace\nPersonal project library\nEmail support',button:'Choose Starter',url:'contact.html'},
            {...card('Studio','More room for a growing team.','Most popular','$49 / month'),features:'Five workspaces\nShared component library\nReview and approval tools',button:'Choose Studio',url:'contact.html'},
            {...card('Business','A plan for shared workflows and larger teams.','','$99 / month'),features:'Multiple teams\nCustom workspace roles\nGuided onboarding',button:'Talk to us',url:'contact.html'},
        ];
        case 'testimonialGrid': return [
            {...image('Morgan Lee','avatar-reviewer-1',''),badge:'Founder',text:'We finally have a site our whole team can manage.'},
            {...image('Riley James','avatar-reviewer-2',''),badge:'Creative director',text:'The new workflow made it much easier to get our work online.'},
            {...image('Taylor Morgan','avatar-reviewer-3',''),badge:'Product lead',text:'We spent more time refining the content and less time moving it around.'},
        ];
        case 'brandStrip': return [
            ['Atelier Studio','atelier-studio'],['Lumina.io','lumina-io'],['Veridian Pay','veridian-pay'],
        ].map(([name,id]) => image(name,'horizontal-logo-' + id,name));
        case 'portfolioGrid': return [
            {...image('A quieter coast','hero-banner-architecture','Sunlit modern architecture'),
                badge:'Photography',text:'An early-morning location shoot for an outdoor campaign.',button:'View project',url:'project-details.html#coast'},
            {...image('Northline Studio','portfolio-brand-packaging','Coordinated boxes and printed packaging'),
                badge:'Brand identity',text:'A visual identity built for a growing design practice.',button:'View project',url:'project-details.html#northline'},
            {...image('The first cup','blog-cover-remote-workspace','A cup of coffee beside an open notebook'),
                badge:'Art direction',text:'An editorial series about the rituals that start our day.',button:'View project',url:'project-details.html#first-cup'},
        ];

        case 'imageGallery': return [image('Sunlit architecture','hero-banner-architecture','Sunlit modern architecture'),
            image('Sunlit studio','portfolio-studio-interior','Modern workshop with tall windows'),image('Coffee break','blog-cover-remote-workspace','A desk arranged for remote work')];
        case 'productGrid': return [{...image('Ceramic desk lamp','product-ceramic-desk-lamp','A sculptural ceramic desk lamp'),price:'$28',button:'View product',url:'product.html'}];
        case 'articleGrid': return [
            {...image('A walk away from the usual','hero-banner-architecture','Sunlit modern architecture'),text:'Ideas and notes from time spent outdoors.',button:'Read article',url:'blog-details.html'},
            {...image('How ideas take shape','blog-cover-design-swatches','A collection of color swatches'),text:'What we learned from a small design experiment.',button:'Read article',url:'blog-details.html#design-process'},
            {...image('A closer look at the studio','portfolio-studio-interior','A modern studio interior'),text:'A conversation about working with care.',button:'Read article',url:'blog-details.html#studio'},
        ];
        case 'videoGallery': return [{...studioVideo}];
        case 'mediaCard': return [{...image('A day in the workshop','service-team-workshop','A team workshop'),
            text:'Follow the team from the morning review to the first proof.',button:'Meet the team',url:'about.html'}];
        case 'bannerSlider': return [
            {...image('Find your next adventure','hero-banner-architecture','Sunlit modern architecture'),text:'Explore the collection.',button:'Explore',url:'#details'},
            {...image('A fresh perspective','hero-banner-gradient-mesh','Abstract pastel gradient'),text:'See what’s new.',button:'See more',url:'#details'},
        ];
    }
}

export function readMedia(items,type,validIcon = () => false) {
    if (!Array.isArray(items) || !items.length) return defaultMedia(type);
    return items.slice(0,type === 'mediaCard' ? 1 : 12).map(item => {
        const data = {};
        for (const key of ['src','alt','heading','text','button','url','poster','badge','price','features']) {
            data[key] = typeof item?.[key] === 'string' ? item[key].slice(0,2000) : '';
        }
        for (const key of ['headingIcon','buttonIcon']) if (validIcon(item?.[key])) data[key] = item[key];
        const imageStyle = readImageStyle(item?.imageStyle);
        if (imageStyle) data.imageStyle = imageStyle;
        const kind = type === 'videoGallery' ? 'video' : type === 'imageGallery' ? 'image'
            : ['image','video','text'].includes(item?.kind) ? item.kind : 'image';
        return {...data,kind};
    });
}

export function startSliders(doc) {
    for (const slider of doc.querySelectorAll('.mediaSlider')) {
        const track = slider.querySelector('.mediaTrack');
        const previous = slider.querySelector('[data-slide-prev]');
        const nextButton = slider.querySelector('[data-slide-next]');
        const status = slider.querySelector('[data-slide-status]');
        if (!track || !previous || !nextButton || !status || track.children.length < 2) continue;
        const slides = [...track.children];
        let index = 0;
        const scroll = direction => {
            const current = Math.round(Math.abs(track.scrollLeft) / track.clientWidth);
            const next = (current + direction + slides.length) % slides.length;
            // Keep the page still when a lazy image or video above the track finishes loading.
            track.scrollTo({left:slides[next].offsetLeft - slides[0].offsetLeft,
                behavior:doc.defaultView.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
        };
        previous.onclick = () => scroll(-1);
        nextButton.onclick = () => scroll(1);
        track.onscroll = () => {
            const next = Math.min(slides.length - 1, Math.round(Math.abs(track.scrollLeft) / track.clientWidth));
            if (next !== index) status.textContent = (next + 1) + ' / ' + slides.length;
            index = next;
        };
    }
}
