const imagePath = /^img\/(?:library-[0-9]+(?:-[0-9]+){3}|brand\/[a-z0-9-]{1,40}-[a-f0-9]{16})\.png$/;
const pngData = /^data:image\/png;base64,iVBORw0KGgo[A-Za-z0-9+/]+={0,2}$/;
const maxImagesSize = 2 * 1024 * 1024;

export async function logoFile(file) {
    if (!['image/png','image/jpeg','image/webp','image/gif'].includes(file.type) || file.size > 8 * 1024 * 1024) {
        throw new Error('Choose a PNG, JPEG, WebP, or GIF under 8 MB.');
    }
    const url = URL.createObjectURL(file);
    try {
        const image = new Image();
        image.src = url;
        await image.decode();
        const canvas = document.createElement('canvas');
        const scale = Math.min(1,768 / Math.max(image.width,image.height));
        canvas.width = Math.max(1,Math.round(image.width * scale));
        canvas.height = Math.max(1,Math.round(image.height * scale));
        canvas.getContext('2d').drawImage(image,0,0,canvas.width,canvas.height);
        const data = canvas.toDataURL('image/png');
        if (data.length > maxImagesSize) throw new Error('This logo exceeds the project image limit.');
        const name = file.name.replace(/\.[^.]*$/,'').toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'').slice(0,40) || 'logo';
        const id = [...crypto.getRandomValues(new Uint8Array(8))].map(byte => byte.toString(16).padStart(2,'0')).join('');
        return {path:'img/brand/' + name + '-' + id + '.png',data};
    } catch (error) {
        if (error instanceof DOMException) throw new Error('This image could not be opened.');
        throw error;
    } finally { URL.revokeObjectURL(url); }
}

export function readProjectImages(value) {
    const images = {};
    let size = 0;
    for (const [path,data] of Object.entries(value ?? {})) {
        if (!imagePath.test(path) || typeof data !== 'string' || data.length > maxImagesSize || !pngData.test(data)) continue;
        if (size + data.length > maxImagesSize) continue;
        images[path] = data;
        size += data.length;
    }
    return images;
}

export function imagesForBlock(block,images) {
    const used = new Set();
    function collect(value) {
        if (typeof value === 'string' && imagePath.test(value)) used.add(value);
        else if (value && typeof value === 'object') Object.values(value).forEach(collect);
    }
    collect(block);
    return Object.fromEntries([...used].filter(path => Object.hasOwn(images ?? {},path)).map(path => [path,images[path]]));
}
