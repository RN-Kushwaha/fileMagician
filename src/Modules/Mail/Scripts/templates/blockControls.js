import { iconButton } from '../../../../Shared/Scripts/iconButton.js';

export function menuOption(menu, label, icon, run, text = label) {
    const button = iconButton(label,icon,() => {
        menu.hidePopover();
        run();
    });
    button.removeAttribute('class');
    button.append(text);
    menu.append(button);
    return button;
}

// Keep the menu in the top layer so a scrolling inspector cannot clip it.
export function blockMenu(menu, inspector) {
    let anchor;
    function position() {
        const rect = anchor.getBoundingClientRect();
        const bounds = inspector.getBoundingClientRect();
        if (rect.bottom <= Math.max(0,bounds.top) || rect.top >= Math.min(innerHeight,bounds.bottom)) return close();
        const below = innerHeight - rect.bottom - 12;
        const above = rect.top - 12;
        const flip = menu.scrollHeight > below && above > below;
        menu.style.maxHeight = Math.max(0,flip ? above : below) + 'px';
        menu.style.top = (flip ? rect.top - menu.offsetHeight - 4 : rect.bottom + 4) + 'px';
        menu.style.left = Math.max(8,Math.min(rect.right - menu.offsetWidth, innerWidth - menu.offsetWidth - 8)) + 'px';
    }
    function close() {
        if (menu.matches(':popover-open')) menu.hidePopover();
    }
    menu.onbeforetoggle = event => {
        const open = event.newState === 'open';
        anchor.setAttribute('aria-expanded',String(open));
        if (open) {
            window.addEventListener('resize',close);
            document.addEventListener('scroll',position,true);
        } else {
            window.removeEventListener('resize',close);
            document.removeEventListener('scroll',position,true);
        }
    };
    menu.onkeydown = event => {
        if (!['ArrowDown','ArrowUp','Home','End'].includes(event.key)) return;
        event.preventDefault();
        const buttons = [...menu.querySelectorAll('button:enabled')];
        const index = buttons.indexOf(document.activeElement);
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1
            : (index + (event.key === 'ArrowUp' ? -1 : 1) + buttons.length) % buttons.length;
        buttons[next]?.focus();
    };
    return (button, prepare) => {
        button.popoverTargetElement = menu;
        button.setAttribute('aria-controls',menu.id);
        button.setAttribute('aria-expanded','false');
        button.onclick = event => {
            event.preventDefault();
            if (menu.matches(':popover-open')) {
                close();
                if (anchor === button) return;
            }
            anchor = button;
            prepare?.();
            button.focus({preventScroll:true});
            menu.showPopover({source:button});
            position();
            menu.scrollTop = 0;
            menu.querySelector('button:enabled')?.focus({preventScroll:true});
        };
    };
}

// Measure once before any cards move. The possible landing positions stay fixed
// in list coordinates while the inspector scrolls and neighboring cards slide.
function liftBlock(list, from) {
    const cards = [...list.children];
    const rects = cards.map(card => card.getBoundingClientRect());
    const source = cards[from];
    const origin = rects[from];
    const spacing = rects[1].top - rects[0].bottom;
    const height = origin.height + spacing;
    const offsets = rects.map((rect,i) => i < from ? rect.top - origin.top : rect.bottom - origin.bottom);
    const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const top = origin.top - list.getBoundingClientRect().top;
    let slot;
    const landing = 'linear-gradient(var(--accent) 2px, color-mix(in srgb,var(--accent) 14%,transparent) 2px calc(100% - 2px), var(--accent) 0)';
    Object.assign(source.style,{
        position:'relative', zIndex:'1', background:'var(--wash)',
        boxShadow:'0 0 0 2px var(--accent), 0 10px 24px #0004',
    });
    if (!reduced) {
        for (const card of cards) if (card !== source) card.style.transition = 'translate 150ms ease-out';
    }

    function preview(y) {
        const delta = Math.max(offsets[0],Math.min(offsets.at(-1),y));
        source.style.translate = '0 ' + delta + 'px';
        const next = offsets.findIndex((offset,i) => i === offsets.length - 1 || delta < (offset + offsets[i+1]) / 2);
        if (next !== slot) {
            slot = next;
            list.style.background = landing + ' 0 ' + (top + offsets[slot]) + 'px / 100% ' + origin.height + 'px no-repeat';
            cards.forEach((card,i) => {
                if (i === from) return;
                const shift = i >= slot && i < from ? height : i <= slot && i > from ? -height : 0;
                card.style.translate = '0 ' + shift + 'px';
            });
        }
        return slot;
    }

    function finish(commit) {
        const before = reduced || !list.isConnected ? [] : cards.map(card => card.getBoundingClientRect().top);
        list.style.background = '';
        for (const card of cards) {
            card.style.transition = '';
            card.style.translate = '';
        }
        Object.assign(source.style,{position:'',zIndex:'',background:'',boxShadow:''});
        commit?.();
        // Settle into place from the last painted positions, including on Escape.
        const deltas = before.map((y,i) => y - cards[i].getBoundingClientRect().top);
        deltas.forEach((delta,i) => {
            if (!delta) return;
            const layer = i === from ? {position:'relative',zIndex:'1'} : {};
            cards[i].animate([{...layer,translate:'0 ' + delta + 'px'},{...layer,translate:'0 0'}],{duration:150,easing:'ease-out'});
        });
    }
    return {preview,finish};
}

