/** Load and validate the same editor settings in the workspace and Settings page. */
const defaults = {
    theme: 'auto', font_size: '14px', wrap_text: false, soft_tab: true,
    soft_tab_size: 4, show_invisible: false, show_gutter: true, show_indent: true
};

export function editorPreferences(server = {}, preferLocal = false) {
    return Object.fromEntries(Object.entries(defaults).map(([name, fallback]) => {
        let value = server?.[name];
        if (preferLocal || value === undefined) {
            try { value = localStorage.getItem('editor.' + name) ?? value; }
            catch { /* Use the default when browser storage is unavailable. */ }
        }
        if (typeof fallback === 'boolean') value = value === 'true' ? true : value === 'false' ? false : fallback;
        else if (name === 'theme') value = ['auto','eclipse','monokai','textmate'].includes(value) ? value : fallback;
        else if (name === 'font_size') value = /^(1[0-8]|20|22|25|30)px$/.test(value) ? value : fallback;
        else value = /^([1-9]|1[0-6])$/.test(value) ? Number(value) : fallback;
        return [name,value];
    }));
}
