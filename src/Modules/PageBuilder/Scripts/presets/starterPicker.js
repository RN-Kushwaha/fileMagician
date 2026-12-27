import { industries, pagePreset, sitePreset, starterSiteTypes } from './presets.js';
import { previewTemplate, templateCard } from './templatePreview.js';
import { readTheme, skins } from '../themes/theme.js';
import { newBlock } from '../layouts/layout.js';
import { starterNavigation } from '../navigation/navigation.js';
import { splitLayoutBlocks } from '../layouts/siteLayouts.js';

const home = () => ({id:'home',...pagePreset('home','general')});
const blank = () => ({id:'home',title:'Home',blocks:[]});
const recommendedThemes = {services:'coast',shop:'garden',blog:'editorial',portfolio:'graphite',bookstore:'clay',branding:'studio',single:'spectrum'};

export function mountStarterPicker(form) {
    const cards = form.querySelector('#builderStarterSites');
    const pagesPanel = form.querySelector('#builderProjectPagesPanel');
    const pages = form.querySelector('#builderProjectPages');
    const count = form.querySelector('#builderProjectPageCount');
    const frame = form.querySelector('#builderProjectPreview');
    const heading = form.querySelector('#builderProjectPreviewTitle');
    const submit = form.querySelector('button[type=submit]');
    const nameField = form.querySelector('#builderProjectName');
    const themeField = form.querySelector('#builderStarterTheme');
    const width = form.querySelector('#builderStarterWidth');
    const desktop = form.querySelector('#builderStarterDesktop');
    const mobile = form.querySelector('#builderStarterMobile');
    const selections = new Map();
    const themes = new Map();
    let starter;
    let busy = false;
    let starterPages;
    let included;
    let activePage;
    let selectPreviewPage;
    let previewTimer;

    themeField.append(...Object.entries(skins).map(([key,{label}]) => new Option(label,key)));
    function setDevice(small) {
        frame.toggleAttribute('data-mobile',small);
        desktop.setAttribute('aria-pressed',String(!small));
        mobile.setAttribute('aria-pressed',String(small));
    }
    desktop.onclick = () => setDevice(false);
    mobile.onclick = () => setDevice(true);
    function siteTheme() {
        return readTheme(skins[themeField.value]);
    }
    function renderPreview(anchor = '') {
        if (!activePage) return;
        const type = starter.slice(5);
        const draft = makeDraft(nameField.value.trim() || industries[type]?.brand || 'Your business');
        const page = draft?.pages.find(item => item.id === activePage.id);
        previewTemplate(frame,heading,page ? {...page,site:draft,theme:draft.theme} : {...activePage,theme:siteTheme()},
            undefined,page ? {select:selectPreviewPage,anchor} : undefined);
    }
    function makePages(name) {
        if (starter.startsWith('site-')) return sitePreset(starter.slice(5),name,[...included]);
        const pages = structuredClone(starterPages);
        for (const block of pages[0].blocks) if (['header','footer'].includes(block.type)) block.heading = name;
        return pages;
    }
    function makeDraft(name) {
        const pages = makePages(name);
        if (!pages.length) return null;
        const parts = splitLayoutBlocks(pages[0].blocks);
        const navigation = starterNavigation();
        navigation.items = [{label:'Home',url:'index.html',children:[]}];
        navigation.action = {label:'',url:''};
        const layout = {id:'default',name:'Site layout',
            header:parts.header.length ? parts.header : [{...newBlock('header'),heading:name,navigation}],
            footer:parts.footer.length ? parts.footer : [{...newBlock('footer'),heading:name,button:'',url:'',secondUrl:'index.html'}]};
        const theme = siteTheme();
        return {theme,appearance:{width:width.value,dark:readTheme({...skins.midnight,bodyTypeface:theme.bodyTypeface,headingTypeface:theme.headingTypeface})},
            layouts:[layout],defaultLayout:layout.id,pages:pages.map(page => ({...page,layout:layout.id,blocks:splitLayoutBlocks(page.blocks).content}))};
    }
    nameField.oninput = () => {
        clearTimeout(previewTimer);
        previewTimer = setTimeout(renderPreview,150);
    };
    themeField.onchange = () => {
        themes.set(starter,themeField.value);
        renderPreview();
    };
    width.onchange = renderPreview;

    function syncSubmit() {
        submit.disabled = busy || !included.size;
        const first = starterPages.find(page => included.has(page.id));
        count.textContent = first
            ? `${included.size} ${included.size === 1 ? 'page' : 'pages'} selected · Homepage: ${first.title}`
            : 'Select at least one page.';
    }

    function pick(id) {
        starter = id;
        const industry = id.slice(5);
        starterPages = id.startsWith('site-') ? sitePreset(industry,industries[industry].brand) : [id === 'home' ? home() : blank()];
        if (!selections.has(id)) selections.set(id,new Set(starterPages.map(page => page.id)));
        included = selections.get(id);
        themeField.value = themes.get(id) ?? recommendedThemes[industry] ?? 'classic';
        for (const card of cards.children) card.setAttribute('aria-pressed',String(card.dataset.template === id));
        pagesPanel.hidden = !id.startsWith('site-');
        pages.replaceChildren();
        const buttons = new Map();
        function show(page,anchor) {
            for (const [key,button] of buttons) button.setAttribute('aria-pressed',String(key === page.id));
            activePage = page;
            renderPreview(anchor);
        }
        selectPreviewPage = (id,anchor) => {
            const target = starterPages.find(page => page.id === id);
            if (target) show(target,anchor);
        };
        if (id.startsWith('site-')) {
            for (const page of starterPages) {
                const row = document.createElement('li');
                const include = document.createElement('input');
                include.type = 'checkbox';
                include.checked = included.has(page.id);
                include.setAttribute('aria-label','Include ' + page.title);
                include.onchange = () => {
                    if (include.checked) included.add(page.id);
                    else included.delete(page.id);
                    syncSubmit();
                    renderPreview();
                };
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = page.title;
                button.setAttribute('aria-label','Preview ' + page.title);
                button.onclick = () => show(page);
                buttons.set(page.id,button);
                row.append(include,button);
                pages.append(row);
            }
        }
        show(starterPages[0]);
        syncSubmit();
    }

    return {
        open() {
            if (!cards.childElementCount) {
                const options = [
                    ['home','Home page',home()],
                    ['blank','Blank project',blank()],
                    ...starterSiteTypes.map(type => ['site-' + type,industries[type].label,
                        {...pagePreset('home',type),theme:readTheme(skins[recommendedThemes[type]])}]),
                ];
                cards.append(...options.map(([id,label,page]) => templateCard(id,label,page,() => pick(id))));
            }
            selections.clear();
            themes.clear();
            width.value = 'full';
            setDevice(false);
            pick('home');
        },
        setBusy(value) {
            busy = value;
            cards.inert = value;
            pages.inert = value;
            themeField.disabled = value;
            width.disabled = value;
            syncSubmit();
        },
        create:makeDraft,
    };
}
