export function readDelivery(value) {
    return {
        connection:typeof value?.connection === 'string' && /^[a-z][a-z0-9-]{0,39}$/.test(value.connection) ? value.connection : '',
        mode:value?.mode === 'php' ? 'php' : 'external',
        success:typeof value?.success === 'string' ? value.success.slice(0,300) : '',
    };
}

export function deliveryAttributes(delivery,kind,escape) {
    if (delivery?.mode !== 'php') return '';
    return ' data-fm-inbox="' + kind + '" data-success="' + escape(delivery.success || '') + '" data-fm-connection="' + escape(delivery.connection || '') + '"';
}

export function deliveryControls(parent,model,external,remember,changed,mailUrl) {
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
    ref.onfocus = remember;
    ref.oninput = () => {
        delivery.connection = ref.value.trim();
        model.delivery = delivery;
        changed();
    };
    const mail = document.createElement('a');
    mail.textContent = 'Open Mail settings';
    mail.href = mailUrl;
    mail.target = '_blank';
    mail.rel = 'noopener';
    const catcher = mail.cloneNode();
    catcher.textContent = 'Open Mail Catcher';
    catcher.href = mailUrl + '#mailCatcher';
    group.append(mail,catcher);
    const hint = document.createElement('p');
    hint.className = 'inspectorHint';
    group.append(hint);
    function update() {
        const php = mode.value === 'php';
        external.hidden = php;
        success.hidden = connection.hidden = mail.hidden = catcher.hidden = !php;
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
                if (response.ok) HTMLFormElement.prototype.reset.call(form);
            } catch {
                status.textContent = 'Could not confirm receipt. Please try again later.';
            } finally {
                if (button) button.disabled = false;
                pending = false;
            }
        });
    }
}
