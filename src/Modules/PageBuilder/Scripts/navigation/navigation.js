const modes = new Set(['standard','centered','bold']);
export const navigationModes = {standard:'Split navigation',centered:'Centered navigation',bold:'Framed navigation'};
export const navigationTriggers = {hover:'Hover and click',click:'Click only'};
export const navigationIcons = {ChevronDown:'Chevron',ArrowDown:'Arrow',none:'None'};
export const navigationIconPositions = {right:'Right of label',left:'Left of label'};
export const navigationDropdownLayouts = {standard:'Dropdown',mega:'Mega menu'};
export const navigationSearchModes = {none:'Off',icon:'Expandable search',bar:'Search field'};
export const navigationSearchPositions = {
    'menu-start':'Before menu links','menu-end':'After menu links',
    'menu-custom':'Between menu items',
    'header-start':'Start of header','header-end':'End of header',
};
export const navigationSearchIconSides = {left:'Left',right:'Right'};
export const readFontSize = (value,fallback) => Number.isInteger(value) ? Math.max(10,Math.min(32,value)) : fallback;
export const readMenuSlot = value => Number.isInteger(value) && value >= 0 && value <= 11 ? value : null;
export const ribbonVariants = {
    split:'Split contact bar', centered:'Centered notice', dark:'Dark utility bar', accent:'Accent banner',
    gradient:'Gradient banner', pills:'Pill links', outlined:'Outlined bar', minimal:'Minimal rule',
    stacked:'Stacked details', chips:'Separated links',
};
export const newNavLink = () => ({label:'New link',url:'#details',children:[]});

const text = (value,length) => typeof value === 'string' ? value.slice(0,length) : '';
export const menuSpacing = {
    menuRadius:'Menu radius',menuPaddingBlock:'Menu vertical padding',menuPaddingInline:'Menu horizontal padding',
    dropdownRadius:'Dropdown radius',dropdownPadding:'Dropdown padding',
    itemRadius:'Item radius',itemPaddingBlock:'Item vertical padding',itemPaddingInline:'Item horizontal padding',
};
export const ribbonSpacing = {ribbonRadius:'Ribbon corner radius',ribbonGap:'Space below ribbon',ribbonLinkBorder:'Ribbon link border width'};

export function readNavigation(value, validIcon = () => false) {
    if (!value || !Array.isArray(value.items)) return null;
    const link = item => ({label:text(item?.label,120),url:text(item?.url,2000),...(validIcon(item?.icon) ? {icon:item.icon} : {})});
    return {
        mode:modes.has(value.mode) ? value.mode : 'standard',
        sticky:value.sticky === true,
        trigger:value.trigger === 'click' ? 'click' : 'hover',
        dropdownIcon:typeof value.dropdownIcon === 'string' && Object.hasOwn(navigationIcons,value.dropdownIcon)
            ? value.dropdownIcon : 'ChevronDown',
        dropdownIconPosition:value.dropdownIconPosition === 'left' ? 'left' : 'right',
        brandUrl:text(value.brandUrl,2000),
        logo:text(value.logo,2000),
        logoOnly:value.logoOnly === true,
        ...(Number.isInteger(value.logoHeight) ? {logoHeight:Math.min(120,Math.max(10,value.logoHeight))} : {}),
        search:value.search === 'icon' || value.search === 'bar' ? value.search : 'none',
        searchPosition:Object.hasOwn(navigationSearchPositions,value.searchPosition) ? value.searchPosition : 'menu-end',
        searchSlot:readMenuSlot(value.searchSlot),
        searchIconSide:value.searchIconSide === 'right' ? 'right' : 'left',
        fontSize:readFontSize(value.fontSize,null),
        ribbon:{
            variant:Object.hasOwn(ribbonVariants,value.ribbon?.variant) ? value.ribbon.variant : 'off',
            ribbonFontSize:readFontSize(value.ribbon?.ribbonFontSize,null),
            ...Object.fromEntries(Object.keys(ribbonSpacing).filter(key => Number.isInteger(value.ribbon?.[key]))
                .map(key => [key,Math.min(key === 'ribbonLinkBorder' ? 8 : 96,Math.max(0,value.ribbon[key]))])),
            hideOnScroll:value.ribbon?.hideOnScroll !== false,
            message:text(value.ribbon?.message,240), email:text(value.ribbon?.email,120), phone:text(value.ribbon?.phone,60),
            links:Array.isArray(value.ribbon?.links) ? value.ribbon.links.slice(0,4).map(link) : [],
        },
        action:link(value.action),
        dropdownLayout:value.dropdownLayout === 'mega' ? 'mega' : 'standard',
        spacing:Object.fromEntries(Object.keys(menuSpacing).filter(key => Number.isInteger(value.spacing?.[key]))
            .map(key => [key,Math.min(96,Math.max(0,value.spacing[key]))])),
        items:value.items.slice(0,10).map(item => ({
            ...link(item),image:text(item?.image,2000),imageAlt:text(item?.imageAlt,300),
            ...(Object.hasOwn(navigationDropdownLayouts,item?.dropdownLayout) ? {dropdownLayout:item.dropdownLayout} : {}),
            children:Array.isArray(item?.children) ? item.children.slice(0,8).map(child => ({
                ...link(child),children:Array.isArray(child?.children) ? child.children.slice(0,8).map(link) : [],
            })) : [],
        })),
    };
}

