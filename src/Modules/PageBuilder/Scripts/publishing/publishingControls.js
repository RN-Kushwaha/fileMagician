import { byId } from '../../../../Shared/Scripts/api.js';
import { homePage, pageFilename, publicPageUrl, readAppearance, readPublishing, readSeo } from './publishing.js';
import { projectFile, scriptPath, stylePath } from '../export/projectFiles.js';

export function mountPublishing({site,page,remember,changed}) {
    const pageFields = Object.fromEntries(['slug','title','description','keywords','image','noindex']
        .map(key => [key,byId('builderSeo' + key)]));
    const siteFields = Object.fromEntries(['base','ga','pixel','facebook','whatsapp','chat']
        .map(key => [key,byId('builderPublish' + key)]));
    const errors = byId('builderPublishingError');
    const address = byId('builderPublicAddress');
    const insights = byId('builderLiveInsights');
    const pageSpeed = byId('builderPageSpeed');
    const metrics = byId('builderDraftMetrics');
    const appearanceFields = {mode:byId('builderAppearanceMode'), toggle:byId('builderAppearanceToggle'),
        themeControl:byId('builderThemeControl'), themePlacement:byId('builderThemePlacement'),
        themeShape:byId('builderThemeShape'), themeBorder:byId('builderThemeBorder'),
        width:byId('builderSiteWidth'), lazy:byId('builderLazyMedia'), fontSize:byId('builderSiteFontSize'),
        componentRadius:byId('builderComponentRadius'), componentPaddingBlock:byId('builderComponentPaddingBlock'),
        headerRadius:byId('builderHeaderRadius'), topBarRadius:byId('builderTopBarRadius'), footerRadius:byId('builderFooterRadius'),
        componentPaddingInline:byId('builderComponentPaddingInline')};

    function validate(input,message) {
        input.setCustomValidity(message);
        errors.textContent = message;
        return !message;
    }

    for (const [key,input] of Object.entries(pageFields)) {
        input.onchange = () => {
            const draft = site();
            const current = page();
            const value = input.type === 'checkbox' ? input.checked : input.value.trim();
            const seo = readSeo({...current.seo,[key]:value});
            const collision = key === 'slug' && value && (value === 'index' || draft.pages.some(item =>
                item !== current && (item.id === value || item.seo?.slug === value)));
            if (!validate(input,collision ? 'This URL slug is already in use or reserved.'
                : value && !seo[key] ? 'Enter a valid ' + (key === 'slug' ? 'slug using lowercase letters, numbers, and hyphens.' : 'web URL.') : '')) return;
            remember();
            current.seo = seo;
            changed();
            sync();
        };
    }
    for (const [key,input] of Object.entries(siteFields)) {
        input.onchange = () => {
            const draft = site();
            const publishing = readPublishing({...draft.publishing,[key]:input.value});
            if (!validate(input,input.value.trim() && !publishing[key] ? 'Check this integration ID, number, or URL.' : '')) return;
            remember();
            draft.publishing = publishing;
            changed();
            sync();
        };
    }
    for (const [key,input] of Object.entries(appearanceFields)) {
        input.onchange = () => {
            if (!input.validity.valid) return;
            remember();
            const draft = site();
            const value = input.type === 'number' ? input.valueAsNumber : input.type === 'checkbox' ? input.checked : input.value;
            const placement = key === 'themePlacement' ? {themeSlot:null,themeBeforeSearch:null} : {};
            const spacing = key.startsWith('component') ? {componentDefaultsCustomized:true} : {};
            draft.appearance = readAppearance({...readAppearance(draft.appearance),...placement,...spacing,[key]:value});
            changed();
            sync();
        };
    }

    function syncMetrics() {
        const current = page();
        const draft = site();
        const publicUrl = publicPageUrl(current,draft);
        const filename = pageFilename(current,draft);
        address.textContent = address.title = publicUrl || filename;
        insights.hidden = pageSpeed.hidden = !publicUrl;
        if (publicUrl) {
            const target = new URL(publicUrl);
            target.searchParams.set('page-insights','1');
            insights.href = target.href;
            pageSpeed.href = 'https://pagespeed.web.dev/analysis?url=' + encodeURIComponent(publicUrl);
        }
        if (byId('builderPublishPanel').hidden) return;
        const html = projectFile(draft,current.id + '.html');
        const template = document.createElement('template');
        template.innerHTML = html;
        const images = [...template.content.querySelectorAll('img')];
        const videos = template.content.querySelectorAll('video');
        const bytes = new TextEncoder().encode(html + projectFile(draft,stylePath) + projectFile(draft,scriptPath)).length;
        const missing = images.filter(img => !img.hasAttribute('alt')).length;
        const entries = [['HTML, CSS and JS',Math.ceil(bytes / 1024) + ' KiB uncompressed'],
            ['Media',images.length + ' images · ' + videos.length + ' videos'],
            ['Image accessibility',missing ? missing + ' missing alt attributes' : 'All images have alt attributes']];
        metrics.replaceChildren(...entries.flatMap(([label,value]) => {
            const name = document.createElement('dt'), result = document.createElement('dd');
            name.textContent = label;
            result.textContent = value;
            return [name,result];
        }));
    }

    function sync() {
        const current = page();
        const draft = site();
        const seo = readSeo(current.seo);
        const publishing = readPublishing(draft.publishing);
        const appearance = readAppearance(draft.appearance);
        for (const [key,input] of Object.entries(pageFields)) {
            if (document.activeElement === input) continue;
            input.setCustomValidity('');
            if (input.type === 'checkbox') input.checked = seo[key];
            else input.value = seo[key];
        }
        pageFields.slug.disabled = current === homePage(draft);
        pageFields.slug.placeholder = pageFields.slug.disabled ? 'index' : current.id;
        for (const [key,input] of Object.entries(siteFields)) {
            if (document.activeElement === input) continue;
            input.setCustomValidity('');
            input.value = publishing[key];
        }
        for (const [key,input] of Object.entries(appearanceFields)) {
            if (input.type === 'checkbox') input.checked = appearance[key];
            else input.value = appearance[key] ?? '';
        }
        for (const key of ['themeControl','themePlacement','themeShape','themeBorder']) {
            appearanceFields[key].disabled = !appearance.toggle;
        }
        syncMetrics();
    }
    return {sync,syncMetrics};
}
