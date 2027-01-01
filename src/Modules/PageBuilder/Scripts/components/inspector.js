import { editFooterGroups } from '../footer/footerGroups.js';
import { editFooterOptions } from '../footer/footerControls.js';
import { ChartBar, CircleHelp, Columns2, createElement, FileText, Heading, Image, LayoutTemplate, Mail,
    MapPin, Megaphone, Minus, PanelBottom, PanelTop, Phone, Quote, ShoppingBag, Sparkles, Space,
    SquareMousePointer, Tags, Type } from 'lucide';
import { byId } from '../../../../Shared/Scripts/api.js';
import { routeUrl } from '../../../../Shared/Scripts/routes.js';
import { blocks } from '../layouts/layout.js';
import { addImageStyleControls } from '../media/imageStyleControls.js';
import { addNavigationControls } from '../navigation/navigationControls.js';
import { addBlockSpacingControls } from '../canvas/blockSpacing.js';
import { deliveryControls } from '../forms/formDelivery.js';
import { addFormControls } from '../forms/formControls.js';
import { mediaBlocks } from '../media/media.js';
import { addMediaControls } from '../media/mediaControls.js';

const mailLink = view => routeUrl('mail', {view});

export function mountInspector({ model, activeBlocks, blockLabel, clearPage, copyLibraryImages, endDrag,
    focusBlock, outline, pageHasSource, preview, remember, scope, settings, showLibrary, sourceOnly,
    startDrag, syncGradientScope, syncIconTargets, syncMotion, syncSource, tools, updatePreview }) {
    const labels = {eyebrow:'Eyebrow', heading:'Heading', text:'Text', button:'Button label', url:'URL', alt:'Alternative text', caption:'Caption',
        secondHeading:'Second heading', secondText:'Second text', level:'Heading level', size:'Height', align:'Alignment',
        secondButton:'Second link label', secondUrl:'Second link URL', thirdButton:'Third link label', thirdUrl:'Third link URL',
        email:'Email', phone:'Phone', address:'Address', action:'Form submission URL', mapUrl:'OpenStreetMap embed URL', embedUrl:'Public media URL',
        price:'Price', details:'Product details', sidebarTitle:'Sidebar heading', sidebarText:'Sidebar content', image:'Image path or HTTPS URL', question:'Question'};
    const choices = {level:{h2:'Heading 2', h3:'Heading 3', h4:'Heading 4'}, size:{small:'Small', medium:'Medium', large:'Large'},
        align:{left:'Left', center:'Center', right:'Right'}};
    const blockIcons = {icon:Sparkles,splitHero:LayoutTemplate,hero:LayoutTemplate, heading:Heading, text:Type, image:Image, button:SquareMousePointer,
        columns:Columns2, quote:Quote, divider:Minus, spacer:Space, header:PanelTop, footer:PanelBottom, cta:Megaphone,
        contact:Phone, form:FileText, newsletter:Mail, map:MapPin, pricing:Tags, product:ShoppingBag, faq:CircleHelp,
        stats:ChartBar};
    function refreshOutline() {
        if (model.inspectorPanel === 'Motion') syncMotion();
        const items = activeBlocks();
        while (outline.children.length > items.length) outline.lastElementChild.remove();
        items.forEach((block, index) => {
            const existing = outline.children[index];
            if (existing?.dataset.type === block.type) {
                const button = existing.firstElementChild;
                const title = blockLabel(block);
                if (button.title !== title) {
                    button.title = title;
                    button.lastElementChild.textContent = title;
                }
                button.setAttribute('aria-pressed', String(index === model.selected));
                return;
            }
            const row = document.createElement('li');
            row.dataset.type = block.type;
            const button = document.createElement('button');
            button.type = 'button';
            const label = document.createElement('span');
            label.textContent = blockLabel(block);
            button.title = label.textContent;
            button.append(createElement(blockIcons[block.type] ?? LayoutTemplate, {'aria-hidden':'true'}), label);
            button.draggable = true;
            button.setAttribute('aria-pressed', String(index === model.selected));
            button.onclick = () => {
                focusBlock(index,false);
                preview.contentDocument?.querySelector('main')?.children[index]?.scrollIntoView({block:'nearest'});
                outline.children[index]?.firstElementChild.focus();
            };
            button.ondragstart = event => startDrag(event, {index});
            row.append(button);
            row.dataset.index = index;
            if (existing) existing.replaceWith(row);
            else outline.append(row);
        });
    }

    function inspect() {
        syncSource();
        syncGradientScope();
        if (!byId('builderIcons').hidden) syncIconTargets();
        settings.replaceChildren();
        clearPage.disabled = !!model.regionEdit || pageHasSource() || !model.page.blocks.length;
        if (sourceOnly()) {
            const hint = document.createElement('p');
            hint.className = 'inspectorHint';
            hint.textContent = 'This page uses its project HTML file. Restore its generated source to resume visual block editing.';
            settings.append(hint);
            return;
        }
        const block = activeBlocks()[model.selected];
        if (!block) {
            const hint = document.createElement('p');
            hint.className = 'inspectorHint';
            hint.textContent = model.regionEdit ? 'Choose a ' + model.regionEdit.region + ' component from the library.' : 'Select a block to edit its properties.';
            settings.append(hint);
            return;
        }
        const heading = document.createElement('h3');
        heading.textContent = blocks[block.type].label;
        settings.append(heading);
        addBlockSpacingControls(settings,block,remember,() => {
            syncSource(true);
            updatePreview();
        });
        const custom = typeof block.html === 'string';
        if (!custom && block.type === 'footer') {
            const refreshFooter = () => {
                syncSource(true);
                updatePreview();
            };
            editFooterOptions(settings,block,remember,refreshFooter,mailLink,routeUrl('formInbox',{view:'templates'}));
            editFooterGroups(settings,block,model.site.pages,remember,refreshFooter);
        }
        const imageColumns = block.type === 'columns' && block.layout?.startsWith('image-');
        const singleColumn = block.type === 'columns' && (block.layout === 'one-column' || imageColumns);
        const keys = custom ? [] : Object.keys(blocks[block.type].fields).filter(key => {
            if (block.navigation && block.type === 'header') return key === 'heading';
            if (singleColumn && ['secondHeading','secondText'].includes(key)) return false;
            return block.type !== 'columns' || imageColumns || !['image','alt'].includes(key);
        });
        if (custom) {
            const hint = document.createElement('p');
            hint.className = 'inspectorHint';
            hint.textContent = 'Edit this block’s custom markup in the HTML panel.';
            settings.append(hint);
        }
        if (!['divider','spacer'].includes(block.type)) keys.push('align');
        for (const key of keys) {
            const label = document.createElement('label');
            label.className = 'inspectorField';
            const caption = document.createElement('span');
            caption.textContent = (block.type === 'image' && key === 'url') || key === 'image'
                ? (scope === 'account' ? 'HTTPS image URL' : 'Project image path or HTTPS URL') : labels[key];
            if (block.type === 'footer' && key === 'caption') caption.textContent = 'Legal or credit line';
            if (block.type === 'footer' && key === 'image') caption.textContent = 'Brand logo';
            let input;
            if (choices[key]) {
                input = document.createElement('select');
                input.replaceChildren(...Object.entries(choices[key]).map(([value, name]) => new Option(name, value)));
            } else {
                input = document.createElement(['text','secondText','details','sidebarText'].includes(key) ? 'textarea' : 'input');
                input.maxLength = key === 'url' ? 2000 : 4000;
                if (key === 'mapUrl') input.placeholder = 'https://www.openstreetmap.org/export/embed.html?…';
                if (key === 'embedUrl') input.placeholder = {youtubeEmbed:'https://youtu.be/…',instagramEmbed:'https://www.instagram.com/p/…',xEmbed:'https://x.com/…/status/…'}[block.type];
            }
            input.value = block[key];
            input.dataset.property = key;
            input.onfocus = remember;
            input.oninput = () => {
                block[key] = input.value;
                if (key === 'heading') refreshOutline();
                if (key !== 'align') syncSource(true);
                updatePreview(block, key);
            };
            label.append(caption, input);
            settings.append(label);
        }
        if (!custom && block.type === 'header') {
            if (block.headerSource) {
                const hint = document.createElement('p');
                hint.className = 'inspectorHint';
                hint.textContent = 'Custom header HTML takes precedence for its section. Restore generated HTML to apply visual settings there.';
                settings.append(hint);
            }
            addNavigationControls(settings,block,remember,() => {
                syncSource(true);
                updatePreview();
            },{storeImages:copyLibraryImages,projectImages:() => model.site.images ?? {}});
        }
        if (!custom && Object.hasOwn(mediaBlocks,block.type)) {
            addMediaControls(settings,block,remember,() => {
                syncSource(true);
                updatePreview();
            });
        }
        if (!custom && (block.type === 'image' || keys.includes('image'))) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = 'Choose from image library';
            button.onclick = () => {
                showLibrary('builderImagesTab',block);
                if (tools.hidden) byId('toggleExplorer').click();
                byId('builderImagesTab').focus();
            };
            settings.append(button);
            addImageStyleControls(settings,block,remember,() => {
                syncSource(true);
                updatePreview();
            });
        }
        if (!custom && ['form','newsletter'].includes(block.type)) {
            const refresh = () => {
                syncSource(true);
                updatePreview();
            };
            deliveryControls(settings,block,settings.querySelector('[data-property="action"]').closest('label'),remember,refresh,mailLink,routeUrl('formInbox',{view:'templates'}),block.type);
            addFormControls(settings,block,remember,refresh,startDrag,endDrag);
        }
    }
    return { inspect, refreshOutline };
}
