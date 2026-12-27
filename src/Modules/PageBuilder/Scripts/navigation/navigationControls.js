import { ArrowDown, ArrowUp, createElement, Link2, ListPlus, Plus, Trash2, Upload } from 'lucide';
import { confirmRemoval } from '../../../../Shared/Scripts/panels.js';
import { logoFile } from '../projects/projectImages.js';
import { libraryItems, sampleLogos } from '../../../MediaLibrary/Scripts/mediaLibrary.js';
import { navigationDropdownLayouts, navigationIconPositions, navigationIcons, navigationModes, navigationSearchIconSides, navigationSearchModes, navigationSearchPositions, navigationTriggers,
    menuSpacing, newNavLink, readNavigation, ribbonSpacing, ribbonVariants, starterNavigation } from './navigation.js';

export function addNavigationControls(parent,block,remember,changed,{storeImages,projectImages}) {
    const container = document.createElement('details');
    container.className = 'builderSettingsGroup';
    const heading = document.createElement('summary');
    heading.textContent = 'Navigation menu';
    const body = document.createElement('div');
    container.append(heading,body);
    parent.append(container);
    container.open = true;

    function button(label,handler,icon) {
        const control = document.createElement('button');
        control.type = 'button';
        if (icon) {
            control.className = 'iconButton builderNavAction';
            control.title = label;
            control.setAttribute('aria-label',label);
            control.append(createElement(icon,{'aria-hidden':'true'}));
        } else control.textContent = label;
        control.onclick = handler;
        return control;
    }
    function group(title,open = false) {
        const section = document.createElement('details');
        section.className = 'builderSettingsGroup';
        section.open = open;
        const summary = document.createElement('summary');
        summary.textContent = title;
        section.append(summary);
        body.append(section);
        return section;
    }
    function field(group,label,target,key,choices = null,inlineKey = '',updated = changed) {
        const wrapper = document.createElement('label');
        wrapper.className = 'inspectorField';
        const caption = document.createElement('span');
        caption.textContent = label;
        const input = document.createElement(choices ? 'select' : 'input');
        if (choices) input.append(...Object.entries(choices).map(([value,name]) => new Option(name,value)));
        else if (['fontSize','ribbonFontSize','logoHeight'].includes(key)) {
            Object.assign(input,{type:'number',min:10,max:key === 'logoHeight' ? 120 : 32,placeholder:'Default'});
        } else if (Object.hasOwn(menuSpacing,key) || Object.hasOwn(ribbonSpacing,key)) {
            Object.assign(input,{type:'number',min:0,max:key === 'ribbonLinkBorder' ? 8 : 96,placeholder:key === 'ribbonGap' ? '0' : 'Default'});
        }
        else input.maxLength = key === 'label' ? 120 : 2000;
        if (inlineKey) input.dataset.property = inlineKey;
        input.value = target[key] ?? '';
        input.onfocus = remember;
        input.oninput = () => {
            if (!input.validity.valid) return;
            if (input.type !== 'number') target[key] = input.value;
            else if (input.value === '') delete target[key];
            else target[key] = input.valueAsNumber;
            updated();
        };
        wrapper.append(caption,input);
        group.append(wrapper);
        return input;
    }
    function render(open = 0) {
        body.replaceChildren();
        const config = block.navigation ?? legacyNavigation(block);
        const commit = () => {
            block.navigation = config;
            changed();
        };
        const brand = group('Brand and logo',true);
        brand.dataset.brandSettings = '';
        field(brand,'Brand link',config,'brandUrl',null,'',commit);
        const logoPath = field(brand,'Logo image path or URL',config,'logo',null,'',commit);
        field(brand,'Logo height (px)',config,'logoHeight',null,'',commit);
        const logos = document.createElement('div');
        logos.className = 'builderSampleLogos';
        logos.setAttribute('role','group');
        logos.setAttribute('aria-label','Sample logos');
        const logoOnly = document.createElement('input');
        logoOnly.type = 'checkbox';
        logoOnly.checked = config.logoOnly === true;
        logoOnly.onchange = () => { remember(); config.logoOnly = logoOnly.checked; commit(); };
        const logoLabel = document.createElement('label');
        logoLabel.className = 'inspectorCheck';
        logoLabel.append(logoOnly,'Show logo without the brand text');
        const clear = button('Remove logo',() => chooseLogo(''),Trash2);
        const media = document.createElement('select');
        media.setAttribute('aria-label','Choose a library logo');
        media.append(new Option('Choose a library logo',''),...libraryItems.filter(item => !item.video)
            .map(item => new Option(item.name + ' · ' + item.category,item.value)));
        media.onchange = () => { if (media.value) chooseLogo(media.value); };
        function syncLogos() {
            media.value = libraryItems.some(item => item.value === config.logo) ? config.logo : '';
            for (const choice of logos.children) choice.setAttribute('aria-pressed',String(choice.dataset.logo === config.logo));
            clear.disabled = logoOnly.disabled = !config.logo;
        }
        function chooseLogo(path,assets) {
            if (config.logo === path) return;
            remember();
            if (!storeImages(assets)) return;
            config.logo = logoPath.value = path;
            syncLogos();
            commit();
        }
        for (const {value,name,src} of sampleLogos) {
            const choice = button('Use ' + name + ' sample logo',() => chooseLogo(value));
            choice.dataset.logo = value;
            choice.setAttribute('aria-label',choice.textContent);
            choice.title = choice.textContent;
            const image = document.createElement('img');
            image.src = src;
            image.alt = '';
            const label = document.createElement('span');
            label.textContent = name;
            choice.replaceChildren(image,label);
            logos.append(choice);
        }
        const upload = document.createElement('input');
        upload.type = 'file';
        upload.accept = 'image/png,image/jpeg,image/webp,image/gif';
        upload.setAttribute('aria-label','Upload brand logo');
        upload.hidden = true;
        const uploadButton = button('Upload logo',() => upload.click(),Upload);
        const message = document.createElement('p');
        message.className = 'inspectorHint';
        message.setAttribute('role','status');
        upload.onchange = async () => {
            const file = upload.files[0];
            upload.value = '';
            if (!file) return;
            uploadButton.disabled = true;
            message.textContent = '';
            try {
                const {path,data} = await logoFile(file);
                if (brand.isConnected) chooseLogo(path,{[path]:data});
            } catch (error) {
                message.textContent = error.message;
            } finally {
                uploadButton.disabled = false;
            }
        };
        brand.append(uploadButton,upload,media,logos,logoLabel,clear,message);
        const used = Object.keys(projectImages());
        if (used.length) {
            const existing = document.createElement('select');
            existing.setAttribute('aria-label','Choose a project image for the logo');
            existing.append(new Option('Choose a project image',''),...used.map(path => new Option(path,path)));
            existing.onchange = () => { if (existing.value) chooseLogo(existing.value); };
            uploadButton.before(existing);
        }
        logoPath.addEventListener('input',syncLogos);
        syncLogos();

        const menu = group('Menu settings',true);
        const sticky = document.createElement('input');
        sticky.type = 'checkbox';
        sticky.checked = config.sticky;
        sticky.dataset.stickyHeader = '';
        const stickyLabel = document.createElement('label');
        stickyLabel.className = 'inspectorCheck';
        stickyLabel.append(sticky,'Sticky header');
        sticky.onchange = () => {
            remember();
            const wasLegacy = !block.navigation;
            config.sticky = sticky.checked;
            commit();
            if (wasLegacy) {
                render();
                body.querySelector('[data-sticky-header]').focus();
            }
        };
        menu.append(stickyLabel);
        if (!block.navigation) {
            menu.append(button('Customize menu',() => { remember(); commit(); render(); }));
            return;
        }
        field(menu,'Menu layout',config,'mode',navigationModes);
        field(menu,'Open dropdowns',config,'trigger',navigationTriggers);
        field(menu,'Default dropdown layout',config,'dropdownLayout',navigationDropdownLayouts);
        field(menu,'Dropdown icon',config,'dropdownIcon',navigationIcons);
        field(menu,'Dropdown icon position',config,'dropdownIconPosition',navigationIconPositions);
        const search = field(menu,'Menu search',config,'search',navigationSearchModes);
        const position = field(menu,'Search position',config,'searchPosition',navigationSearchPositions);
        position.querySelector('[value="menu-custom"]').hidden = true;
        position.addEventListener('input',() => { config.searchSlot = null; changed(); });
        const iconSide = field(menu,'Search icon side',config,'searchIconSide',navigationSearchIconSides);
        position.dataset.searchPositionControl = '';
        const syncSearch = () => {
            position.parentElement.hidden = iconSide.parentElement.hidden = search.value === 'none';
        };
        syncSearch();
        search.addEventListener('input',syncSearch);
        field(menu,'Menu font size (px)',config,'fontSize');
        const ribbon = config.ribbon ??= {variant:'off',hideOnScroll:true,links:[]};
        const top = group('Top ribbon',ribbon.variant !== 'off');
        const variant = field(top,'Ribbon style',ribbon,'variant',{off:'Off',...ribbonVariants});
        const options = document.createElement('div');
        options.hidden = ribbon.variant === 'off';
        top.append(options);
        variant.addEventListener('input',() => { options.hidden = variant.value === 'off'; });
        field(options,'Message',ribbon,'message',null,'ribbon-message').maxLength = 240;
        field(options,'Top bar font size (px)',ribbon,'ribbonFontSize');
        field(options,'Contact email',ribbon,'email',null,'ribbon-email').maxLength = 120;
        field(options,'Contact phone',ribbon,'phone',null,'ribbon-phone').maxLength = 60;
        const ribbonSizes = document.createElement('div');
        ribbonSizes.className = 'inspectorSettings builderColors';
        for (const [key,label] of Object.entries(ribbonSpacing)) {
            if (block.layout !== 'topbar' || key !== 'ribbonRadius') field(ribbonSizes,label + ' (px)',ribbon,key);
        }
        options.append(ribbonSizes);
        const auto = document.createElement('input');
        auto.type = 'checkbox';
        auto.checked = ribbon.hideOnScroll;
        const hide = document.createElement('label');
        hide.className = 'inspectorCheck';
        hide.append(auto,'Hide ribbon after scrolling');
        auto.onchange = () => { remember(); ribbon.hideOnScroll = auto.checked; changed(); };
        options.append(hide);
        const links = document.createElement('div');
        options.append(links);
        function ribbonLinks() {
            links.replaceChildren();
            for (const [index,item] of ribbon.links.entries()) {
                const row = document.createElement('div');
                row.className = 'builderMenuChild';
                field(row,'Link label',item,'label',null,'ribbon-link-' + index);
                field(row,'Link URL',item,'url');
                row.append(button('Remove ribbon link',async event => {
                    const trigger = event.currentTarget;
                    if (!await confirmRemoval('Remove ribbon link',trigger) || !row.isConnected) return;
                    remember(); ribbon.links.splice(index,1); ribbonLinks(); changed();
                },Trash2));
                links.append(row);
            }
            const add = button('Add ribbon link',() => { remember(); ribbon.links.push({label:'New link',url:'#details'}); ribbonLinks(); changed(); },Plus);
            add.disabled = ribbon.links.length >= 4;
            links.append(add);
        }
        ribbonLinks();
        const appearance = group('Menu spacing and corners');
        const sizes = document.createElement('div');
        sizes.className = 'inspectorSettings builderColors';
        appearance.append(sizes);
        const spacing = config.spacing ??= {};
        for (const [key,label] of Object.entries(menuSpacing)) field(sizes,label + ' (px)',spacing,key);
        const action = group('Menu action');
        field(action,'Action label',config.action,'label',null,'menu-action');
        field(action,'Action link',config.action,'url');
        const items = group('Menu items',true);
        for (const [index,item] of config.items.entries()) {
            const group = document.createElement('details');
            group.className = 'builderSettingsGroup';
            group.open = index === open;
            const name = document.createElement('summary');
            name.textContent = item.label || 'Menu item ' + (index + 1);
            const inlineKey = 'menu-' + index;
            name.dataset.menuLabel = inlineKey;
            group.append(name);
            const label = field(group,'Menu label',item,'label',null,inlineKey);
            label.addEventListener('input',() => { name.textContent = item.label || 'Menu item ' + (index + 1); });
            field(group,'Menu link',item,'url');
            const itemLayout = field(group,'Dropdown layout',item,'dropdownLayout',{'':'Use menu default',...navigationDropdownLayouts});
            const image = field(group,'Dropdown image path or URL',item,'image');
            const syncLayout = () => { itemLayout.parentElement.hidden = !item.children.length && !item.image; };
            syncLayout();
            image.addEventListener('input',syncLayout);
            field(group,'Dropdown image alt text',item,'imageAlt');
            for (const [childIndex,child] of item.children.entries()) {
                const row = document.createElement('div');
                row.className = 'builderMenuChild';
                field(row,'Dropdown label',child,'label',null,inlineKey + '-' + childIndex);
                field(row,'Dropdown link',child,'url');
                const remove = button('Remove dropdown link',async () => {
                    if (!await confirmRemoval('Remove link', remove) || !group.isConnected) return;
                    remember();
                    item.children.splice(childIndex,1);
                    render(index);
                    changed();
                },Trash2);
                row.append(remove);
                for (const [linkIndex,link] of (child.children ?? []).entries()) {
                    const nested = document.createElement('div');
                    nested.className = 'builderMenuChild';
                    field(nested,'Nested link label',link,'label',null,inlineKey + '-' + childIndex + '-' + linkIndex);
                    field(nested,'Nested link URL',link,'url');
                    const discard = button('Remove nested link',async () => {
                        if (!await confirmRemoval('Remove link', discard) || !group.isConnected) return;
                        remember();
                        child.children.splice(linkIndex,1);
                        render(index);
                        changed();
                    },Trash2);
                    nested.append(discard);
                    row.append(nested);
                }
                const addNested = button('Add nested link',() => {
                    remember();
                    (child.children ??= []).push({label:'New link',url:'#details'});
                    render(index);
                    changed();
                },Link2);
                addNested.disabled = (child.children?.length ?? 0) >= 8;
                row.append(addNested);
                group.append(row);
            }
            const add = button('Add dropdown link',() => {
                remember();
                item.children.push({label:'New link',url:'#details'});
                render(index);
                changed();
            },ListPlus);
            add.disabled = item.children.length >= 8;
            const commands = document.createElement('div');
            commands.className = 'compactToolbar builderPageCommands';
            for (const [name,offset,icon] of [['Move up',-1,ArrowUp],['Move down',1,ArrowDown]]) {
                const move = button(name,() => {
                    remember();
                    [config.items[index],config.items[index + offset]] = [config.items[index + offset],item];
                    render(index + offset);
                    changed();
                },icon);
                move.disabled = !config.items[index + offset];
                commands.append(move);
            }
            const remove = button('Remove item',async () => {
                if (!await confirmRemoval('Remove item', remove) || !group.isConnected) return;
                remember();
                config.items.splice(index,1);
                render(Math.max(0,index - 1));
                changed();
            },Trash2);
            commands.append(add,remove);
            group.append(commands);
            items.append(group);
        }
        const add = button('Add menu item',() => {
            remember();
            config.items.push(newNavLink());
            render(config.items.length - 1);
            changed();
        },Plus);
        add.disabled = config.items.length >= 10;
        items.append(add);
    }
    render();
}

function legacyNavigation(block) {
    const config = starterNavigation();
    config.items = [[block.button,block.url],[block.secondButton,block.secondUrl],[block.thirdButton,block.thirdUrl]]
        .filter(([label,url]) => label && url).map(([label,url]) => ({label,url,children:[]}));
    config.action = {label:'',url:''};
    return readNavigation(config);
}
