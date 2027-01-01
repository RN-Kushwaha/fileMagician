import { createElement } from 'lucide';

export function iconButton(label, icon, action = null) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'iconButton';
    button.title = label;
    button.setAttribute('aria-label',label);
    button.append(createElement(icon,{'aria-hidden':'true'}));
    button.onclick = action;
    return button;
}
