/**
 * A binary split tree positions sibling panes without moving their DOM nodes.
 * This keeps embedded provider frames alive through splits, resizing and merges.
 */
export function layout(host, first) {
    let root = first;
    function replace(node, target, next) {
        if (node === target) return next;
        if (node.bar) {
            node.a = replace(node.a,target,next);
            node.b = replace(node.b,target,next);
        }
        return node;
    }
    function place(el,x,y,width,height) {
        Object.assign(el.style,{left:x+'%',top:y+'%',width:width+'%',height:height+'%'});
    }
    function draw(node = root,x = 0,y = 0,w = 100,h = 100) {
        if (!node.bar) return place(node.element,x,y,w,h);
        const {bar,a,b,vertical,ratio} = node;
        node.bounds = {x,y,w,h};
        bar.setAttribute('aria-valuenow', String(Math.round(ratio*100)));
        if (vertical) {
            place(bar,x+w*ratio,y,0,h);
            draw(a,x,y,w*ratio,h);
            draw(b,x+w*ratio,y,w*(1-ratio),h);
        } else {
            place(bar,x,y+h*ratio,w,0);
            draw(a,x,y,w,h*ratio);
            draw(b,x,y+h*ratio,w,h*(1-ratio));
        }
    }
    function split(pane, other, vertical) {
        const bar = document.createElement('div');
        bar.className = 'divider resizeGrip';
        bar.setAttribute('role','separator');
        bar.setAttribute('aria-label','Resize panes');
        bar.setAttribute('aria-orientation',vertical ? 'vertical' : 'horizontal');
        bar.tabIndex = 0;
        host.append(bar);
        const branch = {bar,a:pane,b:other,vertical,ratio:0.5};
        root = replace(root,pane,branch);
        function adjust(fraction) {
            branch.ratio = Math.min(0.82,Math.max(0.18,fraction));
            draw();
        }
        bar.onpointerdown = event => bar.setPointerCapture(event.pointerId);
        bar.onpointermove = event => {
            if (!bar.hasPointerCapture(event.pointerId)) return;
            const box = host.getBoundingClientRect();
            const {x,y,w,h} = branch.bounds;
            adjust(vertical ? ((event.clientX-box.x)*100/box.width-x)/w : ((event.clientY-box.y)*100/box.height-y)/h);
        };
        bar.ondblclick = () => adjust(0.5);
        bar.onkeydown = event => {
            if (!event.key.startsWith('Arrow')) return;
            event.preventDefault();
            adjust(branch.ratio + (['ArrowLeft','ArrowUp'].includes(event.key) ? -0.05 : 0.05));
        };
        draw();
    }
    function drop(node,pane) {
        if (!node.bar) return node;
        if (node.a === pane || node.b === pane) {
            node.bar.remove();
            return node.a === pane ? node.b : node.a;
        }
        node.a = drop(node.a,pane);
        node.b = drop(node.b,pane);
        return node;
    }
    draw();
    return {split, remove(pane) { root = drop(root,pane); draw(); }};
}
