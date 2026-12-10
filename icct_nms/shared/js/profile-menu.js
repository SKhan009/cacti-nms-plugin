/* Native details supplies keyboard activation; close on Escape or outside click. */
'use strict';
(() => {
    const menu = document.querySelector('.profile-menu');
    if (!menu) return;
    document.addEventListener('click', (event) => {
        if (!menu.contains(event.target)) menu.open = false;
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menu.open) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
})();
