// Show the effective sender before a test or reply, including inherited defaults.
export function senderOptions(form,settings) {
    const select = form.elements.namedItem('reference');
    const confirm = form.elements.namedItem('confirmLive');
    const submit = form.querySelector('button.primary');
    const current = select.value;
    const mode = id => {
        const item = settings.connections[id];
        if (item?.mode === 'disabled' || id && !item) return 'Disabled';
        if (settings.environment === 'local' || item?.mode === 'capture') return 'Capture';
        return item ? 'Live ' + item.mode : 'Disabled';
    };
    const label = id => {
        const item = settings.connections[id];
        return [mode(id),item?.name,item?.from].filter(Boolean).join(' · ');
    };
    const fallback = settings[settings.environment];
    select.replaceChildren(new Option('Site default · ' + label(fallback),''),
        ...Object.keys(settings.connections).map(id => new Option(label(id),id)));
    select.value = Object.hasOwn(settings.connections,current) ? current : '';
    select.onchange = () => {
        const delivery = mode(select.value || fallback);
        const live = delivery.startsWith('Live');
        confirm.checked = false;
        confirm.required = live;
        confirm.closest('label').hidden = !live;
        submit.disabled = delivery === 'Disabled';
        const scheduled = form.elements.namedItem('scheduled')?.value;
        (submit.querySelector('span') || submit).textContent = scheduled ? 'Schedule message' :
            (delivery === 'Capture' ? 'Capture ' : 'Send ') + (form.id === 'emailTemplateTest' ? 'test' : 'message');
    };
    select.onchange();
    const scheduled = form.elements.namedItem('scheduled');
    if (scheduled) scheduled.onchange = select.onchange;
    form.elements.namedItem('to').oninput = () => { confirm.checked = false; };
}
