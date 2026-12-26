import { assetUrl } from '../Shared/js/routes.js';
import { imageAssets } from './imageAssets.js';

export const builtInImages = imageAssets.map(([id,format,name,category,width,height]) => {
    const path = 'img/' + id + '.' + format;
    return {id,name,alt:name,path,src:assetUrl(path),category,width,height};
});

export const sampleLogos = builtInImages.filter(item => ['Brand marks','Brand wordmarks'].includes(item.category));
export const samplePhotos = builtInImages.filter(item => !sampleLogos.includes(item));

const imagesById = new Map(builtInImages.map(item => [item.id,item]));
const imagesByPath = new Map(builtInImages.map(item => [item.path,item]));
const retiredImages = new Map([
    ['neutral','empty-state-folder'],
    ['mountain','404-lost-compass'],
    ['product','product-ceramic-desk-lamp'],
    ['portrait','people-designer-portrait'],
    ['abstract','blog-cover-abstract-3d'],
    ['logo-beacon','site-logo-geometric-mark'],
    ['logo-current','site-logo-orbit-mark'],
    ['logo-mosaic','brand-logo-monogram'],
    ['logo-orbit','site-logo-orbit-mark'],
    ['logo-sprout','site-logo-eco-leaf'],
    ['logo-summit','brand-logo-isometric-cube'],
    ['photo-studio','portfolio-studio-interior'],
    ['photo-coast','hero-banner-architecture'],
    ['photo-interior','hero-banner-gradient-mesh'],
    ['photo-team','service-design-collaboration'],
    ['photo-skincare','product-skincare-serum'],
    ['photo-coffee','blog-cover-remote-workspace'],
    ['photo-profile-terracotta','people-designer-portrait'],
    ['photo-profile-navy','people-engineer-portrait'],
    ['photo-profile-olive','people-strategist-portrait'],
]);

export function libraryImage(value) {
    if (value.startsWith('placeholder:')) {
        const id = value.slice('placeholder:'.length);
        return imagesById.get(retiredImages.get(id) ?? id.replace(/^stitch-/,''));
    }
    const path = value.replace(/^\.\//,'');
    if (imagesByPath.has(path)) return imagesByPath.get(path);
    if (path.startsWith('img/stitch-')) return imagesByPath.get('img/' + path.slice('img/stitch-'.length));
    const retired = /^img\/([a-z-]+)\.webp$/.exec(path);
    return retired ? imagesById.get(retiredImages.get(retired[1])) : undefined;
}

export const sampleVideo = {id:'studio-reel',name:'Studio reel',path:'video/studio-reel.webm',
    src:assetUrl('video/studio-reel.webm'),poster:'placeholder:portfolio-studio-interior'};
