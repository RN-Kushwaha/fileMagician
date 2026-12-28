import { copyText } from './clipboard.js';
import { downloadCopy } from './download.js';

const backupConfirmation = document.querySelector('[data-backup-confirm]');
const backupContinue = document.querySelector('[data-backup-continue]');
const backupSaved = backupConfirmation?.querySelector('input');
let backupExported = false;
function updateBackupContinue() {
    if (backupContinue) backupContinue.disabled = !backupExported || !backupSaved.checked;
}
if (backupConfirmation && backupContinue) {
    backupConfirmation.hidden = backupContinue.hidden = false;
    updateBackupContinue();
    backupSaved.onchange = updateBackupContinue;
    backupContinue.onclick = () => {
        if (!backupContinue.disabled) location.assign(backupContinue.dataset.backupContinue);
    };
}

document.querySelector('.backupCodesPage [data-backup-tools]')?.removeAttribute('hidden');
document.addEventListener('click', async event => {
    const button = event.target.closest('[data-backup-copy], [data-backup-download]');
    if (!button) return;
    const section = button.closest('[data-backup-content]');
    const field = section.querySelector('#setupBackupCodes');
    const status = section.querySelector('[data-backup-status]');
    if (button.hasAttribute('data-backup-copy')) {
        if (!await copyText(field.value)) {
            field.select();
            status.textContent = 'Clipboard unavailable. Download the text file to continue.';
            return;
        }
        status.textContent = 'Backup codes copied.';
    } else {
        downloadCopy('fileMagician-backup-codes.txt', new Blob([field.value + '\n'], {type:'text/plain;charset=utf-8'}));
        status.textContent = 'Download started.';
    }
    if (section.contains(backupContinue)) {
        backupExported = true;
        updateBackupContinue();
    }
});
