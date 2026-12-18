/** Go back through browser history when the tab has a previous page. */
const back = document.getElementById('notFoundBack');
back.disabled = !(window.navigation?.canGoBack ?? (history.length > 1));
back.addEventListener('click', () => history.back());
