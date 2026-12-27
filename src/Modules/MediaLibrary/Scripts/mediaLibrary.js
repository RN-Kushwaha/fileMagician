// Page load uses the private catalog cache. Explicit refresh rescans each visible collection.
import { routeUrl } from '../../../Shared/Scripts/routes.js';

export let libraryItems, libraryNotice, builtInImages, sampleLogos, samplePhotos;
let byId, byPath;

export function setLibrary({items,notice}) {
    libraryNotice = notice;
    libraryItems = items.map(item => {
        const params = {source:item.source,scope:document.body.dataset.builderScope,v:item.revision};
        return {...item,alt:item.name,value:item.preset ? 'placeholder:' + item.id : item.path,
            src:routeUrl('builderMedia',{...params,file:item.file}),
            thumbnail:item.video ? '' : routeUrl('builderMedia',{...params,thumbnail:'1',file:item.file})};
    });
    builtInImages = libraryItems.filter(item => item.source === 'builtin' && !item.video);
    sampleLogos = builtInImages.filter(item => ['Brand marks','Brand wordmarks'].includes(item.category));
    samplePhotos = builtInImages.filter(item => !sampleLogos.includes(item));
    byId = new Map(libraryItems.map(item => [item.id,item]));
    byPath = new Map(libraryItems.map(item => [item.path,item]));
}
setLibrary(JSON.parse(document.body.dataset.mediaLibrary ?? '{"items":[],"notice":""}'));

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

export function libraryMedia(value) {
    if (!value || typeof value !== 'string') return;
    if (value.startsWith('placeholder:')) {
        const id = value.slice('placeholder:'.length);
        return byId.get(retiredImages.get(id) ?? id.replace(/^stitch-/,''));
    }
    const path = value.replace(/^\.\//,'');
    if (byPath.has(path)) return byPath.get(path);
    if (path.startsWith('img/stitch-')) return byPath.get('img/' + path.slice('img/stitch-'.length));
    const retired = /^img\/([a-z-]+)\.webp$/.exec(path);
    return retired ? byId.get(retiredImages.get(retired[1])) : undefined;
}

export function libraryImage(value) {
    const item = libraryMedia(value);
    return item?.video ? undefined : item;
}
