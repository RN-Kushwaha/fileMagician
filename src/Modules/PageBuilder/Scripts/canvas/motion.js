export const effects = {
    fade:'Fade in',
    rise:'Slide up',
    drop:'Slide down',
    left:'Slide in from left',
    right:'Slide in from right',
    zoom:'Zoom in',
};
export const defaultMotion = {effect:'fade', trigger:'scroll', duration:550, delay:0, repeat:false};
export const defaultMotionStagger = 100;

export function readMotion(value) {
    if (typeof value?.effect !== 'string' || !Object.hasOwn(effects,value.effect)) return null;
    const limit = (number, fallback, min, max) =>
        typeof number === 'number' && Number.isFinite(number) ? Math.min(max,Math.max(min,Math.round(number))) : fallback;
    const trigger = value.trigger === 'load' ? 'load' : 'scroll';
    return {
        effect:value.effect, trigger,
        duration:limit(value.duration,defaultMotion.duration,100,2000),
        delay:limit(value.delay,defaultMotion.delay,0,1500),
        repeat:trigger === 'scroll' && value.repeat === true,
    };
}

export function blockMotion(block, siteMotion) {
    if (Object.hasOwn(block,'motion')) return readMotion(block.motion);
    return ['divider','spacer'].includes(block.type) ? null : readMotion(siteMotion);
}

export const motionStyles = `
@media (prefers-reduced-motion:no-preference) {
    [data-motion="rise"]{--motion-from:translateY(24px)}
    [data-motion="drop"]{--motion-from:translateY(-24px)}
    [data-motion="left"]{--motion-from:translateX(-24px)}
    [data-motion="right"]{--motion-from:translateX(24px)}
    [data-motion="zoom"]{--motion-from:scale(.94)}
    [data-revealing]:not(:focus-within){
        animation:fm-reveal var(--motion-duration) ease-out calc(var(--motion-delay) + var(--motion-stagger-delay,0ms)) backwards;
    }
    @keyframes fm-reveal {
        from{opacity:0;transform:var(--motion-from,none)}
        to{opacity:1;transform:none}
    }
}
`;

// Exported pages start with visible content. The observer only animates blocks as they enter.
export function startPageMotion(doc, previewBlocks, stagger = Number(doc.documentElement.dataset.motionStagger ?? 100)) {
    const view = doc.defaultView;
    const reduced = view.matchMedia('(prefers-reduced-motion: reduce)');
    const reveal = blocks => {
        if (reduced.matches) return;
        const visible = blocks.filter(block => !block.contains(doc.activeElement));
        const interval = Math.min(Math.max(0,stagger || 0),700 / Math.max(1,visible.length - 1));
        visible.forEach((block,index) => {
            block.style.setProperty('--motion-stagger-delay',Math.round(index * interval) + 'ms');
            block.dataset.revealing = '';
        });
    };
    if (previewBlocks) {
        reveal(previewBlocks);
        return;
    }
    const blocks = [...doc.querySelectorAll(':is(main,.siteLayoutRegion) > [data-motion-trigger]')];
    reveal(blocks.filter(block => block.dataset.motionTrigger === 'load'));
    if (!('IntersectionObserver' in view)) return;
    const scrollBlocks = blocks.filter(block => block.dataset.motionTrigger === 'scroll');
    const order = new Map(scrollBlocks.map((block,index) => [block,index]));
    const observer = new view.IntersectionObserver(entries => {
        const entering = [];
        for (const {target, isIntersecting} of entries) {
            if (isIntersecting) {
                entering.push(target);
                if (!target.hasAttribute('data-motion-repeat')) observer.unobserve(target);
            } else {
                target.removeAttribute('data-revealing');
            }
        }
        reveal(entering.sort((first,second) => order.get(first) - order.get(second)));
    }, {rootMargin:'0px 0px -8% 0px'});
    scrollBlocks.forEach(block => observer.observe(block));
}