// Only the grip captures pointers. Text selection and touch scrolling elsewhere stay native.
export function enableBlockDrag(grip, inspector, list, from, move) {
    const doc = grip.ownerDocument;
    let start, pointer, frame, lifted, suppressClick, startTop, previousTime;
    function draw(time) {
        frame = null;
        if (!grip.isConnected || !inspector.clientHeight) return cancel();
        const bounds = inspector === doc.scrollingElement
            ? {left:0,top:0,right:inspector.clientWidth,bottom:inspector.clientHeight}
            : inspector.getBoundingClientRect();
        const {clientX:x,clientY:y} = pointer;
        if (x < bounds.left || x > bounds.right || y < bounds.top || y > bounds.bottom) {
            lifted.preview(0);
            return null;
        }
        // Increase scroll speed gradually as the pointer approaches either edge.
        const edge = 56;
        const speed = Math.max(0,y - bounds.bottom + edge) - Math.max(0,bounds.top + edge - y);
        if (speed && time !== undefined) {
            const previous = inspector.scrollTop;
            const elapsed = Math.min(32,time - previousTime || 16);
            inspector.scrollTop += speed / edge * elapsed * .75;
            if (previous !== inspector.scrollTop) frame = requestAnimationFrame(draw);
        }
        previousTime = time;
        return lifted.preview(y - start.clientY + startTop - list.getBoundingClientRect().top);
    }
    function escape(event) {
        if (event.key === 'Escape') cancel();
    }
    function end(to) {
        cancelAnimationFrame(frame);
        frame = null;
        doc.removeEventListener('keydown',escape);
        start = null;
        const active = lifted;
        lifted = null;
        active?.finish(to === null || to === from ? null : () => move(from,to));
    }
    function cancel() { end(null); }
    grip.onpointerdown = event => {
        if (!event.isPrimary || event.button !== 0) return;
        suppressClick = false;
        start = event;
        startTop = list.getBoundingClientRect().top;
        grip.setPointerCapture(event.pointerId);
        doc.addEventListener('keydown',escape);
    };
    grip.onpointermove = event => {
        if (start?.pointerId !== event.pointerId) return;
        if (!lifted) {
            if (Math.hypot(event.clientX-start.clientX,event.clientY-start.clientY) < 4) return;
            suppressClick = true;
            lifted = liftBlock(list,from);
            previousTime = undefined;
        }
        pointer = event;
        if (frame == null) frame = requestAnimationFrame(draw);
    };
    grip.onpointerup = event => {
        if (event.pointerId !== start?.pointerId) return;
        pointer = event;
        cancelAnimationFrame(frame);
        end(lifted ? draw() : null);
    };
    grip.onpointercancel = grip.onlostpointercapture = cancel;
    grip.addEventListener('click',event => {
        if (suppressClick && event.detail) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    },true);
}
