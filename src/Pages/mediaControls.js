import { confirmRemoval } from '../Shared/js/panels.js';
import { defaultMedia } from './media.js';
import { builtInImages, sampleVideo } from './placeholderImages.js';
import { addImageStyleControls } from './imageStyleControls.js';

export function addMediaControls(parent,block,remember,changed) {
    const list = document.createElement('div');
    list.className = 'builderMediaSettings';
    parent.append(list);

    function field(container, name, control) {
        const label = document.createElement('label');
        label.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = name;
        label.append(caption,control);
        container.append(label);
        return control;
    }

    if (block.type === 'accordion') {
        const first = field(parent,'Expand the first answer on load',document.createElement('input'));
        first.type = 'checkbox';
        first.checked = !!block.openFirst;
        first.onchange = () => { remember(); block.openFirst = first.checked; changed(); };
    }
    if (block.type === 'timeline') {
        const marker = field(parent,'Timeline markers',document.createElement('select'));
        marker.append(new Option('Numbered steps','number'),new Option('Milestone dots','dot'));
        marker.value = block.marker ?? 'number';
        marker.onchange = () => { remember(); block.marker = marker.value; changed(); };
    }

    function render(openIndex = 0) {
        list.replaceChildren();
        for (const [index,item] of block.items.entries()) {
            const detail = document.createElement('details');
            detail.className = 'builderSettingsGroup';
            detail.open = index === openIndex;
            const summary = document.createElement('summary');
            summary.dataset.mediaLabel = String(index);
            const name = block.type === 'bannerSlider' ? 'Slide' : 'Item';
            summary.textContent = name + ' ' + (index + 1) + (item.heading ? ' · ' + item.heading : '');
            detail.append(summary);
            if (!['imageGallery','videoGallery'].includes(block.type)) {
                const kind = field(detail,'Media type',document.createElement('select'));
                kind.append(new Option('Image','image'),new Option('Video','video'),new Option('Text only','text'));
                kind.value = item.kind;
                kind.onchange = () => {
                    remember();
                    item.kind = kind.value;
                    item.src = '';
                    item.poster = kind.value === 'video' ? 'placeholder:blog-cover-abstract-3d' : '';
                    render(index);
                    changed();
                    list.querySelectorAll('details')[index].querySelector('select').focus();
                };
            }
            const inputs = [
                ...(item.kind === 'image' ? [['src','Image path or HTTPS URL'],['alt','Alternative text']] : []),
                ...(item.kind === 'video' ? [['src','Video file path or HTTPS URL'],['poster','Poster path or HTTPS URL']] : []),
                ['heading','Heading'],['text','Text'],
                ...(['timeline','featureGrid','pricingGrid','testimonialGrid','portfolioGrid','productGrid'].includes(block.type) ? [['badge','Badge or caption']] : []),
                ...(['pricingGrid','productGrid'].includes(block.type) ? [['price','Price']] : []),
                ...(block.type === 'pricingGrid' ? [['features','Included features (one per line)']] : []),
                ['button','Button label'],['url','Button link'],
            ];
            for (const [key,label] of inputs) {
                const input = field(detail,label,document.createElement(['text','features'].includes(key) ? 'textarea' : 'input'));
                input.value = item[key] ?? '';
                if (key === 'heading' || key === 'button') input.dataset.property = 'media-' + index + '-' + key;
                input.maxLength = 2000;
                input.onfocus = remember;
                input.oninput = () => {
                    item[key] = input.value;
                    if (key === 'heading') summary.textContent = name + ' ' + (index + 1) + (item.heading ? ' · ' + item.heading : '');
                    changed();
                };
                if (item.kind === 'video' && key === 'src') {
                    const sample = document.createElement('button');
                    sample.type = 'button';
                    sample.textContent = 'Use sample studio reel';
                    sample.onclick = () => {
                        remember();
                        item.src = 'placeholder:' + sampleVideo.id;
                        item.poster = sampleVideo.poster;
                        render(index);
                        changed();
                    };
                    detail.append(sample);
                }
                if ((item.kind === 'image' && key === 'src') || key === 'poster') {
                    const picker = field(detail,'Library image',document.createElement('select'));
                    picker.append(new Option('Choose a library image',''),...builtInImages.map(picture => new Option(picture.name,picture.id)));
                    picker.value = item[key].startsWith('placeholder:') ? item[key].slice(12) : '';
                    picker.onchange = () => {
                        const picture = builtInImages.find(option => option.id === picker.value);
                        if (!picture) return;
                        remember();
                        input.value = item[key] = 'placeholder:' + picture.id;
                        if (key === 'src') {
                            item.alt = picture.alt;
                            render(index);
                        }
                        changed();
                    };
                }
            }
            if (item.kind === 'image') addImageStyleControls(detail,item,remember,changed,false);
            if (block.type !== 'mediaCard') {
                const actions = document.createElement('div');
                actions.className = 'compactToolbar';
                for (const [label,offset] of [['Move up',-1],['Move down',1],['Duplicate',0]]) {
                    const action = document.createElement('button');
                    action.type = 'button';
                    action.textContent = label;
                    const destination = offset ? index + offset : index + 1;
                    action.disabled = offset ? destination < 0 || destination >= block.items.length : block.items.length >= 12;
                    action.onclick = () => {
                        remember();
                        if (offset) block.items.splice(index,1);
                        block.items.splice(destination,0,offset ? item : structuredClone(item));
                        render(destination);
                        changed();
                        list.querySelectorAll('summary')[destination].focus();
                    };
                    actions.append(action);
                }
                detail.append(actions);
            }
            if (block.items.length > 1) {
                const remove = document.createElement('button');
                remove.type = 'button';
                remove.textContent = 'Remove ' + name.toLowerCase();
                remove.onclick = async () => {
                    if (!await confirmRemoval('Delete ' + name.toLowerCase(), remove)) return;
                    const position = block.items.indexOf(item);
                    if (!list.isConnected || position === -1 || block.items.length < 2) return;
                    remember();
                    block.items.splice(position,1);
                    const next = Math.min(position,block.items.length - 1);
                    render(next);
                    changed();
                    list.querySelectorAll('summary')[next].focus();
                };
                detail.append(remove);
            }
            list.append(detail);
        }
        if (block.type !== 'mediaCard' && block.items.length < 12) {
            const add = document.createElement('button');
            add.type = 'button';
            add.textContent = block.type === 'bannerSlider' ? 'Add slide' : 'Add item';
            add.onclick = () => {
                remember();
                const index = block.items.length;
                block.items.push(defaultMedia(block.type)[0]);
                render(index);
                changed();
                list.querySelectorAll('summary')[index].focus();
            };
            list.append(add);
        }
    }
    render();
}
