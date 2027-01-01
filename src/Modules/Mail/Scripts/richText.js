export function webLink(value) {
    if (!/^https?:\/\//i.test(value)) return '';
    try {
        const link = new URL(value);
        return link.username || link.password ? '' : link.href;
    } catch { return ''; }
}

// Parse in an inert template. Never mount external resources, attributes or styles from a draft or paste.
export function cleanMessage(markup,inline = false) {
    const template = document.createElement('template');
    template.innerHTML = markup;
    const output = document.createElement('div');
    function copy(parent,target,depth) {
        if (depth > 50) return;
        for (const node of parent.childNodes) {
            if (node.nodeType === Node.TEXT_NODE) { target.append(node.data); continue; }
            if (node.nodeType !== Node.ELEMENT_NODE || node.matches('script,style,iframe,svg,math,object,template,form,noscript')) continue;
            let child = target;
            if (inline && node.matches('p,div,li') && target.lastChild && target.lastChild.localName !== 'br') {
                target.append(document.createElement('br'));
            }
            if (node.matches(inline ? 'br,strong,b,i,em,u,s,strike,a' : 'p,div,br,strong,b,i,em,u,s,strike,h2,h3,h4,ol,ul,li,blockquote,pre,code,a')) {
                const href = node.localName === 'a' ? webLink(node.getAttribute('href')) : '';
                if (href || node.localName !== 'a') {
                    child = document.createElement(node.localName === 'strike' ? 's' : node.localName);
                    if (href) child.href = href;
                    target.append(child);
                }
            }
            copy(node,child,depth + 1);
        }
    }
    copy(template.content,output,0);
    return output;
}
