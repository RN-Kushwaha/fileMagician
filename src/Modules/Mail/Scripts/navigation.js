import { byId } from '../../../Shared/Scripts/api.js';
import { mailTemplateFromUrl, routeUrl } from '../../../Shared/Scripts/routes.js';

// Keep just the mounted editor for each section. No message contents go into browser history.
export function mailDetail(panel, toggle, heading, address) {
    panel.dispatchEvent(new CustomEvent('maildetail',{bubbles:true,detail:{toggle,heading,address}}));
}

/** Keep draft fields mounted while the sidebar changes the visible mail view. */
export function startMailNavigation(sidebar, activate) {
    const links = [...sidebar.querySelectorAll('[data-mail-view]')];
    const actions = byId('mailActions');
    const title = byId('workspacePageHeading');
    const refresh = byId('refreshHandler');
    const panel = link => byId(link.getAttribute('aria-controls'));
    const view = link => link.dataset.mailView;
    const root = new URL(routeUrl('mail'), location.href).pathname;
    title.setAttribute('aria-live','polite');
    const back = byId('mailBack');
    const forward = byId('mailForward');
    const details = new Map();
    const conversations = links.find(item => view(item) === 'conversations');
    const folder = byId('mailThreadSearch').elements.namedItem('mailFolder');
    let index = history.state?.mailIndex ?? 0;
    let end = index;
    back.onclick = () => history.back();
    forward.onclick = () => history.forward();

    function record(link, replace = false, detail = details.get(link)) {
        if (!replace) end = ++index;
        history[replace ? 'replaceState' : 'pushState']({
            mailIndex:index, mailFolder:folder.value, detail:detail?.visible ? detail.id : null,
        }, '', detail?.visible && detail.address ? detail.address(link.href) : link.href);
        updateTitle(link);
    }

    function updateTitle(link) {
        back.disabled = index <= 0;
        forward.disabled = index >= end;
        const detail = details.get(link);
        const heading = (detail?.visible && detail.heading) || link.textContent.trim();
        if (title.textContent !== heading) title.textContent = heading;
        document.title = title.textContent + ' · Mail';
    }

    byId('mailBody').addEventListener('maildetail',event => {
        const link = links.find(item => panel(item).contains(event.target));
        if (!link) return;
        const {toggle,heading,address} = event.detail;
        const active = link.hasAttribute('aria-current');
        const returning = active && address && mailTemplateFromUrl() !== null;
        // A pasted editor link needs a library entry. Reload already has one.
        if (returning && !history.state?.detail) record(link,true,null);
        const replace = !toggle || details.get(link)?.visible || (returning && !!history.state?.detail);
        if (toggle) details.set(link,{id:crypto.randomUUID(),toggle,heading,address,visible:true});
        else details.delete(link);
        if (active) record(link,replace);
    });

    byId('mailFolders').onclick = event => {
        const button = event.target.closest('button');
        if (!button) return;
        const detail = details.get(conversations);
        const changed = folder.value !== button.value;
        if (!changed && !detail?.visible && conversations.hasAttribute('aria-current')) return;
        folder.value = button.value;
        if (detail?.visible) {
            detail.visible = false;
            detail.toggle(false,!changed);
        }
        record(conversations);
        show(conversations);
        if (changed) folder.dispatchEvent(new Event('change'));
    };
    folder.addEventListener('change',event => {
        if (event.isTrusted) record(conversations);
    });

    function show(link) {
        for (const item of links) {
            panel(item).hidden = item !== link;
            if (item === link) item.setAttribute('aria-current', 'page');
            else item.removeAttribute('aria-current');
        }
        for (const group of actions.children) group.hidden = group.dataset.mailActions !== view(link);
        byId('mailSite').hidden = view(link) !== 'settings';
        updateTitle(link);
        refresh.href = link.href;
        byId(link.parentElement.getAttribute('aria-labelledby')).setAttribute('aria-expanded','true');
        link.scrollIntoView({block:'nearest', inline:'nearest'});
        byId('mailBody').closest('main').scrollTop = 0;
        activate(view(link));
    }

    function restore() {
        const query = new URLSearchParams(location.search);
        const requested = query.get('view') || (query.get('submission') ? 'history' : 'conversations');
        const match = links.find(item => {
            if (item.hidden) return false;
            if (location.hash) return location.hash === '#' + panel(item).id;
            if (location.pathname === root) return view(item) === (requested === 'defaults' ? 'settings' : requested);
            if (location.pathname === root + '/defaults') return view(item) === 'settings';
            if (view(item) === 'templates' && location.pathname.startsWith(item.pathname + '/')) return true;
            return item.pathname === location.pathname;
        });
        const active = match ?? links[0];
        if (location.hash || !match) history.replaceState(history.state, '', active.href);
        index = history.state?.mailIndex ?? 0;
        end = Math.max(index,end);
        const changed = active === conversations && folder.value !== (history.state?.mailFolder || 'inbox');
        if (changed) {
            folder.value = history.state?.mailFolder || 'inbox';
            folder.dispatchEvent(new Event('change'));
        }
        const detail = details.get(active);
        if (detail) {
            const visible = history.state?.detail === detail.id;
            if (detail.visible !== visible) detail.toggle(visible,!changed);
            detail.visible = visible;
        }
        show(active);
    }

    for (const link of links) {
        link.onclick = event => {
            if (event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            const detail = details.get(link);
            if (detail?.visible && detail.address && link.hasAttribute('aria-current')) {
                detail.visible = false;
                detail.toggle(false);
                record(link);
            } else if (location.href !== link.href) {
                // Resuming a draft should still let Back open the template library.
                if (view(link) === 'templates' && details.get(link)?.visible) record(link,false,null);
                record(link);
            }
            show(link);
        };
    }
    const nav = sidebar.querySelector('nav');
    new ResizeObserver(() => {
        if (nav.scrollWidth > nav.clientWidth) {
            nav.querySelector('[aria-current]')?.scrollIntoView({block:'nearest',inline:'center'});
        }
    }).observe(nav);
    window.addEventListener('popstate', restore);
    restore();
}
