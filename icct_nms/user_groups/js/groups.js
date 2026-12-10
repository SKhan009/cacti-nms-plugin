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
    root.querySelectorAll('[data-group-bulk]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const selected = form.querySelectorAll('input[name="selected[]"]:checked');
            const action = form.elements.operation.value;
            if (!selected.length || !action) {
                event.preventDefault();
                window.alert('Select at least one row and choose an action.');
                return;
            }
            const caption = form.elements.operation.selectedOptions[0].textContent;
            if (!window.confirm(`${caption} for ${selected.length} selected record(s)?`))
                event.preventDefault();
        });
    });
})();
