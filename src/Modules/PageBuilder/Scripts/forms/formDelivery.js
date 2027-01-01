import { editFormActions, editNewsletter, readActions, readNewsletter, readThanks } from './formActions.js';

export function readDelivery(value) {
    return {
        actions:readActions(value?.actions),
        newsletter:readNewsletter(value?.newsletter),
        thanks:readThanks(value?.thanks),
        connection:typeof value?.connection === 'string' && /^[a-z][a-z0-9-]{0,39}$/.test(value.connection) ? value.connection : '',
        mode:value?.mode === 'php' ? 'php' : 'external',
        success:typeof value?.success === 'string' ? value.success.slice(0,300) : '',
    };
}

export function deliveryAttributes(delivery,kind,escape) {
    if (delivery?.mode !== 'php') return '';
    return ' data-fm-inbox="' + kind + '" data-success="' + escape(delivery.success || '') + '" data-fm-connection="' + escape(delivery.connection || '') + '" data-fm-thanks="' + escape(readThanks(delivery.thanks))
        + '" data-fm-newsletter="' + escape(JSON.stringify(readNewsletter(delivery.newsletter)))
        + '" data-fm-actions="' + escape(JSON.stringify(readActions(delivery.actions))) + '"';
}

export function deliveryControls(parent,model,external,remember,changed,mailUrl,templateUrl,kind) {
    const delivery = readDelivery(model.delivery);
    const group = document.createElement('div');
    group.className = 'builderDelivery';
    const mode = document.createElement('select');
    mode.append(new Option('PHP inbox on my host','php'),new Option('External URL','external'));
    mode.value = delivery.mode;
    function label(text,field) {
        const wrapper = document.createElement('label');
        wrapper.className = 'inspectorField';
        const span = document.createElement('span');
        span.textContent = text;
        wrapper.append(span,field);
        group.append(wrapper);
        return wrapper;
    }
    label('Send submissions to',mode);
    group.append(external);
    const message = document.createElement('input');
    message.maxLength = 300;
    message.value = delivery.success;
    message.placeholder = 'Thank you. Your submission has been received.';
    const success = label('Success message',message);
    const ref = document.createElement('input');
    ref.maxLength = 40;
    ref.value = delivery.connection;
    ref.placeholder = 'Site default';
    const connection = label('Mail connection reference',ref);
    const suggestions = {};
    const loadConnections = document.createElement('button');
    for (const key of ['field','when','connection']) {
        const options = document.createElement('datalist');
        options.id = 'form-' + crypto.randomUUID();
        suggestions[key] = options.id;
        group.append(options);
        if (key === 'connection') {
            ref.setAttribute('list',options.id);
            const load = loadConnections;
            load.type = 'button';
            load.textContent = 'Load mail connections';
            load.onclick = async () => {
                load.disabled = true;
                try {
                    const url = new URL(templateUrl,location.href);
                    url.searchParams.set('senders','1');
                    const response = await fetch(url,{headers:{Accept:'application/json'}});
                    if (!response.ok || response.redirected) throw new Error();
                    const {connections} = await response.json();
                    options.replaceChildren(...connections.map(item => new Option(item.name + ' · ' + item.mode,item.reference)));
                    hint.textContent = connections.length ? 'Choose a reference in any connection field.' : 'No saved connections. You can enter a deployment reference.';
                    ref.focus();
                } catch { hint.textContent = 'Could not load saved connections.'; }
                finally { load.disabled = false; }
            };
            group.append(load);
        } else {
            const fields = model.formFields ?? [{name:model.signupName || 'email',label:'Email',type:'email'}];
            for (const item of fields) {
                if (key === 'when' || item.type === 'email') options.append(new Option(item.label,item.name));
            }
        }
    }
    const thanks = document.createElement('input');
    thanks.maxLength = 240;
    thanks.placeholder = 'thanks.html';
    thanks.value = delivery.thanks;
    thanks.onfocus = remember;
    thanks.oninput = () => { delivery.thanks = thanks.value.trim(); model.delivery = delivery; changed(); };
    const thanksLabel = label('Thank-you page (optional)',thanks);
    ref.onfocus = remember;
    ref.oninput = () => {
        delivery.connection = ref.value.trim();
        model.delivery = delivery;
        changed();
    };
    const mail = document.createElement('a');
    mail.textContent = 'Open Mail settings';
    mail.href = mailUrl('connections');
    mail.target = '_blank';
    mail.rel = 'noopener';
    const catcher = mail.cloneNode();
    catcher.textContent = 'Open Mail Catcher';
    catcher.href = mailUrl('catcher');
    group.append(mail,catcher);
    const hint = document.createElement('p');
    hint.className = 'inspectorHint';
    group.append(hint);
    const newsletter = kind === 'newsletter' ? editNewsletter(group,delivery,remember,() => {
        model.delivery = delivery;
        changed();
    },templateUrl,suggestions) : null;
    const actions = editFormActions(group,delivery,remember,() => { model.delivery = delivery; changed(); },mailUrl,templateUrl,suggestions);
    function update() {
        const php = mode.value === 'php';
        external.hidden = php;
        loadConnections.hidden = !php;
        if (newsletter) newsletter.hidden = !php;
        success.hidden = connection.hidden = mail.hidden = catcher.hidden = actions.hidden = thanksLabel.hidden = !php;
        hint.textContent = php
            ? 'Upload forms.php with your site. Open Form inbox in fileMagician on that host to read submissions. Preview never submits. Mail settings can enable a local intake test.'
            : 'Enter a URL to enable POST on the exported site. Leave it blank to disable submissions.';
    }
    mode.onchange = () => {
        remember();
        delivery.mode = mode.value;
        model.delivery = delivery;
        update();
        changed();
    };
    message.onfocus = remember;
    message.oninput = () => {
        delivery.success = message.value;
        model.delivery = delivery;
        changed();
    };
    update();
    parent.append(group);
}

