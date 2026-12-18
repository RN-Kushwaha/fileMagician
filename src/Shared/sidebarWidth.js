// Load the saved width before the browser lays out the sidebar.
(() => {
    const key = 'fileMagician.sidebarWidth';
    const root = document.documentElement;
    if (window.parent !== window) root.classList.add('embeddedTools');
    function restoreSidebarWidth() {
        try {
            const width = Number(localStorage.getItem(key));
            if (Number.isFinite(width) && width >= 180) {
                root.style.setProperty('--sidebar-width', Math.min(width, 800) + 'px');
            } else {
                root.style.removeProperty('--sidebar-width');
            }
        } catch { /* Use the default width when storage is unavailable. */ }
    }
    restoreSidebarWidth();
    window.addEventListener('pageshow', event => {
        if (event.persisted) restoreSidebarWidth();
    });
    window.addEventListener('storage', event => {
        if (event.key === key || event.key === null) restoreSidebarWidth();
    });
})();
