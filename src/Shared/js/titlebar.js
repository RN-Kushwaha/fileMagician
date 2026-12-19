/** Keep the shared titlebar tools in the same compact overflow on every page. */
export function startTitlebar() {
    const workspaceTools = document.getElementById('sidebarOverflow');
    const workspaceMore = document.getElementById('sidebarMore');
    const compactTools = matchMedia('(max-width: 760px)');
    const movableTools = ['settingsHandler', 'sidebarServer', 'consoleButton'].map(id => document.getElementById(id));
    function arrangeWorkspaceTools() {
        if (workspaceTools.matches(':popover-open')) workspaceTools.hidePopover();
        workspaceMore.hidden = !compactTools.matches;
        for (const tool of movableTools) (compactTools.matches ? workspaceTools : workspaceMore.parentElement).append(tool);
    }
    compactTools.addEventListener('change', arrangeWorkspaceTools);
    workspaceTools.addEventListener('beforetoggle', event => {
        if (event.newState !== 'open') return;
        const rect = workspaceMore.getBoundingClientRect();
        workspaceTools.style.top = rect.bottom + 4 + 'px';
        workspaceTools.style.left = Math.max(4, Math.min(rect.left, innerWidth - 180)) + 'px';
    });
    workspaceTools.addEventListener('click', event => {
        if (event.target.closest('button, a')) workspaceTools.hidePopover();
    });
    arrangeWorkspaceTools();
}
