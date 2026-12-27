import { byId } from '../../../../Shared/Scripts/api.js';
import { assetUrl } from '../../../../Shared/Scripts/routes.js';
import { downloadCopy } from '../../../../Shared/Scripts/shared.js';
import { maxBlocks, pageHtml } from '../layouts/layout.js';
import { imagesForBlock } from '../projects/projectImages.js';
import { previewRoutes } from '../publishing/publishing.js';
import { pageLayout, pageRegions } from '../layouts/siteLayouts.js';
import { exportSite, sourcePreview, stylePath } from './projectFiles.js';

export function mountExportActions({ model, previewTheme, syncStatus, workspaceMedia }) {
    function downloadJson(filename,data) {
        downloadCopy(filename,new Blob([JSON.stringify(data,null,2) + '\n'],{type:'application/json'}));
    }
    byId('builderJson').onclick = () => {
        const regions = pageRegions(model.site,model.page);
        const blocks = [...regions.header,...model.page.blocks,...regions.footer];
        const images = imagesForBlock(blocks,model.site.images);
        if (blocks.length > maxBlocks) {
            const layout = pageLayout(model.site,model.page);
            downloadJson(model.page.id + '.json',{version:2,name:model.site.name,theme:model.site.theme,motion:model.site.motion,images:imagesForBlock([layout,model.page],model.site.images),
                layouts:[layout],defaultLayout:layout.id,pages:[model.page]});
            return;
        }
        downloadJson(model.page.id + '.json',{version:1,title:model.page.title,blocks,theme:model.site.theme,motion:model.site.motion,
            ...(Object.keys(images).length ? {images} : {})});
    };
    byId('builderSiteJson').onclick = () => downloadJson('site-draft.json',model.site);
    byId('builderHtml').onclick = async event => {
        const button = event.currentTarget;
        button.disabled = true;
        syncStatus('Building site ZIP…');
        try {
            const zip = await exportSite(structuredClone(model.site),workspaceMedia);
            const name = model.site.name.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'') || 'site';
            downloadCopy(name + '.zip',zip);
            syncStatus();
        } catch (error) {
            syncStatus(error.message);
        } finally {
            button.disabled = false;
        }
    };
    byId('builderPresent').onclick = () => {
        const absoluteMedia = value => {
            const source = workspaceMedia(value);
            return source ? new URL(source,location.href).href : '';
        };
        const pages = Object.fromEntries(model.site.pages.map(item => [item.id,{
            title:item.seo?.title || item.title,
            html:sourcePreview(model.site,item,absoluteMedia,previewTheme.value)
                || pageHtml({...item,site:model.site,theme:model.site.theme,motion:model.site.motion,previewTheme:previewTheme.value},
                    absoluteMedia,true,false,model.site.files?.[stylePath]),
        }]));
        const script = document.createElement('script');
        script.type = 'module';
        script.src = new URL(assetUrl('js/builder-preview.js'),location.href).href;
        const snapshot = document.createElement('script');
        snapshot.type = 'application/json';
        snapshot.id = 'builderPreviewSite';
        snapshot.textContent = JSON.stringify({initial:model.page.id,routes:previewRoutes(model.site),pages}).replaceAll('<','\\u003c');
        const html = pages[model.page.id].html.replace('<head>', '<head>'
            + '<meta http-equiv="Content-Security-Policy" content="base-uri \'none\'; form-action \'none\'; object-src \'none\'; script-src \'self\'">'
            + '<meta name="referrer" content="no-referrer">' + snapshot.outerHTML + script.outerHTML);
        // Keep the snapshot URL available for the browser's Reload command while the builder is open.
        const url = URL.createObjectURL(new Blob([html],{type:'text/html;charset=utf-8'}));
        window.open(url,'_blank','noopener');
    };
}
