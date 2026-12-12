/* Progressive enhancement only: core reads and saves do not depend on JavaScript. */
'use strict';
(() => {
    const root = document.querySelector('.user-groups');
    if (!root) return;
    root.querySelectorAll('[data-select-all]').forEach((control) => {
        const form = control.closest('form');
        const boxes = [...form.querySelectorAll('input[type="checkbox"]')].filter(
            (box) => box.name === control.dataset.selectAll,
        );
        const sync = () => {
            const count = boxes.filter((box) => box.checked).length;
            control.disabled = boxes.length === 0;
            control.checked = boxes.length > 0 && count === boxes.length;
            // A switch has only on/off states; table checkboxes retain a mixed state.
            control.indeterminate = control.getAttribute('role') !== 'switch' && count > 0 && count < boxes.length;
        };
        control.addEventListener('change', () => {
            boxes.forEach((box) => {
                box.checked = control.checked;
            });
            sync();
        });
        boxes.forEach((box) => box.addEventListener('change', sync));
        sync();
    });

    // Compare actual values so typing is protected and reverting a field clears the warning.
    const editors = [...root.querySelectorAll('[data-group-editor]')];
    const snapshot = (form) =>
        JSON.stringify([...new FormData(form)].filter(([key]) => key !== 'return_to'));
    const initial = new Map(editors.map((form) => [form, snapshot(form)]));
    let leaving = false;
    const dirtyForm = () =>
        editors.find((form) => snapshot(form) !== initial.get(form)) ||
        (root.dataset.unsavedError === 'true' ? editors[0] : null);
    editors.forEach((form) =>
        form.addEventListener('submit', (event) => {
            if (!event.defaultPrevented) leaving = true;
        }),
    );
    window.addEventListener('beforeunload', (event) => {
        if (leaving || !dirtyForm()) return;
        event.preventDefault();
        event.returnValue = '';
    });
    const leaveDialog = document.createElement('dialog');
    leaveDialog.className = 'group-copy-dialog group-leave-dialog';
    leaveDialog.setAttribute('aria-labelledby', 'group-leave-heading');
    leaveDialog.innerHTML = `<h2 id="group-leave-heading">Unsaved changes</h2>
        <p>Save your changes before leaving this page?</p>
        <div class="group-actions">
            <button type="button" class="button" data-stay>Stay</button>
            <button type="button" class="button" data-discard>Discard changes</button>
            <button type="button" class="button primary" data-save-leave>Save and leave</button>
        </div>`;
    root.append(leaveDialog);
    let destination = null;
    const askToLeave = (url) => {
        destination = url;
        leaveDialog.showModal();
        leaveDialog.querySelector('[data-stay]').focus();
    };
    leaveDialog.querySelector('[data-stay]').addEventListener('click', () => leaveDialog.close());
    leaveDialog.querySelector('[data-discard]').addEventListener('click', () => {
        leaving = true;
        window.location.assign(destination.href);
    });
    leaveDialog.querySelector('[data-save-leave]').addEventListener('click', () => {
        const form = dirtyForm();
        leaveDialog.close();
        if (!form || !form.reportValidity()) return;
        let returnTo = form.querySelector('[name="return_to"]');
        if (!returnTo) {
            returnTo = document.createElement('input');
            returnTo.type = 'hidden';
            returnTo.name = 'return_to';
            form.append(returnTo);
        }
        returnTo.value = destination.pathname + destination.search + destination.hash;
        // Policy saves require the named Update Policy submitter.
        form.requestSubmit(form.querySelector('button[type="submit"]') || undefined);
    });
    document.addEventListener(
        'click',
        (event) => {
            const link = event.target.closest('a[href]');
            if (
                !link ||
                event.defaultPrevented ||
                event.button !== 0 ||
                event.metaKey ||
                event.ctrlKey ||
                event.shiftKey ||
                event.altKey ||
                link.target === '_blank' ||
                link.hasAttribute('download') ||
                !dirtyForm()
            )
                return;
            const url = new URL(link.href, window.location.href);
            if (url.origin !== window.location.origin || !/^https?:$/.test(url.protocol)) return;
            if (url.pathname === location.pathname && url.search === location.search && url.hash)
                return;
            event.preventDefault();
            event.stopImmediatePropagation();
            askToLeave(url);
        },
        true,
    );
    // Filters and pagination also leave the current editor.
    root.addEventListener(
        'submit',
        (event) => {
            if (event.target.method !== 'get' || !dirtyForm()) return;
            event.preventDefault();
            const url = new URL(event.target.action, location.href);
            url.search = new URLSearchParams(new FormData(event.target)).toString();
            askToLeave(url);
        },
        true,
    );
    // Match Device Mgmt: changing a dropdown applies it; Enter/search submits text.
    root.querySelectorAll('[data-group-list-filters]').forEach((form) => {
        form.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', () => form.requestSubmit());
        });
    });
    // Native top-layer popovers where available; explicit fallback for older Firefox/ESR.
    const rowMenus = [...root.querySelectorAll('.group-row-menu')];
    const nativePopover = typeof HTMLElement.prototype.showPopover === 'function' &&
        typeof HTMLElement.prototype.hidePopover === 'function';
    const rowTrigger = (menu) => root.querySelector(`[popovertarget="${menu.id}"]`);
    const closeRowMenu = (menu, restoreFocus = false) => {
        const trigger = rowTrigger(menu);
        if (nativePopover) {
            menu.hidePopover();
        } else {
            menu.hidden = true;
        }
        trigger?.setAttribute('aria-expanded', 'false');
        if (restoreFocus) trigger?.focus();
    };
    const positionRowMenu = (menu, trigger) => {
        const rect = trigger.getBoundingClientRect();
        const width = menu.offsetWidth || 160;
        const height = menu.offsetHeight || 140;
        const below = rect.bottom + 4;
        const top = below + height <= window.innerHeight - 8
            ? below : Math.max(8, rect.top - height - 4);
        menu.style.left = `${Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8))}px`;
        menu.style.top = `${top}px`;
    };
    rowMenus.forEach((menu) => {
        const trigger = rowTrigger(menu);
        if (!trigger) return;
        if (nativePopover) {
            menu.removeAttribute('hidden');
            menu.addEventListener('beforetoggle', (event) => {
                trigger.setAttribute('aria-expanded', String(event.newState === 'open'));
                if (event.newState === 'open') positionRowMenu(menu, trigger);
            });
            menu.addEventListener('toggle', (event) => {
                if (event.newState === 'open') positionRowMenu(menu, trigger);
            });
        } else {
            trigger.addEventListener('click', (event) => {
                event.preventDefault();
                const opening = menu.hidden;
                rowMenus.forEach((item) => closeRowMenu(item));
                if (!opening) return;
                menu.hidden = false;
                trigger.setAttribute('aria-expanded', 'true');
                positionRowMenu(menu, trigger);
            });
        }
    });
    if (!nativePopover) {
        document.addEventListener('click', (event) => {
            rowMenus.forEach((menu) => {
                if (!menu.hidden && !menu.contains(event.target) &&
                    !rowTrigger(menu)?.contains(event.target)) closeRowMenu(menu);
            });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') return;
            const open = rowMenus.find((menu) => !menu.hidden);
            if (open) {
                event.preventDefault();
                closeRowMenu(open, true);
            }
        });
        window.addEventListener('resize', () => rowMenus.forEach((menu) => closeRowMenu(menu)));
        window.addEventListener('scroll', (event) => {
            rowMenus.forEach((menu) => {
                if (!menu.contains(event.target)) closeRowMenu(menu);
            });
        }, true);
    }
    root.querySelectorAll('[data-group-pagination]').forEach((form) => {
        form.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', () => {
                if (select.name === 'rows') form.elements.page.value = '1';
                form.requestSubmit();
            });
        });
    });
    root.querySelectorAll('[data-group-bulk]').forEach((form) => {
        const selectedRows = () => form.querySelectorAll('input[name="selected[]"]:checked');
        const buttons = [...form.querySelectorAll('[data-bulk-action]')];
        const syncSelection = () => {
            const count = selectedRows().length;
            const counter = form.querySelector('[data-selection-count]');
            if (counter) counter.textContent = `${count} selected`;
            buttons.forEach((button) => {
                button.disabled = count === 0;
            });
        };
        form.addEventListener('change', syncSelection);
        syncSelection();

        const dialog = form.querySelector('.group-copy-dialog');
        const copyButton = buttons.find((button) => button.value === 'copy');
        let copyConfirmed = false;
        let copySubmitter = copyButton;
        if (dialog) {
            // Enter in the copy field must not submit the first bulk action (Enable).
            dialog.addEventListener('keydown', (event) => {
                if (event.key === 'Enter' && event.target.matches('input')) {
                    event.preventDefault();
                    dialog.querySelector('[data-copy-confirm]').click();
                }
            });
            dialog
                .querySelector('[data-copy-cancel]')
                .addEventListener('click', () => dialog.close());
            dialog.querySelector('[data-copy-confirm]').addEventListener('click', () => {
                if (!form.reportValidity()) return;
                copyConfirmed = true;
                dialog.close();
                form.requestSubmit(copySubmitter);
            });
        }
        form.addEventListener('submit', (event) => {
            const button = event.submitter;
            if (!button) {
                event.preventDefault();
                return;
            }
            // A row delete never includes any other selected groups.
            if (button.name === 'delete_group') {
                icctConfirmAction(event, {
                    title: 'Delete user',
                    text: `Delete user “${button.dataset.groupName}”? Its membership and permissions will be removed.`,
                    accept: 'Delete',
                });
                return;
            }
            const rowAction = button.dataset.rowAction;
            const count = rowAction ? 1 : selectedRows().length;
            const rowMenu = button.closest('.group-row-menu');
            if (rowMenu) closeRowMenu(rowMenu);
            if (!count) {
                event.preventDefault();
                return;
            }
            if (rowAction === 'copy' || rowAction === 'batch_copy' || button.value === 'copy') {
                if (!copyConfirmed) {
                    event.preventDefault();
                    copySubmitter = button;
                    const overwrite = rowAction === 'batch_copy';
                    dialog.querySelector('[data-new-user-copy]').hidden = overwrite;
                    dialog.querySelector('[data-existing-user-copy]').hidden = !overwrite;
                    dialog.querySelector('h2').textContent = overwrite
                        ? 'Copy permissions and settings'
                        : 'Copy User';
                    dialog.querySelector('[data-copy-confirm]').textContent = overwrite
                        ? 'Replace permissions and settings'
                        : 'Copy User';
                    dialog.showModal();
                    dialog
                        .querySelector(overwrite ? '[name="template_user"]' : '[name="prefix"]')
                        .focus();
                }
                copyConfirmed = false;
                return;
            }
            const caption = button.getAttribute('aria-label') || button.title || button.textContent.trim() || 'Apply changes';
            icctConfirmAction(event, {
                title: caption,
                text: `Apply this action to ${count} selected user${count === 1 ? '' : 's'}?`,
                accept: 'Continue',
                danger: /delete|disable|remove/i.test(caption),
            });
        });
    });
})();
