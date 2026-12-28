import { lazyAction } from '../../../Shared/Scripts/lazyAction.js';

export function startProjectNotes() {
    if (document.getElementById('notesPanel')) {
        lazyAction('sidebarNotes', async () => (await import('./notes-editor.js')).prepareNotes());
    }
}
