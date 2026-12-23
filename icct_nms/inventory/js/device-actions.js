(() => {
    const dialog = document.getElementById('icct-device-action');
    if (!dialog) return;
    const form = dialog.querySelector('form');
    const choices = form.querySelector('fieldset');
    const confirm = form.querySelector('[type="submit"]');
    let trigger, sending = false;
    document.addEventListener('click', event => {
        const button = event.target.closest('button[data-device-action]');
        if (!button || sending || dialog.open) return;
        const row = button.closest('[data-device-actions]');
        const menu = button.closest('details');
        const action = button.dataset.deviceAction;
        trigger = menu.querySelector('summary');
        menu.open = false;
        form.reset();
        form.elements.device_id.value = row.dataset.deviceActions;
        form.elements.device_identity.value = row.dataset.identity;
        form.elements.device_action.value = action;
        choices.hidden = choices.disabled = action !== 'delete';
        confirm.className = action === 'delete' ? 'button danger' : 'button primary';
        confirm.textContent = button.textContent.trim();
        dialog.querySelector('h2').textContent = confirm.textContent + '?';
        dialog.querySelector('#device-action-caption').textContent = row.dataset.caption;
        dialog.showModal();
    });
    dialog.querySelectorAll('[data-dismiss]').forEach(button =>
        button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('close', () => trigger?.focus());
    form.addEventListener('submit', event => {
        if (sending || !dialog.open || event.submitter !== confirm) event.preventDefault();
        else sending = true;
    });
    window.addEventListener('pageshow', event => {
        sending = false;
        if (event.persisted && dialog.open) dialog.close();
    });
})();
