import { ArrowDown, ArrowUp, BookmarkPlus, Copy, createElement, GripVertical, Trash2 } from 'lucide';

const headerControl = '.siteSearch,[data-site-theme-switch]';

export function bindControlPlacement(main, moveControl) {
    const doc = main.ownerDocument;
    const view = doc.defaultView;
    const topbar = main.querySelector('.siteRibbonContent,.section-topbar .sampleCta > div');
    for (const control of doc.querySelectorAll(headerControl)) {
        const search = control.classList.contains('siteSearch');
        const trigger = search ? control.querySelector('[data-search-toggle],button[type=submit]')
            : control.querySelector('[data-theme-trigger]') ?? control;
        const header = search ? control.closest('.siteHeader') : main.querySelector('.siteHeader') ?? topbar;
        const nav = header?.querySelector('.siteNavigation');
        const index = [...main.children].indexOf(control.closest('main > section'));
        if (!trigger || search && !nav) continue;
        trigger.dataset.controlGrip = '';
        trigger.title = 'Drag to move ' + (search ? 'search' : 'theme switcher');
        let origin, layer, pointer, frame, releaseClick = false;

        function slots() {
            const targets = [];
            function add(host, before, position, slot, box, vertical = false, atEnd = false) {
                const x = vertical ? box.left + box.width / 2 : (atEnd ? box.right : box.left);
                const y = vertical ? (atEnd ? box.bottom : box.top) : box.top + box.height / 2;
                if (y < 0 || y > view.innerHeight || !box.width || !box.height) return;
                targets.push({host,before,position,slot,x,y,vertical,length:Math.min(44,vertical ? box.width : box.height)});
            }
            if (header) {
                const children = [...header.children].filter(node => node !== control && node.getClientRects().length);
                const first = children[0], last = children.at(-1);
                if (first) add(header,first,'header-start',null,first.getBoundingClientRect());
                if (last) {
                    const box = last.getBoundingClientRect();
                    const boundary = last === nav
                        ? {left:box.right - 28,right:box.right,width:28,top:box.top,bottom:box.top, height:1} : box;
                    add(header,null,search ? 'header-end' : 'header',null,boundary,last === nav,true);
                }
                // The peer can share either header edge without creating another header column.
                const peer = children.find(node => node.matches(headerControl));
                if (peer && header !== topbar) {
                    const atStart = children.indexOf(peer) < children.indexOf(header.querySelector('.siteBrand'));
                    const position = atStart ? 'header-start' : search ? 'header-end' : 'header';
                    const box = peer.getBoundingClientRect();
                    if (!atStart) add(header,peer,position,null,box);
                    else add(header,peer.nextElementSibling,position,null,box,false,true);
                }
            }
            if (nav?.getClientRects().length) {
                const children = [...nav.children].filter(node => node !== control && node.getClientRects().length);
                const count = children.filter(node => !node.matches(headerControl)).length;
                const vertical = view.getComputedStyle(nav).flexDirection === 'column';
                let slot = 0;
                for (const item of children) {
                    const position = slot === 0 ? 'menu-start' : slot === count ? (search ? 'menu-end' : 'menu') : 'menu-custom';
                    add(nav,item,position,slot,item.getBoundingClientRect(),vertical);
                    if (!item.matches(headerControl)) slot++;
                }
                add(nav,null,slot === 0 ? 'menu-start' : search ? 'menu-end' : 'menu',slot,
                    (children.at(-1) ?? nav).getBoundingClientRect(),vertical,true);
            }
            if (!search) {
                if (topbar?.getClientRects().length && !topbar.closest('[data-collapsed]')) {
                    add(topbar,null,'topbar',null,topbar.getBoundingClientRect(),false,true);
                }
                targets.push({host:doc.body,before:null,position:'below',slot:null,
                    x:view.innerWidth / 2,y:view.innerHeight - 10,vertical:true,length:96});
            }
            return targets;
        }
        function clear() {
            view.cancelAnimationFrame(frame);
            layer?.remove();
            layer = origin = undefined;
            delete doc.documentElement.dataset.placingControl;
        }
        function nearestSlot(targets,{clientX:x,clientY:y}) {
            let active;
            let nearest = Infinity;
            for (const target of targets) {
                const distance = (target.x - x) ** 2 + (target.y - y) ** 2;
                const area = target.host === doc.body ? null : target.host.getBoundingClientRect();
                const inside = area && x >= area.left && x <= area.right && y >= area.top && y <= area.bottom;
                if (!inside && distance > 48 ** 2) continue;
                if (distance >= nearest) continue;
                nearest = distance;
                active = target;
            }
            return active;
        }
        function draw() {
            const y = pointer.clientY;
            if (y >= 0 && y < 28) view.scrollBy(0,-10);
            else if (y > view.innerHeight - 28 && y < view.innerHeight) view.scrollBy(0,10);
            const targets = slots();
            const active = nearestSlot(targets,pointer);
            while (layer.children.length < targets.length) layer.append(doc.createElement('span'));
            while (layer.children.length > targets.length) layer.lastElementChild.remove();
            targets.forEach((target,i) => {
                const mark = layer.children[i];
                mark.dataset.controlSlot = target.position;
                mark.toggleAttribute('data-drop-active',target === active);
                Object.assign(mark.style,{left:target.x + 'px',top:target.y + 'px',
                    width:(target.vertical ? target.length : 3) + 'px',height:(target.vertical ? 3 : target.length) + 'px'});
            });
            frame = view.requestAnimationFrame(draw);
        }
        trigger.addEventListener('pointerdown',event => {
            if (!event.isPrimary || event.button !== 0) return;
            event.preventDefault();
            trigger.focus({preventScroll:true});
            releaseClick = false;
            origin = event;
            trigger.setPointerCapture(event.pointerId);
        });
        trigger.addEventListener('dragstart',event => event.preventDefault());
        trigger.addEventListener('pointermove',event => {
            if (origin?.pointerId !== event.pointerId) return;
            pointer = event;
            if (layer || Math.hypot(event.clientX - origin.clientX,event.clientY - origin.clientY) < 5) return;
            doc.documentElement.dataset.placingControl = '';
            layer = doc.createElement('div');
            layer.dataset.controlMarkers = '';
            layer.setAttribute('aria-hidden','true');
            doc.body.append(layer);
            draw();
        });
        trigger.addEventListener('pointerup',event => {
            if (origin?.pointerId !== event.pointerId) return;
            const target = layer && nearestSlot(slots(),event);
            releaseClick = !!layer;
            clear();
            if (releaseClick) view.setTimeout(() => { releaseClick = false; },0);
            if (!target) return;
            const {host,before,position,slot} = target;
            const peer = [...host.children].find(item => item !== control && item.matches(headerControl));
            const beforePeer = peer && before && (before === peer || before.compareDocumentPosition(peer) & 4);
            const themeFirst = peer ? search !== Boolean(beforePeer) : null;
            const commit = moveControl(search,index,position,slot,themeFirst);
            if (!commit) return;
            if (search) {
                for (const name of [...control.classList]) if (name.startsWith('search-')) control.classList.remove(name);
                control.classList.add('search-' + position);
            }
            host.insertBefore(control,before === control ? control.nextElementSibling : before);
            trigger.focus({preventScroll:true});
        });
        trigger.addEventListener('lostpointercapture',clear);
        doc.addEventListener('keydown',event => {
            if (event.key !== 'Escape' || !layer) return;
            event.preventDefault();
            trigger.releasePointerCapture(origin.pointerId);
            clear();
        },true);
        trigger.addEventListener('click',event => {
            if (!releaseClick) return;
            event.preventDefault();
            event.stopImmediatePropagation();
        },true);
    }
}

