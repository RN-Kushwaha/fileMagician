import { assetUrl } from '../../../Shared/Scripts/routes.js';
import { languages, snippets } from './languages.js';

let aceLoading;
export function loadAce() {
    if (aceLoading) return aceLoading;
    const script = document.createElement('script');
    script.src = assetUrl('js/ace.js');
    aceLoading = new Promise((resolve, reject) => {
        script.onload = resolve;
        script.onerror = () => reject(new Error('Could not load the code editor. Try opening the file again.'));
        document.head.append(script);
    }).then(() => {
        const runtime = window.ace;
        if (!runtime) throw new Error('Could not start the code editor.');
        // Use the same versioned directory for language packs and validation workers.
        const basePath = new URL('.', script.src).href.replace(/\/$/, '');
        runtime.config.set('basePath', basePath);
        runtime.config.set('workerPath', basePath);
        for (const [group, entries] of Object.entries(languages)) {
            const url = basePath + '/ace-' + group + '.js';
            for (const mode of Object.keys(entries)) {
                runtime.config.setModuleUrl('ace/mode/' + mode, url);
                if (snippets.includes(mode)) runtime.config.setModuleUrl('ace/snippets/' + mode, url);
            }
        }
        return runtime;
    }).catch(error => {
        script.remove();
        aceLoading = undefined;
        throw error;
    });
    return aceLoading;
}
