import { shapes } from '../../../Images/Scripts/library/catalog.js';
import { iconCollections } from '../../../Images/Scripts/library/iconCollections.js';
import { shapeCollections } from '../../../Images/Scripts/library/shapeCollections.js';
import { ArrowDown, ArrowDownRight, ArrowRight, ArrowUp, ArrowUpRight, BadgeCheck, BookOpen, Calendar, Check, ChevronDown, ChevronRight, Circle, Clock3,
    createElement, Download, ExternalLink, Gift, Globe, Heart, Image, Info, Mail, MapPin, Menu, MessageCircle, Monitor, Moon, Phone,
    Play, Plus, Search, ShieldCheck, ShoppingBag, Sparkles, Square, Star, Sun, Triangle, UserRound, X, Zap } from 'lucide';

const commonIcons = {
    ArrowRight, ArrowDown, ArrowDownRight, ArrowUp, ArrowUpRight, ChevronRight, ChevronDown, Check, Plus, Play, Download, ExternalLink, Search,
    Mail, Phone, MapPin, MessageCircle, Calendar, Clock3, Globe, UserRound, ShoppingBag, Gift, BookOpen, Image, Info, Menu, Monitor,
    Heart, Star, Sparkles, Zap, BadgeCheck, ShieldCheck, Sun, Moon, Circle, Square, Triangle, X,
};
const catalogIcons = [
    ...Object.entries(commonIcons).map(([key,icon]) => ({key,icon,category:'Common'})),
    ...iconCollections,
    ...[...shapes,...shapeCollections].map(item => ({
        ...item,key:item.name.replace(/[^A-Za-z0-9]/g,''),category:item.category === 'Icons' ? 'General' : item.category,
    })),
];
export const elementIconCatalog = [...new Map(catalogIcons.slice().reverse().map(item => [item.key,item])).values()].reverse();
export const elementIcons = Object.fromEntries(elementIconCatalog.map(({key,icon}) => [key,icon]));
export const iconTargets = {heading:'Heading or title', secondHeading:'Second heading', button:'Button or first link',
    secondButton:'Second link', thirdButton:'Third link', standalone:'Standalone icon'};
export const iconLabel = id => id.replace(/[a-z](?=[A-Z])/g,'$& ');
export const validIcon = id => typeof id === 'string' && Object.hasOwn(elementIcons,id);
export const iconPositions = {before:'Before text',after:'After text',inside:'Inside text'};
export const iconAnimations = {none:'None',nudge:'Nudge right',lift:'Lift',scale:'Grow',tilt:'Tilt',spin:'Spin'};

export function readIconLayout(value) {
    return {
        position:Object.hasOwn(iconPositions,value?.position) ? value.position : 'before',
        animation:Object.hasOwn(iconAnimations,value?.animation) ? value.animation : 'none',
        offset:Number.isInteger(value?.offset) ? Math.max(0,Math.min(4000,value.offset)) : null,
    };
}

export function iconNode(id) {
    return createElement(elementIcons[id],{'aria-hidden':'true','focusable':'false'});
}

export function iconMarkup(id, options, editField) {
    if (!validIcon(id)) return '';
    const {position,animation} = readIconLayout(options);
    return '<span class="builderElementIcon" data-fm-icon="' + id + '"'
        + (editField ? ' data-edit-icon="' + editField + '" role="button" tabindex="0" aria-label="Edit '
            + iconLabel(id) + ' icon" title="Edit icon"' : '')
        + (position === 'before' ? '' : ' data-icon-position="' + position + '"')
        + (animation === 'none' ? '' : ' data-icon-animation="' + animation + '"') + '>' + iconNode(id).outerHTML + '</span>';
}
