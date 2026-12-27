export function startSidebarResize(aside, signal) {
    const grip = aside.nextElementSibling;
    const storageKey = document.documentElement.dataset.sidebarWidthKey ?? 'fileMagician.sidebarWidth';
    const mobile = matchMedia('(max-width: 720px)');
    function resizeSidebar(width) {
        const max = Math.min(800, Math.floor(innerWidth * 0.65));
        const value = Math.max(180, Math.min(max, width));
        document.documentElement.style.setProperty('--sidebar-width', value + 'px');
        grip.setAttribute('aria-valuenow', String(value));
    }
    function saveSidebarWidth() {
        try { localStorage.setItem(storageKey, aside.getBoundingClientRect().width); } catch {}
    }
    const observer = new ResizeObserver(() => {
        if (!mobile.matches && !aside.hidden) {
            grip.setAttribute('aria-valuenow', String(Math.round(aside.getBoundingClientRect().width)));
        }
    });
    observer.observe(aside);
    signal?.addEventListener('abort', () => observer.disconnect(), {once:true});
    grip.addEventListener('pointerdown', event => {
        if (mobile.matches || aside.hidden || event.button !== 0) return;
        const start = event.clientX, width = aside.getBoundingClientRect().width;
        grip.setPointerCapture(event.pointerId);
        const move = e => resizeSidebar(width + e.clientX - start);
        grip.addEventListener('lostpointercapture', () => {
            grip.removeEventListener('pointermove', move);
            saveSidebarWidth();
        }, {once:true});
        grip.addEventListener('pointermove', move);
    });
    grip.addEventListener('keydown', event => {
        if (mobile.matches || aside.hidden || !['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
        event.preventDefault();
        resizeSidebar(event.key === 'Home' ? 180 : event.key === 'End' ? 800 :
            aside.getBoundingClientRect().width + (event.key === 'ArrowLeft' ? -20 : 20));
        saveSidebarWidth();
    });
}
