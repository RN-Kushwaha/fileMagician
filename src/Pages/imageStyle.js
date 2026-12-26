export const imageFits = {auto:'Original',cover:'Cover',contain:'Contain',fill:'Stretch'};
export const imagePositions = {center:'Center',top:'Top',bottom:'Bottom',left:'Left',right:'Right'};

export const defaultImageStyle = {
    background:false,fit:'auto',position:'center',height:null,padding:null,borderWidth:null,borderColor:'',radius:null,
    opacity:100,parallax:0,
};

export function readImageStyle(value) {
    if (!value || typeof value !== 'object') return null;
    const number = (key,max,min = 0) => Number.isInteger(value[key]) ? Math.max(min,Math.min(max,value[key])) : defaultImageStyle[key];
    return {
        background:value.background === true,
        fit:Object.hasOwn(imageFits,value.fit) ? value.fit : 'auto',
        position:Object.hasOwn(imagePositions,value.position) ? value.position : 'center',
        height:number('height',1200,40),padding:number('padding',100),borderWidth:number('borderWidth',32),
        borderColor:typeof value.borderColor === 'string' && /^#[0-9a-f]{6}$/i.test(value.borderColor) ? value.borderColor : '',
        radius:number('radius',160),opacity:number('opacity',100),parallax:number('parallax',100),
    };
}

export function imageVariables(style) {
    const properties = [
        ['fit',style.fit === 'auto' ? (style.background ? 'cover' : '') : style.fit],
        ['position',style.position],['opacity',style.opacity / 100],
        ['height',style.height === null ? '' : style.height + 'px'],
        ['padding',style.padding === null ? '' : style.padding + 'px'],
        ['radius',style.radius === null ? '' : style.radius + 'px'],
        ['border-width',style.borderWidth === null ? '' : style.borderWidth + 'px'],
        ['border-color',style.borderColor],
        ['parallax-inset',style.parallax && style.background ? style.parallax / 2 + 'px' : ''],
    ];
    return properties.filter(([,value]) => value !== '').map(([name,value]) => '--image-' + name + ':' + value).join(';');
}

// Serialized into the exported site runtime.
export function startImageParallax(doc) {
    const images = [...doc.querySelectorAll('[data-image-parallax]')];
    if (!images.length) return;
    const view = doc.defaultView;
    const reduceMotion = view.matchMedia('(prefers-reduced-motion: reduce)');
    let queued = false;
    function update() {
        queued = false;
        for (const image of images) {
            const {top,height,bottom} = image.parentElement.getBoundingClientRect();
            if (!reduceMotion.matches && (bottom < 0 || top > view.innerHeight)) continue;
            const progress = (view.innerHeight - 2 * top - height) / (view.innerHeight + height);
            const shift = reduceMotion.matches ? 0 : Math.max(-1,Math.min(1,progress)) * Number(image.dataset.imageParallax) / 2;
            image.style.setProperty('--image-parallax-offset',shift + 'px');
        }
    }
    function queue() {
        if (queued) return;
        queued = true;
        view.requestAnimationFrame(update);
    }
    view.addEventListener('scroll',queue,{passive:true});
    view.addEventListener('resize',queue);
    reduceMotion.addEventListener('change',queue);
    queue();
}
