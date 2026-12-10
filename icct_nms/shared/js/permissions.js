/* Presentation only; every authenticated controller also enforces permissions on the server. */
'use strict';
(() => {
    if (document.body.dataset.pluginReadonly !== 'true') return;
    const workspace = document.querySelector('.workspace') || document.querySelector('main');
    const notice = document.createElement('p');
    notice.className = 'group-message';
    notice.textContent = 'View only — editing is not permitted for this section.';
    workspace?.prepend(notice);
    const mutationLabel =
        /^(save|add|edit|create|delete|remove|copy|enable|disable|unlock|upload|import|install|upgrade|run|execute|acknowledge|escalate|send|retry|update policy|grant|revoke|restore default)\b/i;
    const lock = (root) => {
        root.querySelectorAll('form[method="post" i]').forEach((form) => {
            form.querySelectorAll('input:not([type="hidden"]),select,textarea,button').forEach(
                (control) => {
                    control.disabled = true;
                },
            );
        });
        root.querySelectorAll('button,input[type="submit"],a[href]').forEach((control) => {
            if (control.closest('.topbar')) return;
            const label =
                control.getAttribute('aria-label') ||
                control.getAttribute('title') ||
                control.textContent.trim();
            const form = control.form;
            if ((form && form.method === 'post') || mutationLabel.test(label)) {
                control.setAttribute('aria-disabled', 'true');
                control.title = 'Edit permission is required';
                if (control.tagName === 'A') {
                    control.removeAttribute('href');
                } else {
                    control.disabled = true;
                }
            }
        });
    };
    lock(document);
    new MutationObserver((records) => {
        for (const record of records)
            for (const node of record.addedNodes) {
                if (node.nodeType === 1) lock(node.parentElement || node);
            }
    }).observe(document.body, { childList: true, subtree: true });
})();
