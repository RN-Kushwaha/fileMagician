import { pageHtml, pageStyles, renderBlock } from '../layouts/layout.js';
import { defaultTheme } from '../themes/theme.js';
import { startMenus } from '../navigation/navigation.js';
import { startSliders } from '../media/media.js';
import { previewRoutes } from '../publishing/publishing.js';
import { followPreviewLinks, scrollPreviewAnchor, showPreviewMessage } from '../preview/previewNavigation.js';

const thumbnailStyles = new Map();

export function templateCard(id, label, page, select) {
    const card = document.createElement('button');
    card.type = 'button';
    card.dataset.template = id;
    card.setAttribute('aria-pressed','false');
    card.onclick = select;

    const image = document.createElement('span');
    image.className = 'builderTemplateThumbnail';
    image.setAttribute('aria-hidden','true');
    if (page.blocks.length) {
        const theme = page.theme ?? defaultTheme;
        const key = JSON.stringify(theme);
        let sheet = thumbnailStyles.get(key);
        if (!sheet) {
            sheet = new CSSStyleSheet();
            sheet.replaceSync(pageStyles(theme) + `
            main{position:absolute;inset:0;margin:0;width:470%;max-width:none;padding:20px;min-height:470%;
                transform:scale(.213);transform-origin:top left;background:var(--background)}
            .siteHeader nav{display:flex;flex-basis:auto;flex-direction:row;align-items:center}
            .siteMenuToggle{display:none}.splitHero{grid-template-columns:minmax(0,1.1fr) minmax(0,1fr)}
            `);
            thumbnailStyles.set(key,sheet);
        }
        const shadow = image.attachShadow({mode:'open'});
        const contents = document.createElement('main');
        contents.className = 'componentPreview';
        contents.inert = true;
        contents.innerHTML = page.blocks.slice(0,3).map(block => renderBlock(block,() => '')).join('');
        shadow.adoptedStyleSheets = [sheet];
        shadow.append(contents);
    }
    const caption = document.createElement('span');
    caption.textContent = label;
    card.append(image,caption);
    return card;
}

export function previewTemplate(frame, heading, page, media = () => '', navigation) {
    heading.textContent = page.title;
    frame.title = 'Preview ' + page.title;
    const preview = new DOMParser().parseFromString(pageHtml(page,media,true),'text/html');
    if (!navigation) for (const link of preview.querySelectorAll('a[href]')) link.removeAttribute('href');
    if (frame.id === 'builderProjectPreview' || frame.id === 'builderComponentPreview') {
        if (!page.site?.appearance?.width) preview.documentElement.dataset.siteWidth = 'full';
        frame.onload = () => {
            const doc = frame.contentDocument;
            if (!doc) return;
            if (navigation) {
                const showAnchor = anchor => {
                    if (!scrollPreviewAnchor(doc,anchor)) showPreviewMessage(doc,'This section is missing from the draft page.');
                };
                followPreviewLinks(doc,previewRoutes(page.site),page.id,(id,anchor) => {
                    if (id === page.id) showAnchor(anchor);
                    else navigation.select(id,anchor);
                },message => showPreviewMessage(doc,message));
                if (navigation.anchor) showAnchor(navigation.anchor);
            }
            startMenus(doc,!navigation);
            startSliders(doc);
        };
    }
    frame.srcdoc = '<!doctype html>' + preview.documentElement.outerHTML;
}