export const starterNavigation = () => ({
    mode:'standard',trigger:'hover',dropdownIcon:'ChevronDown',dropdownIconPosition:'right',dropdownLayout:'standard',brandUrl:'index.html',logo:'',
    action:{label:'Get in touch',url:'contact.html'},
    items:[
        {label:'Home',url:'index.html',children:[]},
        {label:'Explore',url:'',children:[{label:'Services',url:'services.html'},{label:'Pricing',url:'pricing.html'}]},
        {label:'About',url:'about.html',children:[]},
    ],
});

export function startMenus(doc, preview = false) {
    const ribbons = [...doc.querySelectorAll('[data-hide-ribbon]')];
    if (ribbons.length) {
        const view = doc.defaultView;
        let queued = false;
        const update = () => {
            queued = false;
            for (const ribbon of ribbons) {
                const hide = view.scrollY > 80 && !ribbon.contains(doc.activeElement);
                ribbon.toggleAttribute('data-collapsed',hide);
                ribbon.inert = hide;
            }
        };
        view.addEventListener('scroll', () => {
            if (queued) return;
            queued = true;
            view.requestAnimationFrame(update);
        }, {passive:true});
        for (const ribbon of ribbons) ribbon.addEventListener('focusout', () => queueMicrotask(update));
        update();
    }
    const hoverLayout = doc.defaultView.matchMedia('(min-width: 701px)');
    const pages = [...doc.querySelectorAll('[data-site-search-index] a')].map(link => ({
        label:link.textContent, href:link.getAttribute('href'),
        terms:(link.textContent + ' ' + link.dataset.searchTerms).toLowerCase(),
    }));
    for (const [index, header] of [...doc.querySelectorAll('.siteHeader')].entries()) {
        const toggle = header.querySelector('.siteMenuToggle');
        const nav = header.querySelector('.siteNavigation');
        if (!toggle || !nav) continue;
        const search = header.querySelector('.siteSearch');
        const searchToggle = search?.querySelector('[data-search-toggle]');
        const form = search?.querySelector('form');
        const field = form?.querySelector('input');
        const list = search?.querySelector('ul');
        const status = search?.querySelector('[role=status]');
        const closeDropdowns = () => nav.querySelectorAll('details[open]').forEach(item => { item.open = false; });
        function menuOpen(open) {
            toggle.setAttribute('aria-expanded', String(open));
            toggle.setAttribute('aria-label', open ? 'Close navigation menu' : 'Open navigation menu');
            if (!open) {
                closeDropdowns();
                panelOpen(false);
            }
        }
        function panelOpen(open) {
            if (searchToggle) {
                searchToggle.setAttribute('aria-expanded', String(open));
                form.hidden = !open;
            }
            if (open) field.focus();
            else if (list) {
                list.hidden = true;
                status.textContent = '';
            }
        }
        function find() {
            const terms = field.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
            const matches = terms.length ? pages.filter(page => terms.every(term => page.terms.includes(term))).slice(0,8) : [];
            list.replaceChildren(...matches.map(page => {
                const item = doc.createElement('li');
                const link = doc.createElement('a');
                link.href = page.href;
                link.textContent = page.label;
                if (preview) link.addEventListener('click', event => event.preventDefault());
                item.append(link);
                return item;
            }));
            list.hidden = !matches.length;
            status.textContent = !terms.length ? '' : matches.length ? matches.length + (matches.length === 1 ? ' result' : ' results') : 'No pages found.';
        }
        header.dataset.menuReady = '';
        nav.id ||= 'site-navigation-' + (index + 1);
        toggle.setAttribute('aria-controls', nav.id);
        toggle.hidden = false;
        toggle.addEventListener('click', () => menuOpen(toggle.getAttribute('aria-expanded') !== 'true'));
        hoverLayout.addEventListener('change', () => {
            if (!hoverLayout.matches && nav.contains(doc.activeElement)) toggle.focus();
            menuOpen(false);
        });
        nav.addEventListener('click', event => {
            if (event.defaultPrevented || !event.target.closest('a')) return;
            if (!hoverLayout.matches) {
                toggle.focus();
                menuOpen(false);
            } else closeDropdowns();
        });
        doc.addEventListener('click', event => {
            if (!header.contains(event.target)) menuOpen(false);
            else if (search && !search.contains(event.target)) panelOpen(false);
        });
        header.addEventListener('keydown', event => {
            if (event.key !== 'Escape' || event.defaultPrevented) return;
            if (search?.contains(event.target) && (!list.hidden || status.textContent || searchToggle?.getAttribute('aria-expanded') === 'true')) {
                panelOpen(false);
                (searchToggle ?? field).focus();
            } else if (!hoverLayout.matches && toggle.getAttribute('aria-expanded') === 'true') {
                menuOpen(false);
                toggle.focus();
            }
        });
        if (!form) continue;
        search.hidden = false;
        form.id ||= 'site-search-' + (index + 1);
        searchToggle?.setAttribute('aria-controls', form.id);
        searchToggle?.addEventListener('click', () => panelOpen(form.hidden));
        form.addEventListener('submit', event => { event.preventDefault(); find(); });
        field.addEventListener('input', find);
    }
    for (const menu of doc.querySelectorAll('details.siteDropdown')) {
        const summary = menu.querySelector(':scope > summary');
        if (!summary) continue;
        menu.addEventListener('toggle', () => {
            if (!menu.open) {
                for (const child of menu.querySelectorAll('details.siteDropdown[open]')) child.open = false;
                return;
            }
            for (const sibling of menu.parentElement.children) {
                if (sibling !== menu && sibling.matches('details.siteDropdown[open]')) sibling.open = false;
            }
        });
        if (!menu.classList.contains('siteDropdownMega')) {
            const panel = menu.querySelector(':scope > div');
            const place = () => {
                menu.removeAttribute('data-align-end');
                if (!menu.open || !hoverLayout.matches || !panel) return;
                const {left,right} = panel.getBoundingClientRect();
                const rtl = doc.defaultView.getComputedStyle(menu).direction === 'rtl';
                menu.toggleAttribute('data-align-end',rtl ? left < 8 : right > doc.documentElement.clientWidth - 8);
            };
            menu.addEventListener('toggle',place);
            hoverLayout.addEventListener('change',place);
        }
        let openedByHover = false;
        let pointerInside = false;
        let closeTimer;
        const closeHover = () => {
            if (!openedByHover || pointerInside || menu.contains(doc.activeElement)) return;
            menu.open = false;
            openedByHover = false;
        };
        if (menu.classList.contains('dropdown-hover')) {
            menu.addEventListener('pointerenter',event => {
                if (event.pointerType !== 'mouse' || !hoverLayout.matches) return;
                pointerInside = true;
                clearTimeout(closeTimer);
                if (menu.open) return;
                menu.open = true;
                openedByHover = true;
            });
            menu.addEventListener('pointerleave',event => {
                if (event.pointerType !== 'mouse') return;
                pointerInside = false;
                // Allow the pointer to cross the space between a menu label and its panel.
                closeTimer = setTimeout(closeHover,120);
            });
            menu.addEventListener('focusout',() => queueMicrotask(closeHover));
            summary.addEventListener('click',event => {
                // Keep a hover-open menu open when the user clicks to pin it.
                if (menu.open && openedByHover && pointerInside && event.detail > 0) event.preventDefault();
                openedByHover = false;
            });
        }
        menu.addEventListener('keydown',event => {
            if (event.key !== 'Escape' || !menu.open) return;
            menu.open = false;
            openedByHover = false;
            summary.focus();
            event.stopPropagation();
        });
    }
}
