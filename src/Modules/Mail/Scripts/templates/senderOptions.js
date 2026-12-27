// Show the effective sender before a test or reply, including inherited defaults.
export function senderOptions(form,settings) {
    const select = form.elements.namedItem('reference');
    const confirm = form.elements.namedItem('confirmLive');
    const current = select.value;
    const label = id => {
        const item = settings.connections[id];
        const mode = item?.mode === 'disabled' ? 'Disabled' : settings.environment === 'local' || item?.mode === 'capture'
            ? 'Capture' : item ? 'Live ' + item.mode : 'Disabled';
        return [mode,item?.name,item?.from].filter(Boolean).join(' · ');
    };
    select.replaceChildren(new Option('Site default · ' + label(settings[settings.environment]),''),
        ...Object.keys(settings.connections).map(id => new Option(label(id),id)));
    select.value = Object.hasOwn(settings.connections,current) ? current : '';
    confirm.checked = false;
    select.onchange = () => { confirm.checked = false; };
    form.elements.namedItem('to').oninput = () => { confirm.checked = false; };
}
