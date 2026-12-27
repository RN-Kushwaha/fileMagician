/** Offer the same workspace path choices and link copying in every file menu. */
import { HardDrive, Route, createElement } from 'lucide';
import { copyText } from '../../../Shared/Scripts/clipboard.js';
import { routeUrl } from '../../../Shared/Scripts/routes.js';

const { workspaceRoot, pathSeparator } = document.body.dataset;

function fullPath(path) {
    if (path === '/') return workspaceRoot;
    const prefix = workspaceRoot.endsWith(pathSeparator) ? workspaceRoot : workspaceRoot + pathSeparator;
    return prefix + path.replaceAll('/', pathSeparator);
}

export function copyPathActions(getPaths) {
    const actions = document.createDocumentFragment();
    for (const [label, icon, absolute] of [['Copy relative path', Route, false], ['Copy full path', HardDrive, true]]) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'copyPathAction';
        button.append(createElement(icon, {'aria-hidden':'true'}), label);
        if (absolute && !workspaceRoot) button.disabled = true;
        button.onclick = () => {
            const paths = getPaths();
            button.closest('[popover]')?.hidePopover();
            if (paths.length) copyText((absolute ? paths.map(fullPath) : paths).join('\n'),
                paths.length === 1 ? 'Path copied.' : 'Paths copied.');
        };
        actions.append(button);
    }
    return actions;
}

export function copyLinks(paths) {
    const links = paths.map(path => {
        const route = routeUrl('manager', path === '/' ? {} : {open:path});
        return new URL(route, location.origin + document.body.dataset.routeBase).href;
    });
    return copyText(links.join('\n'), links.length === 1 ? 'Link copied.' : 'Links copied.');
}
