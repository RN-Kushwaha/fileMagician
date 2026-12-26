const richPrefix = 'fileMagician:rich-notes:1\n';
export const noteByteLimit = 2097152;
const allowed = new Set(['P', 'DIV', 'BR', 'B', 'STRONG', 'I', 'EM', 'U', 'S', 'STRIKE', 'H2', 'H3', 'H4', 'UL', 'OL', 'LI', 'BLOCKQUOTE', 'PRE', 'CODE', 'A',
    'TABLE', 'THEAD', 'TBODY', 'TR', 'TD', 'TH', 'IMG', 'VIDEO']);
const discard = new Set(['SCRIPT', 'STYLE', 'TEMPLATE', 'IFRAME', 'OBJECT', 'EMBED', 'SVG', 'MATH', 'NOSCRIPT']);

export function noteUrl(value, video = false) {
    const url = value?.trim();
    if (!url || /[\u0000-\u001f\u007f]/.test(url)) return '';
    if (!(video ? /^https:\/\//i : /^(https?:\/\/|mailto:)/i).test(url)) return '';
    try {
        const parsed = new URL(url);
        return parsed.username || parsed.password ? '' : parsed.href;
    } catch {
        return '';
    }
}

export function noteVideoEmbed(value) {
    const url = noteUrl(value, true);
    if (!url) return null;
    const {host, pathname, searchParams} = new URL(url);
    if (['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'www.youtube-nocookie.com'].includes(host)) {
        const id = host === 'youtu.be' ? pathname.slice(1) : pathname === '/watch' ? searchParams.get('v')
            : pathname.match(/^\/(?:embed|shorts|live)\/([^/]+)\/?$/)?.[1];
        if (id && /^[\w-]{11}$/.test(id)) {
            return {name: 'YouTube', src: 'https://www.youtube-nocookie.com/embed/' + id};
        }
    }
    if (['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'].includes(host)) {
        const match = pathname.match(/^\/(?:video\/)?(\d+)(?:\/([a-f0-9]+))?\/?$/i);
        if (match) {
            const hash = match[2] || searchParams.get('h');
            const embed = new URL('https://player.vimeo.com/video/' + match[1]);
            if (hash && /^[a-f0-9]+$/i.test(hash)) embed.searchParams.set('h', hash);
            return {name: 'Vimeo', src: embed.href};
        }
    }
    return null;
}

export function sanitizeNote(html) {
    const input = document.createElement('template');
    input.innerHTML = html;
    const output = document.createElement('div');
    function copy(source, target, depth = 0) {
        if (depth > 50) return;
        for (const child of source.childNodes) {
            if (child.nodeType === Node.TEXT_NODE) {
                target.append(document.createTextNode(child.data));
                continue;
            }
            if (child.nodeType !== Node.ELEMENT_NODE || discard.has(child.tagName)) continue;
            if (!allowed.has(child.tagName)) {
                copy(child, target, depth + 1);
                continue;
            }
            const element = document.createElement(child.tagName === 'STRIKE' ? 's' : child.tagName);
            if (child.tagName === 'A') {
                const href = noteUrl(child.getAttribute('href'));
                if (href) {
                    element.setAttribute('href', href);
                    element.rel = 'noopener noreferrer';
                    element.target = '_blank';
                    if (child.classList.contains('noteVideo') && noteVideoEmbed(href)) element.className = 'noteVideo';
                }
            }
            if (child.tagName === 'DIV' && child.classList.contains('noteColumns')) element.className = 'noteColumns';
            if (child.tagName === 'IMG') {
                const src = child.getAttribute('src') ?? '';
                if (src.length > noteByteLimit || !/^data:image\/(?:png|jpeg|webp|gif);base64,[a-z0-9+/]+={0,2}$/i.test(src)) continue;
                element.src = src;
                element.alt = child.getAttribute('alt') ?? '';
            }
            if (child.tagName === 'VIDEO') {
                const src = noteUrl(child.getAttribute('src'), true);
                if (!src) continue;
                element.controls = true;
                element.preload = 'none';
                element.src = src;
            }
            target.append(element);
            copy(child, element, depth + 1);
        }
    }
    copy(input.content, output);
    return output;
}

export function plainNote(text) {
    const note = document.createElement('div');
    for (const line of text.split('\n')) {
        const paragraph = document.createElement('div');
        paragraph.append(line === '' ? document.createElement('br') : document.createTextNode(line));
        note.append(paragraph);
    }
    return text === '' ? '' : note.innerHTML;
}

export function readNote(value) {
    return value.startsWith(richPrefix) ? sanitizeNote(value.slice(richPrefix.length)).innerHTML : plainNote(value);
}

export function storeNote(html) {
    return richPrefix + sanitizeNote(html).innerHTML;
}
