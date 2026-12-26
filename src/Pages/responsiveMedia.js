const imageType = {png:'image/png',jpg:'image/jpeg',jpeg:'image/jpeg',webp:'image/webp'};

function animated(bytes,extension) {
    if (extension === 'webp') {
        return String.fromCharCode(...bytes.subarray(12,16)) === 'VP8X' && (bytes[20] & 2) !== 0;
    }
    if (extension !== 'png') return false;
    const data = new DataView(bytes.buffer,bytes.byteOffset,bytes.byteLength);
    for (let offset = 8; offset + 12 <= bytes.length;) {
        const chunk = String.fromCharCode(...bytes.subarray(offset + 4,offset + 8));
        if (chunk === 'acTL') return true;
        if (chunk === 'IDAT' || chunk === 'IEND') return false;
        offset += data.getUint32(offset) + 12;
    }
    return false;
}

async function variants(bytes,extension,base) {
    if (bytes.length > 12 * 1024 * 1024 || animated(bytes,extension)) return null;
    let image;
    try {
        image = await createImageBitmap(new Blob([bytes],{type:imageType[extension]}));
    } catch {
        return null;
    }
    try {
        const {width,height} = image;
        if (width < 160 || height < 90 || width * height > 24_000_000) return null;
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d');
        if (!context) return null;
        async function encode(size,quality) {
            canvas.width = size;
            canvas.height = Math.max(1,Math.round(height * size / width));
            context.imageSmoothingQuality = 'high';
            context.drawImage(image,0,0,canvas.width,canvas.height);
            const blob = await new Promise(resolve => canvas.toBlob(resolve,'image/webp',quality));
            return blob?.type === 'image/webp' ? new Uint8Array(await blob.arrayBuffer()) : null;
        }
        const sizes = new Map();
        for (const size of [360,720,1080,1440]) {
            if (size >= width) break;
            const small = await encode(size,.82);
            if (small && small.length < bytes.length) sizes.set(size,small);
        }
        const blur = await encode(24,.45);
        return {width,height,sizes,blur,base};
    } finally {
        image.close();
    }
}

function sourceSizes(image,fullWidth) {
    const wide = fullWidth ? '100vw' : 'min(1180px, calc(100vw - clamp(32px, 7vw, 96px)))';
    const column = fullWidth ? '48vw' : '(min-width: 1280px) 560px, 46vw';
    const split = image.matches('.splitHero > img, .columns > img, .sampleOffer > img')
        && !image.closest('.section-cover,.section-stacked,.section-image-center');
    const size = split ? '(max-width: 700px) ' + wide + ', ' + column : wide;
    return (image.loading === 'lazy' ? 'auto, ' : '') + size;
}

export async function addResponsiveMedia(files) {
    const optimized = new Map();
    for (const [path,html] of files) {
        if (!path.endsWith('.html')) continue;
        const doc = new DOMParser().parseFromString(html,'text/html');
        let changed = false;
        for (const image of doc.querySelectorAll('img[src]:not([srcset]):not(picture img)')) {
            if (image.closest('.siteBrand,.siteFooter,.collection-brandStrip,.collection-testimonialGrid')) continue;
            const src = image.getAttribute('src').replace(/^\.\//,'');
            const extension = src.split('.').at(-1).toLowerCase();
            const bytes = files.get(src);
            if (!Object.hasOwn(imageType,extension) || !(bytes instanceof Uint8Array)) continue;
            if (!optimized.has(src)) {
                const media = await variants(bytes,extension,'img/responsive/' + (optimized.size + 1));
                optimized.set(src,media);
                if (media) {
                    for (const [width,data] of media.sizes) files.set(media.base + '-' + width + '.webp',data);
                    if (media.blur) files.set(media.base + '-blur.webp',media.blur);
                }
            }
            const media = optimized.get(src);
            if (!media) continue;
            if (media.sizes.size) {
                const candidates = [...media.sizes.keys()].map(width => media.base + '-' + width + '.webp ' + width + 'w');
                image.srcset = [...candidates,src + ' ' + media.width + 'w'].join(', ');
                image.sizes = sourceSizes(image,doc.documentElement.dataset.siteWidth === 'full');
            }
            if (!image.hasAttribute('width') && !image.hasAttribute('height')) {
                image.width = media.width;
                image.height = media.height;
            }
            if (media.blur) image.dataset.imagePlaceholder = media.base + '-blur.webp';
            changed = true;
        }
        if (changed) files.set(path,'<!doctype html>\n' + doc.documentElement.outerHTML);
    }
}
