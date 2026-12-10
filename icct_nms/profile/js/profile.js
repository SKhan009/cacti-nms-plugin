'use strict';
document.querySelectorAll('[data-profile-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.profileConfirm)) event.preventDefault();
    });
});
document.querySelector('[data-clear-private]')?.addEventListener('click', () => {
    if (!window.confirm('Clear locally stored display preferences for this site?')) return;
    const notice = document.querySelector('[data-private-notice]');
    try {
        localStorage.clear();
        sessionStorage.clear();
        notice.textContent = 'Private display data cleared from this browser.';
    } catch {
        notice.textContent = 'Browser storage could not be cleared.';
    }
    notice.hidden = false;
});
