function element(tag,text) {
    const node = document.createElement(tag);
    node.textContent = text;
    return node;
}

function download(name,content,type) {
    const url = URL.createObjectURL(new Blob([content],{type}));
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url),30000);
}

function inspectHtml(html) {
    const template = document.createElement('template');
    template.innerHTML = html;
    const allowed = new Set('p div span h1 h2 h3 h4 strong em b i u s br hr a table tbody thead tfoot tr td th ul ol li blockquote center pre code'.split(' '));
    const links = new Set();
    for (const link of template.content.querySelectorAll('a[href]')) {
        const href = link.getAttribute('href').trim();
        if (/^https?:\/\//i.test(href)) links.add(href);
    }
    const images = template.content.querySelectorAll('img').length;
    for (const node of template.content.querySelectorAll('*')) {
        if (!allowed.has(node.localName) || node.namespaceURI !== 'http://www.w3.org/1999/xhtml') {
            node.remove();
            continue;
        }
        for (const attr of [...node.attributes]) {
            if (!['style','colspan','rowspan','width','height','align','valign','bgcolor'].includes(attr.name)) node.removeAttributeNode(attr);
        }
    }
    return {html:template.innerHTML, links, images};
}

export function inspectMessage(job) {
    const html = document.getElementById('mailPreviewHtml');
    const text = document.getElementById('mailPreviewText');
    const {html:markup,links,images} = inspectHtml(job.html);
    for (const link of job.text.match(/https?:\/\/[^\s<>"']+/gi) || []) links.add(link);
    const headers = job.mime.split(/\r?\n\r?\n/,1)[0];
    const checks = document.getElementById('mailChecks');
    checks.replaceChildren();
    for (const href of links) {
        const item = element('li','');
        const link = element('a',href);
        link.href = href;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        item.append(link);
        checks.append(item);
    }
    if (job.attachment?.name) {
        const item = element('li','');
        const file = element('button','Download ' + job.attachment.name);
        file.type = 'button';
        file.onclick = () => download(job.attachment.name,Uint8Array.from(atob(job.attachment.bytes),char => char.charCodeAt(0)),'application/octet-stream');
        item.append(file);
        checks.append(item);
    } else {
        checks.append(element('li','No attachments.'));
    }
    if (images) checks.append(element('li',images + ' image(s) blocked in preview.'));
    if (!job.text.trim()) checks.append(element('li','Add a plain-text alternative.'));
    if (!job.subject.trim() || (/[A-Z]{8,}/.test(job.subject) && /[!?]{2,}/.test(job.subject))) {
        checks.append(element('li','Review subject wording and punctuation.'));
    }
    if (!links.size) checks.append(element('li','No HTTP links.'));
    document.getElementById('mailPreviewTitle').textContent = job.subject;
    document.getElementById('mailPreviewRecipients').textContent = 'To ' + job.to + (job.cc ? ' · Cc ' + job.cc : '') + ' · ' + new Date(job.created * 1000).toLocaleString();
    document.getElementById('mailEml').onclick = () => download('captured-message.eml',
        job.rawMime ? Uint8Array.from(atob(job.rawMime),byte => byte.charCodeAt(0)) : job.mime,'message/rfc822');
    const views = document.getElementById('mailPreviewViews');
    function select(view) {
        const showHtml = view === 'desktop' || view === 'mobile';
        text.hidden = showHtml;
        html.hidden = !showHtml;
        html.toggleAttribute('data-mobile',view === 'mobile');
        for (const button of views.querySelectorAll('[data-view]')) button.setAttribute('aria-pressed',String(button.dataset.view === view));
        if (showHtml) {
            html.srcdoc = '<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'">'
                + (job.html ? markup : '<p>This message has a plain-text body.</p>');
        } else {
            text.textContent = view === 'raw' ? job.mime : view === 'headers' ? headers : job.text;
        }
    }
    views.onclick = event => { if (event.target.dataset.view) select(event.target.dataset.view); };
    select(job.html ? 'desktop' : 'text');
}
