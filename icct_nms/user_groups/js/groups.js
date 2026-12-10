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
            control.indeterminate = count > 0 && count < boxes.length;
        };
        control.addEventListener('change', () =>
            boxes.forEach((box) => {
                box.checked = control.checked;
            }),
        );
        boxes.forEach((box) => box.addEventListener('change', sync));
        sync();
    });

    // Warn before abandoning field changes; saving intentionally clears this guard.
    let dirty = false;
    root.querySelectorAll('[data-group-editor]').forEach((form) => {
        form.addEventListener('change', () => {
            dirty = true;
        });
        form.addEventListener('submit', () => {
            dirty = false;
        });
    });
    window.addEventListener('beforeunload', (event) => {
        if (!dirty) return;
        event.preventDefault();
        event.returnValue = '';
    });
    // Match Device Mgmt: changing a dropdown applies it; Enter/search submits text.
    root.querySelectorAll('[data-group-list-filters]').forEach((form) => {
        form.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', () => form.requestSubmit());
        });
    });
    // Top-layer popovers avoid clipping inside the horizontally scrolling table.
    root.querySelectorAll('.group-row-menu').forEach((menu) => {
        menu.addEventListener('beforetoggle', (event) => {
            if (event.newState !== 'open') return;
            const trigger = root.querySelector(`[popovertarget="${menu.id}"]`);
            const rect = trigger.getBoundingClientRect();
            menu.style.left = `${Math.max(8, rect.right - 160)}px`;
            menu.style.top = `${Math.min(rect.bottom + 4, window.innerHeight - 140)}px`;
        });
    });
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
                if (
                    !window.confirm(
                        `Delete group “${button.dataset.groupName}”? This removes its membership and permissions.`,
                    )
                ) {
                    event.preventDefault();
                }
                return;
            }
            const rowAction = button.dataset.rowAction;
            const count = rowAction ? 1 : selectedRows().length;
            button.closest('[popover]')?.hidePopover();
            if (!count) {
                event.preventDefault();
                return;
            }
            if (rowAction === 'copy' || button.value === 'copy') {
                if (!copyConfirmed) {
                    event.preventDefault();
                    copySubmitter = button;
                    dialog.showModal();
                    dialog.querySelector('input[name="prefix"]').focus();
                }
                copyConfirmed = false;
                return;
            }
            const caption = button.getAttribute('aria-label');
            if (!window.confirm(`${caption}: ${count} record(s)?`)) event.preventDefault();
        });
    });
})();
