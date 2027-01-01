import { createElement, X } from 'lucide';

const limit = 50;

export function mountRecipients(form, status) {
    const inputs = [...form.querySelectorAll('.mailChips input')];
    const toggles = form.querySelectorAll('#mailToRow [aria-controls]');
    const validator = document.createElement('input');
    validator.type = 'email';
    const owners = new Map();
    const chips = input => [...input.parentElement.querySelectorAll('button')];
    const changed = input => input.dispatchEvent(new Event('input',{bubbles:true}));

    const copies = [...toggles].map(button => {
        const row = document.getElementById(button.getAttribute('aria-controls'));
        const input = row.querySelector('input');
        const populated = () => !!input.value || chips(input).length > 0;
        function expand(open) {
            button.setAttribute('aria-expanded',String(open));
            row.hidden = !open;
        }
        button.onclick = () => {
            expand(row.hidden || populated());
            if (!row.hidden) input.focus();
        };
        return () => expand(populated());
    });

    function remove(input, chip) {
        owners.delete(chip.value.toLowerCase());
        chip.remove();
        if (!chips(input).length) input.placeholder = input.dataset.placeholder;
        changed(input);
        input.focus();
    }

    function add(input, address) {
        const key = address.toLowerCase();
        validator.value = address;
        if (address.length > 254 || !validator.validity.valid || !address.split('@')[1]?.includes('.')) {
            return 'Enter a valid email address.';
        }
        if (owners.has(key)) return owners.get(key) === input ? '' : 'Use each address in only one of To, Cc or Bcc.';
        if (owners.size >= limit) return 'Use at most ' + limit + ' recipients per message.';
        owners.set(key,input);
        const chip = document.createElement('button');
        chip.type = 'button';
        chip.className = 'compactButton';
        chip.value = address;
        chip.setAttribute('aria-label','Remove ' + address);
        chip.append(address,createElement(X,{'aria-hidden':'true'}));
        chip.onclick = () => remove(input,chip);
        input.before(chip);
        input.placeholder = '';
        return '';
    }

    // Keep incomplete and invalid addresses editable, including in saved drafts.
    function commit(input, partial = false) {
        if (input.value.length > limit * 256) {
            input.setCustomValidity('The recipient list is too long.');
            status.textContent = input.validationMessage;
            return false;
        }
        const parts = input.value.split(',');
        const pending = partial ? parts.pop().trimStart() : '';
        const remaining = [];
        let problem = '';
        for (const part of parts) {
            const address = part.trim();
            if (!address) continue;
            const error = add(input,address);
            if (error) {
                problem ||= error;
                remaining.push(address);
            }
        }
        if (pending) remaining.push(pending);
        input.value = remaining.join(', ');
        input.setCustomValidity(problem);
        if (problem) status.textContent = problem;
        return !problem;
    }

    for (const input of inputs) {
        input.dataset.placeholder = input.placeholder;
        input.parentElement.onclick = event => {
            if (event.target === input.parentElement) input.focus();
        };
        input.addEventListener('input',event => {
            form.elements.namedItem('confirmLive').checked = false;
            // Editing any row can resolve a duplicate or a combined recipient limit.
            for (const field of inputs) {
                if (field.validationMessage === status.textContent) status.textContent = '';
                field.setCustomValidity('');
            }
            if (!event.isComposing && input.value.includes(',')) commit(input,true);
        });
        input.onpaste = event => {
            const text = event.clipboardData.getData('text/plain');
            if (!text) return;
            event.preventDefault();
            input.setRangeText(text.replace(/[\r\n]+/g,','),input.selectionStart,input.selectionEnd,'end');
            changed(input);
            commit(input);
        };
        input.onblur = () => commit(input);
        input.onkeydown = event => {
            if (event.isComposing) return;
            if (event.key === 'Enter') {
                event.preventDefault();
                if (!commit(input)) input.reportValidity();
            } else if (event.key === 'Backspace' && !input.value && !event.repeat) {
                const last = chips(input).at(-1);
                if (last) remove(input,last);
            }
        };
    }

    return {
        reset() {
            owners.clear();
            for (const input of inputs) {
                for (const chip of chips(input)) chip.remove();
                input.placeholder = input.dataset.placeholder;
                commit(input);
            }
            for (const resetRow of copies) resetRow();
        },
        values() {
            return Object.fromEntries(inputs.map(input => [input.name,
                [...chips(input).map(chip => chip.value),input.value.trim()].filter(Boolean).join(', ')]));
        },
        valid() {
            for (const input of inputs) {
                if (!commit(input)) return input.reportValidity();
            }
            const to = form.elements.namedItem('to');
            if (chips(to).length) return true;
            to.setCustomValidity('Add at least one To address.');
            return to.reportValidity();
        },
    };
}
