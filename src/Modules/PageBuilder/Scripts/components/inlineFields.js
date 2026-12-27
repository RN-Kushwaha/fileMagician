import { iconTargets } from './elementIcons.js';

export function inlineField(block,key) {
    if (!block) return null;
    if (block.type === 'footer') {
        const match = /^footer-([0-7])-(title|\d{1,2})$/.exec(key);
        const group = match && block.groups?.[match[1]];
        if (group && match[2] === 'title') return {target:group,property:'title',limit:120};
        const link = group?.links[match?.[2]];
        if (link) return {target:link,property:'label',limit:120};
    }
    if (key === 'menu-action' && block.navigation?.action) return {target:block.navigation.action,property:'label',icon:'icon'};
    const ribbon = block.navigation?.ribbon;
    if (ribbon && key.startsWith('ribbon-')) {
        const property = key.slice(7);
        const limits = {message:240,email:120,phone:60};
        if (Object.hasOwn(limits,property)) return {target:ribbon,property,limit:limits[property]};
        const index = /^link-([0-3])$/.exec(property);
        const item = index && ribbon.links?.[Number(index[1])];
        if (item) return {target:item,property:'label',icon:'icon',limit:120};
    }
    const menuPath = /^menu-(\d)(?:-([0-7]))?(?:-([0-7]))?$/.exec(key);
    if (menuPath && block.navigation) {
        let item = block.navigation.items[Number(menuPath[1])];
        for (const part of menuPath.slice(2)) if (part !== undefined) item = item?.children?.[Number(part)];
        if (item) return {target:item,property:'label',icon:'icon'};
    }
    const mediaPath = /^media-(\d{1,2})-(heading|button)$/.exec(key);
    const item = mediaPath && block.items?.[Number(mediaPath[1])];
    if (item) return {target:item,property:mediaPath[2],icon:mediaPath[2] + 'Icon'};
    return Object.hasOwn(block,key) && typeof block[key] === 'string' ? {target:block,property:key} : null;
}

export function fieldIcon(block,key,field = inlineField(block,key)) {
    return field?.icon ? field.target[field.icon] : block.icons?.[key];
}

export function fieldAcceptsIcon(block,key,field = inlineField(block,key)) {
    return !!field && (field.icon || Object.hasOwn(iconTargets,key));
}

export function setFieldIcon(block,key,id) {
    if (key === 'standalone' && block.type === 'icon') {
        (block.icons ??= {})[key] = id;
        return true;
    }
    const field = inlineField(block,key);
    if (!fieldAcceptsIcon(block,key,field)) return false;
    if (field.icon) field.target[field.icon] = id;
    else (block.icons ??= {})[key] = id;
    return true;
}
