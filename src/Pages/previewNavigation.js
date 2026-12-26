// Resolve draft links without letting the iframe navigate to the application server.
export function followPreviewLinks(doc, routes, current, follow, message, editFields = false) {
    const base = new URL(routes.base || 'https://preview.invalid/');
    doc.addEventListener('click', event => {
        const target = event.target.closest?.('a[href]');
        if (!target || event.button !== 0) return;
        event.preventDefault();
        if (editFields && (event.target.isContentEditable || event.target.closest('[data-edit-icon]')
            || event.detail > 0 && event.pointerType !== 'touch' && !event.metaKey && !event.ctrlKey
            && event.target.closest('main [data-field]'))) return;
        event.stopPropagation();
        const href = target.getAttribute('href').trim();
        let url;
        try { url = new URL(href,base); }
        catch { return message('This link is invalid.'); }
        const withinSite = url.origin === base.origin && url.pathname.startsWith(base.pathname);
        const path = withinSite ? url.pathname.slice(base.pathname.length) : url.pathname.replace(/^\//,'');
        const page = href.startsWith('#') || href.startsWith('?') ? current
            : (withinSite || href.startsWith('/') && !href.startsWith('//')) && Object.hasOwn(routes.paths,path)
                ? routes.paths[path] : null;
        if (page) {
            follow(page,url.hash.slice(1));
        } else if (/^(?:https?:)?\/\//i.test(href) && !withinSite && /^https?:$/.test(url.protocol)
            && !url.username && !url.password) {
            doc.defaultView.top.open(url.href,'_blank','noopener,noreferrer');
        } else if (/^(?:mailto:[^\s<>@]+@[^\s<>@]+\.[^\s<>@]+|tel:\+?\d{1,32})$/i.test(href)) {
            doc.defaultView.top.open(href,'_blank','noopener,noreferrer');
        } else {
            message('This link has no destination in the draft.');
        }
    },true);
}

export function scrollPreviewAnchor(doc, anchor) {
    if (!anchor) {
        doc.defaultView.scrollTo(0,0);
        return true;
    }
    try {
        const target = doc.getElementById(decodeURIComponent(anchor));
        if (!target) return false;
        target.scrollIntoView();
        return true;
    } catch { return false; }
}

export function showPreviewMessage(doc, message) {
    let status = doc.querySelector('[data-builder-link-status]');
    if (!status) {
        status = doc.createElement('div');
        status.dataset.builderLinkStatus = '';
        status.setAttribute('role','status');
        status.style.cssText = 'position:fixed;z-index:2147483647;bottom:12px;left:12px;max-width:calc(100% - 24px);padding:8px 12px;border-radius:6px;background:#172033;color:white;font:14px system-ui';
        doc.body.append(status);
    }
    status.textContent = message;
    doc.defaultView.clearTimeout(status.dismiss);
    status.dismiss = doc.defaultView.setTimeout(() => status.remove(),3600);
}
