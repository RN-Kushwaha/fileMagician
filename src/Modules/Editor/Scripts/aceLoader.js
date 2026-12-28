import scripts from 'virtual:ace-assets';
import { languages, snippets } from './languages.js';

let aceLoading;
export function loadAce() {
    if (aceLoading) return aceLoading;
    const script = document.createElement('script');
    const url = file => new URL(file, import.meta.url).href;
    script.src = url(scripts.core);
    aceLoading = new Promise((resolve, reject) => {
        script.onload = resolve;
        script.onerror = () => reject(new Error('Could not load the code editor. Try opening the file again.'));
        document.head.append(script);
    }).then(() => {
        const runtime = window.ace;
        if (!runtime) throw new Error('Could not start the code editor.');
        // Ace resolves classic scripts by convention unless given their fingerprinted URLs.
        const basePath = new URL('.', script.src).href.replace(/\/$/, '');
        runtime.config.set('basePath', basePath);
        runtime.config.set('workerPath', basePath);
        runtime.config.setModuleUrl('ace/ext/prompt', url(scripts.prompt));
        for (const [mode, file] of Object.entries(scripts.workers)) {
            runtime.config.setModuleUrl('ace/mode/' + mode + '_worker', url(file));
        }
        for (const [group, entries] of Object.entries(languages)) {
            const bundle = url(scripts.modes[group]);
            for (const mode of Object.keys(entries)) {
                runtime.config.setModuleUrl('ace/mode/' + mode, bundle);
                if (snippets.includes(mode)) runtime.config.setModuleUrl('ace/snippets/' + mode, bundle);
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
