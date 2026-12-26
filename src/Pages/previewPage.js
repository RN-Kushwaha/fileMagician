import { startForms } from './formDelivery.js';
import { startPageMotion } from './motion.js';
import { startSliders } from './media.js';
import { startMenus } from './navigation.js';
import { startImageParallax } from './imageStyle.js';
import { startEmbeds, startLazyMedia, startThemeSwitch } from './siteFeatures.js';

import { followPreviewLinks, scrollPreviewAnchor, showPreviewMessage } from './previewNavigation.js';

const snapshot = JSON.parse(document.getElementById('builderPreviewSite').textContent);
const selection = () => new URLSearchParams(location.hash.slice(1));
const selectedPage = () => {
    const id = selection().get('page');
    return Object.hasOwn(snapshot.pages,id) ? id : snapshot.initial;
};
const current = selectedPage();
document.title = snapshot.pages[current].title;
if (current !== snapshot.initial) {
    const parsed = new DOMParser().parseFromString(snapshot.pages[current].html,'text/html');
    for (const key of ['siteMode','siteWidth','siteTheme','motionStagger']) {
        if (Object.hasOwn(parsed.documentElement.dataset,key)) {
            document.documentElement.dataset[key] = parsed.documentElement.dataset[key];
        } else delete document.documentElement.dataset[key];
    }
    for (const style of document.head.querySelectorAll('style')) style.remove();
    document.head.append(...parsed.head.querySelectorAll('style'));
    document.body.replaceWith(parsed.body);
}

startPageMotion(document);
startSliders(document);
startMenus(document);
startForms(document,true);
startImageParallax(document);
startLazyMedia(document);
startEmbeds(document);
startThemeSwitch(document,false);

function scrollToSelection() {
    if (!scrollPreviewAnchor(document,selection().get('anchor'))) {
        showPreviewMessage(document,'This section is missing from the draft page.');
    }
}
followPreviewLinks(document,snapshot.routes,current,(id,anchor) => {
    const route = new URLSearchParams({page:id});
    if (anchor) route.set('anchor',anchor);
    if (location.hash.slice(1) === route.toString()) scrollToSelection();
    else location.hash = route.toString();
},message => showPreviewMessage(document,message));
window.addEventListener('hashchange',() => {
    if (selectedPage() !== current) location.reload();
    else scrollToSelection();
});
if (location.hash) requestAnimationFrame(scrollToSelection);
