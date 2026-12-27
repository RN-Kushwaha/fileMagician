// Browse the current site's media without embedding server files into draft JSON.
import { byId, request } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';
import { readIcons, readPresets } from '../../../Images/Scripts/library/libraryStore.js';
import { readProjectImages } from '../projects/projectImages.js';
import { libraryItems, libraryNotice, setLibrary } from '../../../MediaLibrary/Scripts/mediaLibrary.js';
import { newBlock } from '../layouts/layout.js';
import { studioVideo } from './media.js';

export function mountMediaPicker({group,addButton,choose,refresh,projectImages}) {
    const list = byId('builderImageGroups');
    const search = byId('builderImageSearch');
    const source = byId('builderMediaSource');
    const type = byId('builderMediaType');
    const reload = byId('builderMediaRefresh');
    const status = byId('builderMediaStatus');
    const more = byId('builderMediaMore');
    const pageSize = 64;
    let count = pageSize;
    let editor = [];
    let replacing = false;
    let generation = 0;

    const clips = new IntersectionObserver(entries => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            const video = entry.target;
            video.src = video.dataset.src;
            clips.unobserve(video);
        }
    }, {root:byId('builderImages'),rootMargin:'120px'});

    function card(parent,item) {
        const thumbnail = document.createElement(item.video ? 'video' : 'img');
        thumbnail.className = 'builderCardPreview';
        thumbnail.draggable = false;
        thumbnail.setAttribute('aria-hidden','true');
        if (item.video) {
            thumbnail.preload = 'metadata';
            thumbnail.muted = true;
            thumbnail.playsInline = true;
            thumbnail.tabIndex = -1;
            thumbnail.dataset.src = item.src;
            clips.observe(thumbnail);
        } else {
            thumbnail.alt = '';
            thumbnail.loading = 'lazy';
            thumbnail.src = item.thumbnail || item.src;
        }
        const label = document.createElement('span');
        label.className = 'builderMediaName';
        label.textContent = (item.video ? '▶ ' : '') + item.name;
        const create = () => item.video
            ? {...newBlock('mediaCard'),items:[{...studioVideo,src:item.value,heading:item.name,
                poster:item.value === studioVideo.src ? studioVideo.poster : ''}]}
            : {...newBlock('image'),url:item.value,alt:item.alt};
        const assets = item.source === 'editor' ? {[item.value]:item.src} : undefined;
        const button = addButton(parent,item.name,create,[thumbnail,label],() => choose(item,create,assets),assets);
        button.title = (replacing ? 'Use ' : 'Add ') + item.name;
        button.setAttribute('aria-label',(replacing ? 'Use ' : 'Add ') + item.name.toLowerCase());
    }

    function render() {
        clips.disconnect();
        list.replaceChildren();
        const filter = search.value.trim().toLowerCase();
        const saved = Object.entries(projectImages()).map(([value,src]) => ({
            value,src,source:'project',category:'Saved images',name:value.split('/').pop(),alt:'',
        }));
        const groups = new Map();
        const matches = [...libraryItems,...editor,...saved].filter(item =>
            (!source.value || item.source === source.value)
            && (!type.value || type.value === (item.video ? 'video' : 'image'))
            && (item.name + ' ' + item.category).toLowerCase().includes(filter));
        for (const item of matches.slice(0,count)) {
            const title = ({shared:'Shared · ',project:'Project · '}[item.source] ?? '') + item.category;
            if (!groups.has(title)) groups.set(title,group(list,title,title));
            card(groups.get(title),item);
        }
        more.hidden = matches.length <= count;
        const result = matches.length ? 'Showing ' + Math.min(count,matches.length) + ' of ' + matches.length : 'No matching media.';
        status.textContent = [result,libraryNotice].filter(Boolean).join(' · ');
    }

    function filter() {
        count = pageSize;
        render();
    }
    search.oninput = type.onchange = source.onchange = filter;
    more.onclick = () => {
        const previous = count;
        count += pageSize;
        render();
        list.querySelectorAll('button')[previous]?.focus();
    };
    reload.onclick = async () => {
        reload.disabled = true;
        status.textContent = 'Refreshing media…';
        try {
            setLibrary(await request(routeUrl('builderMedia',{scope:document.body.dataset.builderScope}), {refresh:'1'}));
            refresh();
            filter();
        } catch (error) {
            status.textContent = error.message;
        } finally {
            reload.disabled = false;
        }
    };

    return async target => {
        replacing = !!target;
        type.disabled = replacing;
        type.value = replacing ? 'image' : '';
        filter();
        const current = ++generation;
        const results = await Promise.allSettled([readIcons(),readPresets()]);
        if (current !== generation) return;
        editor = results.flatMap((result,index) => result.status === 'fulfilled' && Array.isArray(result.value)
            ? result.value.flatMap(item => {
                const value = 'img/library-' + item?.id + '.png';
                if (typeof item?.name !== 'string' || !readProjectImages({[value]:item.data})[value]) return [];
                return [{value,name:item.name,alt:item.name,src:item.data,source:'editor',
                    category:['Image Editor icons','Image Editor presets'][index]}];
            }) : []);
        render();
    };
}