// Serialized into site.js. Keep all dependencies inside the function.
export function startForms(doc,preview = false) {
    for (const form of doc.querySelectorAll('form.contactForm,form[data-fm-inbox]')) {
        const conditions = Element.prototype.querySelectorAll.call(form,'.formFieldSlot[data-when]');
        function sync() {
            if (!conditions.length) return;
            const data = new doc.defaultView.FormData(form);
            for (const slot of conditions) {
                slot.hidden = data.get(slot.dataset.when) !== slot.dataset.equals;
                for (const input of slot.querySelectorAll('input,select,textarea')) {
                    input.disabled = slot.hidden;
                    input.required = !slot.hidden && slot.hasAttribute('data-required');
                }
            }
        }
        EventTarget.prototype.addEventListener.call(form,'change',sync);
        EventTarget.prototype.addEventListener.call(form,'reset',() => queueMicrotask(sync));
        sync();
        const action = Element.prototype.getAttribute.call(form,'action');
        if (preview || !Element.prototype.hasAttribute.call(form,'data-fm-inbox') || !/^forms\.php\?form=[a-z0-9-]+$/.test(action)) continue;
        const status = doc.createElement('p');
        status.setAttribute('role','status');
        status.hidden = true;
        Element.prototype.append.call(form,status);
        const button = Element.prototype.querySelector.call(form,'button[type=submit]');
        let pending = false;
        EventTarget.prototype.addEventListener.call(form,'submit',async event => {
            event.preventDefault();
            if (pending) return;
            pending = true;
            if (button) button.disabled = true;
            status.hidden = false;
            status.textContent = 'Sending…';
            try {
                const response = await fetch(action,{method:'POST',headers:{Accept:'application/json'},
                    body:new URLSearchParams(new FormData(form)),redirect:'error',mode:'same-origin'});
                const result = await response.json();
                if (!result.message) throw new Error();
                status.textContent = result.message;
                if (response.ok) {
                    HTMLFormElement.prototype.reset.call(form);
                    if (typeof result.receipt === 'string' && result.receipt) {
                        const download = doc.createElement('a');
                        download.textContent = 'Download receipt';
                        download.download = 'submission-receipt.txt';
                        download.href = 'data:text/plain;charset=utf-8,' + encodeURIComponent(result.receipt);
                        status.append(' ',download);
                    }
                    if (typeof result.thanks === 'string' && /^(?:[a-zA-Z0-9_-]+\/)*[a-zA-Z0-9_-]+\.html$/.test(result.thanks)) {
                        if (result.receipt) {
                            const next = doc.createElement('a');
                            next.textContent = 'Continue';
                            next.href = result.thanks;
                            status.append(' ',next);
                        } else doc.defaultView.location.assign(result.thanks);
                    }
                }
            } catch {
                status.textContent = 'Could not confirm receipt. Please try again later.';
            } finally {
                if (button) button.disabled = false;
                pending = false;
            }
        });
    }
}