export function bindCanvas(body, {select, move, duplicate, save, remove, canDuplicate, dragMove, dragDrop, cancelDrag, edit, editIcon, bindField, bindGrip}) {
    const sections = [...body.children];
    for (const [index, section] of sections.entries()) {
        const controls = body.ownerDocument.createElement('div');
        controls.dataset.blockControls = '';
        controls.setAttribute('role','group');
        controls.setAttribute('aria-label','Block actions');
        const control = (label,icon) => {
            const button = body.ownerDocument.createElement('button');
            button.type = 'button';
            button.title = label;
            button.setAttribute('aria-label', label);
            button.append(createElement(icon, {'aria-hidden':'true'}));
            controls.append(button);
            return button;
        };
        for (const [label, icon, direction] of [
            ['Drag block', GripVertical, 0], ['Move block up', ArrowUp, -1], ['Move block down', ArrowDown, 1],
        ]) {
            const button = control(label,icon);
            if (direction) {
                button.disabled = !sections[index + direction];
                button.onclick = () => move(index, index + direction, label);
            } else {
                button.dataset.blockGrip = '';
                if (bindGrip) {
                    bindGrip(button, index);
                    continue;
                }
                let start;
                button.onpointerdown = event => {
                    if (!event.isPrimary || event.button !== 0) return;
                    event.preventDefault();
                    start = event;
                    button.setPointerCapture(event.pointerId);
                };
                button.onpointermove = event => {
                    if (!start || start.pointerId !== event.pointerId) return;
                    if (Math.hypot(event.clientX - start.clientX,event.clientY - start.clientY) >= 5) {
                        dragMove(event,index);
                    }
                };
                button.onpointerup = event => {
                    if (start?.pointerId !== event.pointerId) return;
                    start = undefined;
                    dragDrop(event);
                };
                button.onlostpointercapture = () => {
                    start = undefined;
                    cancelDrag();
                };
            }
        }
        const copy = control('Duplicate block',Copy);
        copy.disabled = !canDuplicate;
        copy.onclick = () => duplicate(index);
        if (save) {
            const bookmark = control('Save as component',BookmarkPlus);
            bookmark.onclick = () => save(index,bookmark);
        }
        const trash = control('Delete block',Trash2);
        trash.dataset.blockDelete = '';
        trash.onclick = () => remove(index,trash);
        section.append(controls);

        section.onclick = event => {
            if (event.target.closest('[data-field]')) event.preventDefault();
            if (!event.target.closest('[data-block-controls]')) select(index);
        };

        for (const icon of section.querySelectorAll('[data-edit-icon]')) {
            const activate = event => {
                event.preventDefault();
                event.stopPropagation();
                editIcon(index,icon.dataset.editIcon);
            };
            icon.onclick = activate;
            icon.ondblclick = event => event.stopPropagation();
            icon.onkeydown = event => {
                if (!event.isComposing && ['Enter',' '].includes(event.key)) activate(event);
            };
        }

        for (const field of section.querySelectorAll('[data-field]')) {
            if (bindField) {
                bindField(field, index);
                continue;
            }
            const begin = (selectText = false) => {
                if (field.isContentEditable) return;
                select(index);
                const change = edit(index, field.dataset.field,field);
                if (!change) return;
                const icon = field.hasAttribute('data-icon-offset') ? field.querySelector('[data-fm-icon]') : null;
                icon?.remove();
                const multiline = field.hasAttribute('data-multiline');
                field.contentEditable = 'plaintext-only';
                field.focus();
                if (selectText) {
                    const selection = body.ownerDocument.getSelection();
                    selection.selectAllChildren(field);
                }
                field.oninput = () => {
                    const value = change(field.innerText, multiline);
                    if (field.innerText !== value) {
                        field.textContent = value;
                        body.ownerDocument.getSelection().collapse(field,field.childNodes.length);
                    }
                };
                field.onblur = () => {
                    field.removeAttribute('contenteditable');
                    if (icon) {
                        const letters = Array.from(field.textContent);
                        const offset = Number(field.dataset.iconOffset);
                        field.replaceChildren(letters.slice(0,offset).join(''),icon,letters.slice(offset).join(''));
                    }
                    field.oninput = null;
                    field.onblur = null;
                };
            };
            field.ondblclick = () => begin();
            field.ondragstart = event => event.preventDefault();
            field.onkeydown = event => {
                if (event.isComposing) return;
                if (event.key === 'Enter' && !field.isContentEditable) {
                    event.preventDefault();
                    event.stopPropagation();
                    begin(true);
                } else if (field.isContentEditable && (event.key === 'Escape'
                    || (event.key === 'Enter' && (!field.hasAttribute('data-multiline') || event.ctrlKey || event.metaKey)))) {
                    event.preventDefault();
                    event.stopPropagation();
                    field.blur();
                }
            };
        }
    }
    body.addEventListener('submit',event => event.preventDefault());
}
