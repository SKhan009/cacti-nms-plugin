'use strict';
document.querySelectorAll('[data-profile-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        const action = event.submitter?.textContent.trim() || 'Continue';
        icctConfirmAction(event, { title: action, text: form.dataset.profileConfirm, accept: action });
    });
});
document.querySelector('[data-clear-private]')?.addEventListener('click', async () => {
    if (!await icctShowMessage({ title: 'Clear Private Data', confirm: true, danger: true,
        text: 'Clear locally stored display preferences for this site?', accept: 'Clear' })) return;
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
