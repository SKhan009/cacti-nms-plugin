'use strict';
window.icctStatusClass = (status) =>
    status === 'Up'
        ? 'online'
        : status === 'Down'
          ? 'offline'
          : status === 'Disabled'
            ? 'disabled'
            : 'other';
// Errors stay beside their form; success notifications never interrupt editing.
const messageDialog = document.querySelector('#message-dialog');
function icctInlineMessage({ title, text, danger = false, context }) {
    const target =
        context || document.querySelector('.device-panel') || document.querySelector('main');
    if (!target) return;
    let feedback = [...target.children].find((node) => node.classList.contains('inline-feedback'));
    if (!feedback) {
        feedback = document.createElement(target.matches('.field') ? 'span' : 'div');
        feedback.className = 'inline-feedback';
        target.matches('.field') ? target.append(feedback) : target.prepend(feedback);
    }
    feedback.classList.toggle('error', danger);
    feedback.setAttribute('role', danger ? 'alert' : 'status');
    const heading = document.createElement('strong'),
        body = document.createElement('span');
    heading.textContent = title;
    body.textContent = text;
    feedback.replaceChildren(heading, body);
}
function icctToast({ title = 'Success', text, action = null, duration = 6000 }) {
    let region = document.querySelector('#toast-region');
    if (!region) {
        region = document.createElement('div');
        region.id = 'toast-region';
        region.setAttribute('aria-label', 'Notifications');
        document.body.append(region);
    }
    const toast = document.createElement('div');
    toast.className = 'notification-toast';
    toast.setAttribute('role', 'status');
    const heading = document.createElement('strong'),
        body = document.createElement('span'),
        close = document.createElement('button');
    heading.textContent = title;
    body.textContent = text;
    close.type = 'button';
    close.textContent = '×';
    close.setAttribute('aria-label', 'Dismiss notification');
    toast.append(heading, body, close);
    if (action) {
        const actionButton = document.createElement('button');
        actionButton.type = 'button';
        actionButton.className = 'notification-toast-action';
        actionButton.textContent = action.label;
        actionButton.addEventListener('click', () => {
            actionButton.disabled = true;
            action.onClick();
        });
        toast.append(actionButton);
    }
    region.append(toast);
    let timer;
    const dismiss = () => {
        clearTimeout(timer);
        toast.remove();
    };
    const schedule = () => {
        clearTimeout(timer);
        timer = setTimeout(dismiss, duration);
    };
    close.addEventListener('click', dismiss);
    toast.addEventListener('mouseenter', () => clearTimeout(timer));
    toast.addEventListener('mouseleave', schedule);
    toast.addEventListener('focusin', () => clearTimeout(timer));
    toast.addEventListener('focusout', schedule);
    schedule();
}
function icctQueueToast(message) {
    try {
        sessionStorage.setItem('icct-next-toast', JSON.stringify(message));
    } catch (_) {
        icctToast(message);
    }
}
function icctShowMessage({
    title = 'Information',
    text,
    confirm = false,
    danger = false,
    accept = 'OK',
    context,
    inline = false,
    modal = false,
}) {
    if (!confirm && !modal) {
        if (danger || inline) icctInlineMessage({ title, text, danger, context });
        else icctToast({ title, text });
        return Promise.resolve(true);
    }
    if (!messageDialog || messageDialog.open) return Promise.resolve(false);
    const acceptButton = document.querySelector('#message-confirm');
    document.querySelector('#message-title').textContent = title;
    document.querySelector('#message-text').textContent = text;
    document.querySelector('#message-cancel').hidden = !confirm;
    acceptButton.textContent = accept;
    acceptButton.classList.toggle('danger', danger);
    messageDialog.returnValue = '';
    messageDialog.setAttribute('role', 'alertdialog');
    messageDialog.showModal();
    (confirm ? document.querySelector('#message-cancel') : acceptButton).focus();
    return new Promise((resolve) =>
        messageDialog.addEventListener(
            'close',
            () => resolve(messageDialog.returnValue === 'accepted'),
            { once: true },
        ),
    );
}
// Re-submit through normal validation, keeping the original button's name and value.
const confirmedActions = new WeakMap();
async function icctConfirmAction(event, options) {
    const form = event.currentTarget;
    const button = event.submitter ?? null;
    if (confirmedActions.get(form) === button) return;
    event.preventDefault();
    if (!await icctShowMessage({ confirm: true, danger: true, ...options })) return;
    if (!form.isConnected || (button && (button.form !== form || button.disabled))) return;
    confirmedActions.set(form, button);
    try {
        if (button) form.requestSubmit(button);
        else form.requestSubmit();
    } finally {
        confirmedActions.delete(form);
    }
}
document.querySelectorAll('form[data-confirm-action]').forEach(form => {
    form.addEventListener('submit', event => icctConfirmAction(event, {
        title: form.dataset.confirmAction,
        text: form.dataset.confirmText,
        accept: form.dataset.confirmAction,
        danger: form.dataset.confirmDanger !== 'false',
    }));
});
if (messageDialog) {
    document
        .querySelector('#message-close')
        .addEventListener('click', () => messageDialog.close('cancelled'));
    document
        .querySelector('#message-cancel')
        .addEventListener('click', () => messageDialog.close('cancelled'));
    document
        .querySelector('#message-confirm')
        .addEventListener('click', () => messageDialog.close('accepted'));
}
document.querySelectorAll('.feedback:not(.error)').forEach((feedback) => {
    feedback.hidden = true;
    icctToast({ title: 'Success', text: feedback.textContent.trim() });
});
try {
    const queued = sessionStorage.getItem('icct-next-toast');
    sessionStorage.removeItem('icct-next-toast');
    if (queued) icctToast(JSON.parse(queued));
} catch (_) {
    /* Notifications do not require browser storage. */
}
let pendingMibInvalidFocus = false;
document.addEventListener(
    'invalid',
    (event) => {
        event.preventDefault();
        const field = event.target,
            panel = field.closest('.protocol-item');
        if (panel) {
            panel.hidden = false;
            panel.open = true;
        }
        // Native validation also checks other OIDs and the hidden Data Source/Fault tab.
        // Reveal the first invalid control instead of leaving its feedback in a hidden panel.
        const prepared = field.closest('[data-prepared-panel]');
        if (prepared && !pendingMibInvalidFocus) {
            pendingMibInvalidFocus = true;
            requestAnimationFrame(() => {
                const opener = [...document.querySelectorAll('[data-prepared-open]')].find(
                    (button) => button.dataset.preparedOpen === prepared.dataset.preparedPanel,
                );
                if (opener) opener.click();
                const pane = field.closest('[data-editor-pane]');
                if (pane) {
                    const tab = [...prepared.querySelectorAll('[data-editor-tab]')].find(
                        (button) => button.dataset.editorTab === pane.dataset.editorPane,
                    );
                    if (tab) tab.click();
                }
                const card = field.closest('.mib-fault-card');
                if (card && !card.classList.contains('editing'))
                    card.querySelector('[data-rule-edit]')?.click();
                field.focus();
                field.scrollIntoView({ block: 'center' });
                pendingMibInvalidFocus = false;
            });
        }

        const label =
            field.getAttribute('aria-label') ||
            field.closest('.field')?.querySelector('.field-label')?.textContent.trim() ||
            'Field';
        field.setAttribute('aria-invalid', 'true');
        icctInlineMessage({
            title: 'Check your entry',
            text: `${label}: ${field.validationMessage}`,
            danger: true,
            context: field.closest('.field') || field.form,
        });
    },
    true,
);
document.addEventListener('input', (event) => {
    if (!event.target.matches('input, select, textarea')) return;
    event.target.removeAttribute('aria-invalid');
    event.target.closest('.field')?.querySelector('.inline-feedback')?.remove();
});

// UI only: all writes are native authenticated, CSRF-protected POST forms.
// Inventory views share one saved row set; filtering and pagination never change stored records.
const table = document.querySelector('#inventory-table');
if (table) {
    const body = table.tBodies[0];
    const rows = Array.from(body.rows);
    const filters = ['segment', 'status', 'rack'].map((key) => ({
        key,
        element: document.querySelector(`#filter-${key}`),
    }));
    const search = document.querySelector('#inventory-search');
    const size = document.querySelector('#page-size');
    const pageSelect = document.querySelector('#page-number');
    let page = 1,
        ascending = true,
        view = 'table';
    filters.forEach(({ key, element }) => {
        [...new Set(rows.map((row) => row.dataset[key]).filter(Boolean))]
            .sort((a, b) => a.localeCompare(b))
            .forEach((value) => element.add(new Option(value, value)));
        element.addEventListener('change', () => {
            page = 1;
            render();
        });
    });
    // Apply filters before paging, then rebuild the table or segment tree from the same visible rows.
    function render() {
        const query = search.value.trim().toLocaleLowerCase();
        const matches = rows.filter(
            (row) =>
                filters.every(
                    ({ key, element }) => !element.value || row.dataset[key] === element.value,
                ) && row.dataset.search.toLocaleLowerCase().includes(query),
        );
        matches.sort(
            (a, b) =>
                (ascending ? 1 : -1) *
                a.dataset.name.localeCompare(b.dataset.name, undefined, {
                    numeric: true,
                }),
        );
        const limit = Number(size.value),
            pages = Math.max(1, Math.ceil(matches.length / limit));
        page = Math.max(1, Math.min(page, pages));
        pageSelect.replaceChildren(
            ...Array.from({ length: pages }, (_, i) => new Option(String(i + 1), String(i + 1))),
        );
        pageSelect.value = String(page);
        rows.forEach((row) => (row.hidden = true));
        const visible = matches.slice((page - 1) * limit, page * limit);
        visible.forEach((row) => {
            body.append(row);
            row.hidden = false;
        });
        document.querySelector('#result-count').textContent = matches.length
            ? `${(page - 1) * limit + 1}–${Math.min(page * limit, matches.length)} of ${matches.length} items`
            : '0 items';
        document.querySelector('#page-count').textContent = `of ${pages} pages`;
        document.querySelector('#page-previous').disabled = page === 1;
        document.querySelector('#page-next').disabled = page === pages;
        document.querySelector('#empty-inventory').hidden = matches.length > 0;
        document.querySelector('#clear-filters').disabled =
            !query && filters.every(({ element }) => !element.value);
        const tree = document.querySelector('#inventory-tree');
        tree.replaceChildren();
        if (view === 'tree') {
            const groups = new Map();
            visible.forEach((row) => {
                const key = row.dataset.segment || 'Unassigned segment';
                if (!groups.has(key)) {
                    const details = document.createElement('details');
                    details.open = true;
                    const summary = document.createElement('summary');
                    summary.textContent = key;
                    details.append(summary);
                    tree.append(details);
                    groups.set(key, details);
                }
                const item = document.createElement('div');
                item.className = 'tree-device';
                const link = document.createElement('a');
                link.href = `inventory/controllers/device.php?id=${row.dataset.id}&view=1`;
                link.textContent = row.dataset.name;
                const status = document.createElement('span');
                status.textContent = row.dataset.status;
                const rack = document.createElement('small');
                rack.textContent = row.dataset.rack;
                item.append(link, rack, status);
                groups.get(key).append(item);
            });
        }
        table.closest('.table-scroll').hidden = view === 'tree';
        tree.hidden = view !== 'tree';
    }
    search.addEventListener('input', () => {
        page = 1;
        render();
    });
    size.addEventListener('change', () => {
        page = 1;
        render();
    });
    pageSelect.addEventListener('change', () => {
        page = Number(pageSelect.value);
        render();
    });
    document.querySelector('#page-previous').addEventListener('click', () => {
        page--;
        render();
    });
    document.querySelector('#page-next').addEventListener('click', () => {
        page++;
        render();
    });
    document.querySelector('#clear-filters').addEventListener('click', () => {
        search.value = '';
        filters.forEach(({ element }) => (element.value = ''));
        page = 1;
        render();
    });
    document.querySelector('#sort-name').addEventListener('click', () => {
        ascending = !ascending;
        table.tHead.rows[0].cells[0].setAttribute(
            'aria-sort',
            ascending ? 'ascending' : 'descending',
        );
        document.querySelector('#sort-name span').textContent = ascending ? '↑' : '↓';
        render();
    });
    document.querySelectorAll('[data-view]').forEach((button) =>
        button.addEventListener('click', () => {
            view = button.dataset.view;
            document.querySelectorAll('[data-view]').forEach((b) => {
                b.classList.toggle('active', b === button);
                b.setAttribute('aria-pressed', String(b === button));
            });
            document.querySelector('.breadcrumb').lastChild.textContent =
                ` / ${view === 'tree' ? 'Tree' : 'Table'} View`;
            render();
        }),
    );
    render();
}
// Keep the character counter aligned with the textarea limit.
const notes = document.querySelector('[name="notes"]');
const notesCount = document.querySelector('#notes-count');
if (notes && notesCount) {
    const update = () => (notesCount.textContent = `${notes.value.length}/${notes.maxLength}`);
    notes.addEventListener('input', update);
    update();
}
// Restrict displayed placement choices to the selected site and rack capacity.
// Server-side validation remains authoritative for capacity and occupied units.
const rackData = document.querySelector('#rack-data');
if (rackData) {
    const racks = JSON.parse(rackData.textContent),
        site = document.querySelector('[name="site_id"]'),
        rack = document.querySelector('[name="rack_id"]'),
        position = document.querySelector('[name="rack_position"]'),
        picker = document.querySelector('#rack-unit-picker');
    let initial = true;
    function updateRacks() {
        const selected = rack.value,
            choices = racks;
        rack.replaceChildren(new Option('Unassigned', '0'));
        choices.forEach((r) => rack.add(new Option(r.name, String(r.id))));
        rack.value = [...rack.options].some((o) => o.value === selected) ? selected : '0';
        if (!initial && rack.value === '0') position.value = '';
        updateUnits();
        initial = false;
    }
    function updateUnits() {
        const record = racks.find((r) => String(r.id) === rack.value),
            options = picker.querySelector('.rack-unit-options'),
            selected = position.value;
        options.replaceChildren();
        const [start, height] = selected.split(':').map(Number);
        if (record) {
            const occupied = new Set((record.occupied || []).map(Number));
            const make = (text, value, peripheral = false) => {
                const label = document.createElement('label'),
                    input = document.createElement('input');
                input.type = 'checkbox';
                input.name = peripheral ? 'rack_peripheral' : 'rack_units[]';
                input.value = value;
                input.setAttribute('aria-label', text);
                input.checked = peripheral
                    ? selected === 'peripheral'
                    : start > 0 && Number(value) >= start && Number(value) < start + height;
                input.disabled = !peripheral && occupied.has(Number(value));
                label.classList.toggle('occupied', input.disabled);
                label.append(input, document.createTextNode(text));
                options.append(label);
                input.addEventListener('change', () => {
                    if (peripheral && input.checked)
                        options
                            .querySelectorAll('[name="rack_units[]"]')
                            .forEach((i) => (i.checked = false));
                    sync();
                });
            };
            for (let unit = 1; unit <= Number(record.unit_count); unit++)
                make(unit + 'U' + (occupied.has(unit) ? ' — In use' : ''), String(unit));
        }
        sync();
    }
    function sync() {
        const units = [...picker.querySelectorAll('[name="rack_units[]"]:checked')].map((i) =>
                Number(i.value),
            ),
            peripheral = picker.querySelector('[name="rack_peripheral"]:checked');
        position.value = peripheral
            ? 'peripheral'
            : units.length
              ? Math.min(...units) + ':' + units.length
              : '';
        picker.querySelector('summary').textContent = peripheral
            ? 'Peripheral slot'
            : units.length
              ? units.map((u) => u + 'U').join(', ')
              : 'Select units';
    }
    document.addEventListener('click', (event) => {
        if (!picker.contains(event.target)) picker.open = false;
    });
    site.addEventListener('change', updateRacks);
    rack.addEventListener('change', () => {
        position.value = '';
        updateUnits();
    });
    updateRacks();
}
// SNMP version radios retain native numeric values and switch only relevant fields.
const versions = document.querySelectorAll('[name="snmp_version"]');
if (versions.length) {
    const update = () => {
        const selected = document.querySelector('[name="snmp_version"]:checked');
        document.querySelector('.snmp-v3-fields').hidden = !selected || selected.value !== '3';
        document.querySelector('.snmp-community').hidden = !!selected && selected.value === '3';
        const security =
            document.querySelector('[name="snmp_security_level"]:checked')?.value || 'noAuthNoPriv';
        const v3 = selected?.value === '3';
        // Disabled hidden credentials are omitted on submit, preserving saved secrets.
        // Username and context remain available at every V3 security level.
        const groups = {
            auth: ['snmp_auth_protocol', 'snmp_password', 'snmp_password_confirm'],
            privacy: ['snmp_priv_protocol', 'snmp_priv_passphrase', 'snmp_priv_confirm'],
        };
        for (const [group, names] of Object.entries(groups)) {
            const visible =
                v3 && (group === 'auth' ? security !== 'noAuthNoPriv' : security === 'authPriv');
            names.forEach((name) => {
                const field = document.querySelector(`[name="${name}"]`);
                if (!field) return;
                field.closest('.field').hidden = !visible;
                field.disabled = !visible || !!field.closest('fieldset[disabled]');
            });
        }
    };
    versions.forEach((control) => control.addEventListener('change', update));
    document
        .querySelectorAll('[name="snmp_security_level"]')
        .forEach((control) => control.addEventListener('change', update));
    update();
}
// Removing an unsaved section only changes presentation; saved assignments use authenticated POST.
document.querySelectorAll('.delete-protocol').forEach((button) => {
    button.addEventListener('click', async (event) => {
        event.preventDefault();
        event.stopPropagation();
        const item = button.closest('.protocol-item');
        const name = item.querySelector('summary > span:nth-child(2), .protocol-heading > span:nth-child(2)').textContent.trim();
        const accepted = await icctShowMessage({
            title: 'Remove protocol',
            text: `Remove ${name} from this ${item.closest('#type-panel-1') ? 'device type' : 'device'}?`,
            confirm: true,
            danger: true,
            accept: 'Remove',
        });
        if (!accepted) return;
        if (item.matches('.protocol-discovery-row') && item.closest('#protocol-defaults')) {
            const presetForm = item.querySelector('form');
            presetForm.elements.enabled.value = '0';
            presetForm.requestSubmit();
            return;
        }
        if (item.closest('#type-panel-1, #device-wizard') || item.dataset.saved !== '1') {
            item.hidden = true;
            return;
        }
        const form = document.querySelector('#remove-protocol-form');
        form.elements.protocol.value = item.id.replace('protocol-', '');
        form.requestSubmit();
    });
});
// Open the requested protocol panel without submitting any form.
const picker = document.querySelector('#protocol-picker');
if (picker) {
    const trigger = document.querySelector('#add-protocol');
    const options = Array.from(picker.querySelectorAll('[data-protocol-target]'));
    const confirm = picker.querySelector('#confirm-protocols');
    const replaceSelection = picker.hasAttribute('data-replace-selection');
    const available = options.filter(option => !option.disabled);
    const updatePicker = () => {
        confirm.disabled = !replaceSelection && !available.some(option => option.checked);
    };
    picker.querySelector('[data-protocol-search]')?.remove();
    trigger.addEventListener('click', () => {
        options.forEach((option) => {
            option.checked = !document.querySelector(
                `#protocol-${option.dataset.protocolTarget}`,
            ).hidden;
        });
        updatePicker();
        picker.showModal();
        picker.querySelector('#protocol-options').scrollTop = 0;
        trigger.setAttribute('aria-expanded', 'true');
    });
    picker.addEventListener('close', () => {
        trigger.setAttribute('aria-expanded', 'false');
    });
    picker.addEventListener('click', (event) => {
        if (event.target !== picker) return;
        const { left, right, top, bottom } = picker.getBoundingClientRect();
        if (
            event.clientX < left ||
            event.clientX > right ||
            event.clientY < top ||
            event.clientY > bottom
        ) {
            picker.close();
        }
    });
    window.addEventListener('hashchange', () => {
        if (picker.open) picker.close();
    });
    options.forEach((option) => option.addEventListener('change', updatePicker));
    confirm.addEventListener('click', () => {
        if (replaceSelection) {
            available.filter(option => !option.checked).forEach(option => {
                document.getElementById('protocol-' + option.dataset.protocolTarget).hidden = true;
            });
        }
        options
            .filter((option) => option.checked && !option.disabled)
            .forEach((option) => {
                const target = document.querySelector(`#protocol-${option.dataset.protocolTarget}`);
                // Re-adding an explicitly removed device protocol must also enable its form.
                if (target.hidden && target.closest('#device-wizard')) {
                    const toggle = target.querySelector('.protocol-enable input');
                    if (toggle && !toggle.checked) {
                        toggle.checked = true;
                        toggle.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
                target.hidden = false;
                target.open = false;
            });
        picker.close();
    });
    updatePicker();
}
// Switch credential controls locally and validate the backend's upload size limit.
const auth = document.querySelector('[name="auth_method"]');
if (auth) {
    const form = auth.form,
        key = form.querySelector('.ssh-private-key'),
        secret = form.querySelector('[name="secret"]');
    const update = () => {
        const isKey = auth.value === 'key';
        key.hidden = !isKey;
        const upload = form.querySelector('.ssh-key-upload');
        if (upload) upload.hidden = !isKey;
        secret.closest('.field').hidden = isKey;
        // Execution settings apply equally to password and private-key authentication.
        form.querySelector('.ssh-common-settings').hidden = false;
    };
    auth.addEventListener('change', update);
    update();
    form.querySelector('[name="key_file"]').addEventListener('change', (e) => {
        const file = e.target.files[0];
        e.target.setCustomValidity(
            file && file.size > 65536 ? 'NMS accepts private keys up to 64 KB.' : '',
        );
        form.querySelector('.selected-file').textContent = file ? file.name : '';
    });
}
// Serial sections retain real endpoint/profile settings; physical controls apply only to direct ports.
const serialData = document.querySelector('#serial-data');
if (serialData && !document.querySelector('#protocol-defaults')) {
    const connections = JSON.parse(serialData.textContent);
    const selector = document.querySelector('[name="connection_id"]');
    const scope = document.querySelector('.serial-communication');
    const setValue = (name, value) => {
        const field = scope.querySelector(`[name="${name}"]`);
        if (field) field.value = value;
    };
    const protocolFields = scope.querySelectorAll('[name="serial_protocol"]');
    const updateSerialProtocol = (changeDefaults = false) => {
        const ascii =
            scope.querySelector('[name="serial_protocol"]:checked')?.value === 'modbus_ascii';
        scope.querySelector('.serial-parameter-heading').textContent = ascii
            ? 'Modbus ASCII Parameters'
            : 'Modbus RTU Parameters';
        const bits = scope.querySelector('[name="data_bits"]');
        bits.querySelector('option[value="7"]').disabled = !ascii;
        if (bits.value && (changeDefaults || (!ascii && bits.value === '7')))
            bits.value = ascii ? '7' : '8';
        scope.querySelector('.serial-modbus [name="device_address"]').closest('.field').hidden =
            false;
    };
    protocolFields.forEach((field) =>
        field.addEventListener('change', () => updateSerialProtocol(true)),
    );
    const updateSerialInterface = () => {
        const flow = scope.querySelector('[name="flow_control"]');
        const selectedInterface = scope.querySelector('[name="serial_interface"]:checked')?.value;
        const row = connections.find((c) => String(c.id) === selector.value);
        const direct = row?.transport === 'direct';
        const physicalSelected = ['rs232', 'rs485'].includes(selectedInterface);
        for (const name of ['baud_rate', 'data_bits', 'parity', 'stop_bits', 'flow_control']) {
            scope.querySelector(`[name="${name}"]`).disabled = !direct || !physicalSelected;
        }
        scope.closest('form').querySelector('button[type="submit"], button:not([type])').disabled =
            !row || (direct && !physicalSelected);
        const rs485 = selectedInterface === 'rs485';
        flow.querySelector('option[value="rtscts"]').disabled = rs485;
        if (rs485 && flow.value === 'rtscts') flow.value = 'none';
    };
    scope
        .querySelectorAll('[name="serial_interface"]')
        .forEach((field) => field.addEventListener('change', updateSerialInterface));
    const updateSerial = () => {
        const row = connections.find((c) => String(c.id) === selector.value);
        const direct = row?.transport === 'direct';
        scope.querySelector('.serial-physical').hidden = false;
        scope.querySelector('.serial-physical-heading').hidden = false;
        scope.querySelectorAll('[name="serial_interface"]').forEach((field) => {
            field.disabled = !direct;
            field.required = !!direct;
            field.checked = field.value === row?.settings.interface;
        });
        for (const name of ['baud_rate', 'data_bits', 'parity', 'stop_bits', 'flow_control']) {
            const field = scope.querySelector(`[name="${name}"]`);
            field.closest('.field').hidden = false;
            field.disabled = !direct;
            setValue(name, direct ? (row.settings[name] ?? '') : '');
        }
        protocolFields.forEach((field) => {
            if (field.value === 'modbus_ascii') field.disabled = !direct;
            if (field.value !== 'vendor')
                field.checked = !!row && field.value === (row.settings.protocol || 'modbus_rtu');
        });
        for (const name of [
            'response_timeout',
            'serial_retries',
            'serial_interval',
            'device_address',
        ]) {
            scope.querySelector(`[name="${name}"]`).disabled = !row;
        }
        scope.closest('form').querySelector('button[type="submit"], button:not([type])').disabled =
            !row;
        updateSerialProtocol();
        updateSerialInterface();
        setValue('connection_revision', row?.revision || '');
        if (row) {
            setValue('response_timeout', row.settings.timeout_ms / 1000);
            setValue('serial_retries', row.settings.retries);
        }
        const gateway = scope.querySelector('.serial-gateway');
        gateway.hidden = row?.transport !== 'rtu_tcp';
        if (!gateway.hidden) {
            const parts = row.endpoint.match(/^\[([^\]]+)\]:([0-9]+)$/);
            setValue('serial_gateway_address', parts?.[1] || '');
            setValue('serial_gateway_port', parts?.[2] || '');
        }
    };
    const savedSerialDraft =
        scope.closest('.protocol-item').dataset.saved === '1'
            ? [...scope.querySelectorAll('input:not([type=hidden]):not([readonly]), select')].map(
                  (field) => ({ field, value: field.value, checked: field.checked }),
              )
            : [];
    selector.addEventListener('change', updateSerial);
    updateSerial();
    savedSerialDraft.forEach(({ field, value, checked }) => {
        field.value = value;
        if (field.type === 'radio') field.checked = checked;
    });
    if (savedSerialDraft.length) {
        updateSerialProtocol();
        updateSerialInterface();
    }
}

// Use the URL fragment to switch between protocol and diagnostic wizard steps.
const protocolWorkspace = document.querySelector('#protocol-workspace');
if (
    protocolWorkspace &&
    !document.querySelector('#device-wizard') &&
    !document.querySelector('#protocol-defaults')
) {
    function showProtocolStep() {
        const diagnostics = location.hash === '#diagnostics';
        const graphs = location.hash === '#graphs';
        const dataQuery = location.hash === '#data-query';
        protocolWorkspace.hidden = diagnostics || graphs || dataQuery;
        document.querySelector('#device-data-queries').hidden = !dataQuery;
        document.querySelector('#device-graphs').hidden = !graphs;
        document.querySelector('#diagnostics').hidden = !diagnostics;
        document.querySelectorAll('[data-protocol-step]').forEach((item) => {
            const current =
                Number(item.dataset.protocolStep) ===
                (dataQuery ? 4 : graphs ? 3 : diagnostics ? 2 : 1);
            item.classList.toggle('current', current);
            if (current) item.setAttribute('aria-current', 'step');
            else item.removeAttribute('aria-current');
        });
        const previous = document.querySelector('#protocol-previous'),
            next = document.querySelector('#protocol-next');
        if (dataQuery) {
            previous.href = '#graphs';
            next.href = 'inventory/controllers/inventory.php';
            next.textContent = 'Done →';
        } else if (graphs) {
            previous.href = '#diagnostics';
            next.href = '#data-query';
            next.textContent = 'Next →';
        } else if (diagnostics) {
            previous.href = '#protocol';
            next.href = '#graphs';
            next.textContent = 'Next →';
        } else {
            previous.href = document.querySelector('.steps a').href;
            next.href = '#diagnostics';
            next.textContent = 'Next →';
        }
    }
    window.addEventListener('hashchange', showProtocolStep);
    showProtocolStep();
}

// Credential visibility is an explicit, local display choice.
function attachCredentialToggle(input) {
    if (input.closest('.password-wrap')) return;
    if (input.name === 'snmp_community' || input.closest('fieldset[disabled]')) return;
    const wrapper = document.createElement('span');
    wrapper.className = 'password-wrap';
    input.replaceWith(wrapper);
    wrapper.append(input);
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'password-toggle';
    toggle.innerHTML =
        '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 ' +
        '7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/><path class="password-eye-slash" ' +
        'd="m3 3 18 18"/></svg>';
    toggle.setAttribute('aria-pressed', 'false');
    if (input.hasAttribute('data-ssh-password')) {
        const setVisible = visible => {
            input.type = visible ? 'text' : 'password';
            const label = visible ? 'Hide password' : 'Show password';
            toggle.setAttribute('aria-pressed', String(visible));
            toggle.setAttribute('aria-label', label);
            toggle.dataset.tooltip = label;
        };
        const hide = () => setVisible(false);
        const panel = input.closest('#protocol-ssh');
        const form = input.form;
        const sync = () => {
            toggle.disabled = !input.value || input.disabled;
            if (toggle.disabled) hide();
        };
        toggle.addEventListener('click', event => {
            event.preventDefault();
            if (input.disabled || !input.value) return;
            const start = input.selectionStart, end = input.selectionEnd;
            setVisible(input.type === 'password');
            input.setSelectionRange(start, end);
        });
        input.addEventListener('input', sync);
        input.addEventListener('change', sync);
        form?.elements.auth_method?.addEventListener('change', hide);
        form?.addEventListener('submit', hide, true);
        form?.addEventListener('reset', () => { hide(); queueMicrotask(sync); });
        panel?.addEventListener('toggle', () => { if (!panel.open) hide(); });
        window.addEventListener('hashchange', hide);
        window.addEventListener('pagehide', hide);
        window.addEventListener('pageshow', sync);
        document.addEventListener('visibilitychange', () => { if (document.hidden) hide(); });
        hide();
        sync();
        wrapper.append(toggle);
        return;
    }
    const secretLabel = (input.dataset.coreSecret || input.name).replaceAll('_', ' ');
    toggle.setAttribute('aria-label', `Show ${secretLabel}`);
    toggle.addEventListener('click', async () => {
        if (input.disabled) return;
        const show = input.type === 'password';
        if (show && input.dataset.coreSecret && !input.value && !input.dataset.edited && input.closest('[data-core-item]')?.dataset.coreItem !== '0') {
            const section = input.closest('[data-snmp-preset]');
            const owner = document.querySelector('#device-type-editor');
            toggle.disabled = true;
            try {
                const response = await fetch('presets/controllers/presets.php?tab=device-type', {
                    method: 'POST',
                    body: new URLSearchParams({
                        action: 'reveal_type_snmp_secret',
                        __csrf_magic: owner.elements.__csrf_magic.value,
                        field: input.dataset.coreSecret,
                        preset: section.dataset.snmpPreset,
                        item: section.dataset.coreItem,
                        version: section.dataset.snmpVersion
                    })
                });
                if (!response.ok) throw new Error();
                const result = await response.json();
                if (section.hidden || !input.isConnected || input.dataset.edited) return;
                input.value = result.value;
            } catch {
                await icctShowMessage({title: 'SNMP credential', text: 'Could not load the selected credential.'});
                return;
            } finally {
                toggle.disabled = false;
            }
        }
        input.type = show ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(show));
        toggle.setAttribute(
            'aria-label',
            `${show ? 'Hide' : 'Show'} ${secretLabel}`,
        );
        toggle.dataset.tooltip = toggle.getAttribute('aria-label');
    });
    wrapper.append(toggle);
}
document.querySelectorAll('input[type="password"]').forEach(attachCredentialToggle);

// Keep row actions visible inside the viewport even when the table scrolls.
const rowMenus = Array.from(document.querySelectorAll('.row-menu'));
function closeRowMenus(except = null) {
    rowMenus.forEach((menu) => {
        if (menu !== except) menu.open = false;
    });
}
rowMenus.forEach((menu) => {
    menu.addEventListener('toggle', () => {
        const trigger = menu.querySelector('summary');
        trigger.setAttribute('aria-expanded', String(menu.open));
        if (!menu.open) return;
        closeRowMenus(menu);
        const panel = menu.querySelector('.row-menu-panel');
        const anchor = trigger.getBoundingClientRect();
        const left = Math.max(
            12,
            Math.min(anchor.right - panel.offsetWidth, innerWidth - panel.offsetWidth - 12),
        );
        const headerBottom =
            document.querySelector('.topbar')?.getBoundingClientRect().bottom || 72;
        const minTop = Math.max(12, headerBottom + 8);
        const below = anchor.bottom + 4;
        const above = anchor.top - panel.offsetHeight - 4;
        const preferredTop = below + panel.offsetHeight <= innerHeight - 12 ? below : above;
        const top = Math.max(minTop, Math.min(preferredTop, innerHeight - panel.offsetHeight - 12));
        panel.style.left = `${left}px`;
        panel.style.top = `${top}px`;
    });
});
document.addEventListener('click', (event) => {
    if (!event.target.closest('.row-menu')) closeRowMenus();
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        const open = rowMenus.find((menu) => menu.open);
        closeRowMenus();
        if (open) open.querySelector('summary').focus();
    }
});
window.addEventListener('resize', () => closeRowMenus());
document.addEventListener(
    'scroll',
    (event) => {
        if (!event.target.closest?.('.row-menu-panel')) closeRowMenus();
    },
    true,
);

// Auto-generate while the user has not supplied a manual short name.
const deviceName = document.querySelector('#device-form [name="description"]');
const shortType = document.querySelector('#device-form [name="device_type"]');
const shortName = document.querySelector('#device-form [name="short_name"]');
if (deviceName && shortName && !shortName.disabled) {
    let automatic = shortName.dataset.autoShort === '1';
    const generate = () => {
        const words = deviceName.value.match(/[A-Za-z0-9]+/g) || [];
        const type = (shortType?.value || '').toLowerCase(),
            initials = words.length === 1 ? words[0] : words.map((word) => word[0]).join('');
        if (/core.*(?:switch|sw)|(?:switch|sw).*core/i.test(deviceName.value)) return 'CORE SW';
        if (/core.*(?:switch|sw)|(?:switch|sw).*core/i.test(type)) {
            const id = Number(document.querySelector('#device-wizard')?.dataset.deviceId) || 0;
            return ('CSW-' + (id || initials.toUpperCase())).slice(0, 8);
        }
        const prefix = /switch|\bsw\b/.test(type)
            ? 'SW'
            : /router/.test(type)
              ? 'RTR'
              : /server/.test(type)
                ? 'SRV'
                : /sensor/.test(type)
                  ? 'SNS'
                  : '';
        if (prefix && words.length) {
            const id = Number(document.querySelector('#device-wizard')?.dataset.deviceId) || 0;
            return (prefix + '-' + (id || initials.toUpperCase())).slice(0, 8);
        }
        return words.length
            ? (words.length === 1 ? words[0] : words.map((word) => word[0]).join(''))
                  .slice(0, 8)
                  .toUpperCase()
            : deviceName.value.trim()
              ? 'DEVICE'
              : '';
    };
    const update = () => {
        if (automatic) shortName.value = generate();
    };
    deviceName.addEventListener('input', update);
    shortType?.addEventListener('change', update);
    shortName.addEventListener('input', () => {
        automatic = shortName.value.trim() === '';
    });
    shortName.addEventListener('blur', update);
    update();
}

// Searchable dropdowns keep the native select as the source of the saved value.
let searchableSelectId = 0;
window.icctMakeSearchableSelect = (
    templateSelect,
    templateLabel,
    pluralLabel,
    requiredSelection = false,
) => {
    const optionsId = `template-search-options-${++searchableSelectId}`;
    const field = templateSelect.closest('.field');
    const wrap = templateSelect.closest('.select-wrap');
    const trigger = document.createElement('button');
    trigger.type = 'button';
    trigger.className = 'template-select-trigger';
    trigger.setAttribute('role', 'combobox');
    trigger.setAttribute('aria-label', templateLabel);
    trigger.setAttribute('aria-expanded', 'false');
    trigger.setAttribute('aria-controls', optionsId);
    trigger.setAttribute('aria-haspopup', 'listbox');
    trigger.disabled = templateSelect.matches(':disabled');
    trigger.textContent = templateSelect.selectedOptions[0]?.textContent || 'None';
    const panel = document.createElement('div');
    panel.className = 'template-search-dropdown';
    // Older RHEL browsers may not implement the Popover API or its CSS selector.
    let usePopover =
        typeof panel.showPopover === 'function' && typeof panel.hidePopover === 'function';
    let templatesOpen = false;
    panel.hidden = true;
    if (usePopover) panel.setAttribute('popover', 'manual');
    const search = document.createElement('input');
    search.type = 'search';
    search.placeholder = `Search ${pluralLabel.toLowerCase()}`;
    search.setAttribute('aria-label', search.placeholder);
    search.autocomplete = 'off';
    const list = document.createElement('div');
    list.id = optionsId;
    list.className = 'template-search-options';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', pluralLabel);
    const empty = document.createElement('p');
    empty.textContent = `No matching ${pluralLabel.toLowerCase()}`;
    empty.setAttribute('role', 'status');
    empty.hidden = true;
    panel.append(search, list, empty);
    document.body.append(panel);
    wrap.hidden = true;
    field.append(trigger);
    function closeTemplates(restoreFocus = false) {
        if (!templatesOpen) return;
        if (usePopover) panel.hidePopover();
        templatesOpen = false;
        panel.classList.remove('is-open');
        panel.hidden = true;
        trigger.setAttribute('aria-expanded', 'false');
        if (restoreFocus) trigger.focus();
    }
    function renderTemplates() {
        list.replaceChildren();
        const query = search.value.trim().toLowerCase();
        let lastGroup;
        Array.from(templateSelect.options)
            .filter((option) => {
                const group = option.closest('optgroup')?.label || '';
                return (
                    (!requiredSelection || !option.disabled) &&
                    `${group} ${option.textContent}`.toLowerCase().includes(query)
                );
            })
            .forEach((option) => {
                const group = option.closest('optgroup')?.label;
                if (group && group !== lastGroup) {
                    const heading = document.createElement('small');
                    heading.className = 'template-search-group';
                    heading.textContent = group;
                    list.append(heading);
                }
                lastGroup = group;
                const choice = document.createElement('button');
                choice.type = 'button';
                choice.setAttribute('role', 'option');
                const presetSelected = option.dataset.presetSelected === 'true';
                choice.setAttribute('aria-selected', String(option.selected || presetSelected));
                if (presetSelected) choice.dataset.presetSelected = 'true';
                choice.textContent = option.textContent;
                choice.disabled = option.disabled;
                if (requiredSelection) {
                    // Chrome on macOS can blur the search before a pointer click reaches the option.
                    choice.addEventListener('mousedown', (event) => event.preventDefault());
                }
                choice.addEventListener('click', () => {
                    templateSelect.value = option.value;
                    if (requiredSelection) {
                        templateSelect.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    templateSelect.dispatchEvent(new Event('change', { bubbles: true }));
                    trigger.textContent = option.textContent;
                    closeTemplates(true);
                });
                list.append(choice);
            });
        empty.hidden = list.children.length !== 0;
    }
    trigger.addEventListener('click', (event) => {
        event.preventDefault();
        if (templatesOpen) {
            closeTemplates();
            return;
        }
        search.value = '';
        renderTemplates();
        const rect = trigger.getBoundingClientRect();
        const height = Math.min(300, Math.max(rect.top - 12, innerHeight - rect.bottom - 12));
        const width = Math.min(Math.max(rect.width, 280), innerWidth - 24);
        panel.style.width = `${width}px`;
        panel.style.left = `${Math.max(12, Math.min(rect.left, innerWidth - width - 12))}px`;
        panel.style.maxHeight = `${height}px`;
        panel.style.top = `${innerHeight - rect.bottom >= height + 8 ? rect.bottom + 4 : Math.max(8, rect.top - height - 4)}px`;
        panel.hidden = false;
        panel.classList.add('is-open');
        if (usePopover) {
            try {
                panel.showPopover();
            } catch (_) {
                usePopover = false;
                panel.removeAttribute('popover');
            }
        }
        templatesOpen = true;
        trigger.setAttribute('aria-expanded', 'true');
        search.focus();
    });
    search.addEventListener('input', renderTemplates);
    panel.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeTemplates(true);
        }
        if (event.key === 'Enter' && event.target === search) {
            event.preventDefault();
            list.querySelector('button:not(:disabled)')?.click();
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const options = Array.from(list.querySelectorAll('button:not(:disabled)'));
            const index = options.indexOf(document.activeElement);
            options[
                Math.max(
                    0,
                    Math.min(options.length - 1, index + (event.key === 'ArrowDown' ? 1 : -1)),
                )
            ]?.focus();
        }
    });
    const listeners = new AbortController();
    const options = { signal: listeners.signal };
    templateSelect.addEventListener(
        'change',
        () => {
            trigger.textContent = templateSelect.selectedOptions[0]?.textContent || 'None';
            trigger.disabled = templateSelect.matches(':disabled');
        },
        options,
    );
    if (requiredSelection) {
        templateSelect.addEventListener(
            'invalid',
            (event) => {
                event.preventDefault();
                if (
                    templateSelect.form?.querySelector(':invalid:not(fieldset)') === templateSelect
                ) {
                    queueMicrotask(() => trigger.focus());
                }
            },
            options,
        );
        panel.addEventListener(
            'focusout',
            () =>
                queueMicrotask(() => {
                    if (!panel.contains(document.activeElement)) closeTemplates();
                }),
            options,
        );
    }
    document.addEventListener(
        'click',
        (event) => {
            if (!panel.contains(event.target) && !trigger.contains(event.target)) closeTemplates();
        },
        options,
    );
    field
        .closest('.device-fields, .graphs-page')
        ?.addEventListener('scroll', () => closeTemplates(), options);
    window.addEventListener('resize', () => closeTemplates(), options);
    return () => {
        closeTemplates();
        listeners.abort();
        panel.remove();
    };
};
document
    .querySelectorAll('#device-form [name="host_template_id"], [data-searchable-template]')
    .forEach((select) => {
        const label = select.dataset.searchableTemplate || 'Device Template';
        window.icctMakeSearchableSelect(
            select,
            label,
            label === 'Data Query' ? 'Data Queries' : `${label}s`,
        );
    });

// Saved presets populate device type choices for the selected segment.
const typeProfileData = document.querySelector('#device-type-profiles');
if (typeProfileData) {
    const profiles = JSON.parse(typeProfileData.textContent);
    const segment = document.querySelector('#device-form [name="category_id"]');
    const type = document.querySelector('#device-form [name="device_type"]');
    const updateTypes = () => {
        const saved = type.value;
        type.replaceChildren(new Option('None', ''));
        const names = [
            ...new Set(
                profiles.filter((p) => String(p.category_id) === segment.value).map((p) => p.name),
            ),
        ].sort((a, b) => a.localeCompare(b));
        for (const name of names) type.add(new Option(name, name));
        type.value = names.includes(saved) ? saved : '';
        if (type.value !== saved) type.dispatchEvent(new Event('change', { bubbles: true }));
    };
    segment.addEventListener('change', updateTypes);
    // Server-rendered choices preserve the saved selection on first render.
}

// A changed endpoint cannot keep auto-observed identity belonging to the previous IP.
const identityEndpoint = document.querySelector('#identity-endpoint');
if (identityEndpoint) {
    const endpoint = JSON.parse(identityEndpoint.textContent);
    const hostname = document.querySelector('#device-form [name="hostname"]');
    const fields = Array.from(document.querySelectorAll('[data-identity-auto="1"]'));
    fields.forEach((field) =>
        field.addEventListener('input', () => {
            field.dataset.identityAuto = '0';
        }),
    );
    hostname.addEventListener('input', () => {
        if (hostname.value.trim() !== endpoint)
            fields.forEach((field) => {
                if (field.dataset.identityAuto === '1') field.value = '';
            });
    });
}

// Match the installed device form: SNMP checks retain timeout/retry settings,
// while only checks that include ping expose the ping method selector.
const availabilityControl = document.querySelector('[name="availability_method"]');
if (availabilityControl) {
    const updateAvailabilityFields = () => {
        const method = availabilityControl.value;
        const usesPing = ['1', '3', '4'].includes(method);
        for (const name of ['ping_method', 'ping_timeout', 'ping_retries']) {
            const control = document.querySelector(`[name="${name}"]`);
            if (!control) continue;
            const visible = name === 'ping_method' ? usesPing : method !== '0';
            control.closest('.field').hidden = !visible;
            // Omit hidden controls rather than replacing their saved settings.
            control.disabled = !visible || !!control.closest('fieldset[disabled]');
        }
    };
    availabilityControl.addEventListener('change', updateAvailabilityFields);
    updateAvailabilityFields();
}

// Discovery defaults persist immediately; collection continues in the background.
document.querySelectorAll('[data-discovery-switch]').forEach((field) => {
    field.addEventListener('change', () => {
        const form = document.getElementById(field.dataset.discoverySwitch);
        form.elements.enabled.value = field.checked ? '1' : '0';
        form.requestSubmit();
    });
});

// Preset switches save state independently, preserving all configured parameters.
const presetStatesNode = document.querySelector('#protocol-preset-states');
if (presetStatesNode) {
    Object.entries(JSON.parse(presetStatesNode.textContent)).forEach(([protocol, enabled]) => {
        const section = document.getElementById('protocol-' + protocol);
        if (!section) return;
        const summary = section.querySelector('summary');
        const label = document.createElement('label');
        label.className = 'protocol-enable';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'switch-input';
        checkbox.setAttribute('role', 'switch');
        checkbox.setAttribute('aria-label', `Enable ${protocol === 'snmp_notifications' ? 'SNMP Traps' : protocol.toUpperCase()} protocol`);
        checkbox.checked = enabled;
        const track = document.createElement('span');
        track.className = 'switch-track';
        track.setAttribute('aria-hidden', 'true');
        label.append(checkbox, track);
        summary.insertBefore(label, summary.querySelector('.delete-protocol'));
        label.addEventListener('click', event => event.stopPropagation());
        const content = section.querySelector('.protocol-content');
        const fields = document.createElement('fieldset');
        fields.className = 'protocol-parameters';
        fields.disabled = !enabled;
        while (content.firstChild) fields.append(content.firstChild);
        content.append(fields);
        section.classList.toggle('protocol-disabled', !enabled);
        checkbox.addEventListener('change', () => {
            const form = document.getElementById('toggle-protocol-preset-form');
            form.elements.preset_protocol.value = protocol;
            form.elements.enabled.value = checkbox.checked ? '1' : '0';
            form.requestSubmit();
        });
    });
}

// Persisted per-device enable controls keep parameters visible but inactive.
const protocolStatesNode = document.querySelector('#protocol-states');
if (protocolStatesNode) {
    const states = JSON.parse(protocolStatesNode.textContent);
    Object.entries(states).forEach(([protocol, enabled]) => {
        const section = document.querySelector(`#protocol-${protocol}`);
        if (!section) return;
        const summary = section.querySelector('summary, .protocol-heading');
        const label = document.createElement('label');
        label.className = 'protocol-enable';
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.className = 'switch-input';
        checkbox.setAttribute('role', 'switch');
        const newDiscovery = ['cdp', 'lldp'].includes(protocol) && section.dataset.saved !== '1' && !document.querySelector('#device-wizard');
        checkbox.checked = newDiscovery ? false : enabled;
        checkbox.setAttribute('aria-label', `Enable ${protocol === 'snmp_notifications' ? 'SNMP Traps' : protocol.toUpperCase()} protocol`);
        checkbox.dataset.tooltip = `Enable or disable ${protocol === 'snmp_notifications' ? 'SNMP Traps' : protocol.toUpperCase()} for this device`;
        const track = document.createElement('span');
        track.className = 'switch-track';
        track.setAttribute('aria-hidden', 'true');
        label.append(checkbox, track);
        summary.insertBefore(label, summary.querySelector('.delete-protocol'));
        const content = section.querySelector('.protocol-content');
        const fields = document.createElement('fieldset');
        fields.className = 'protocol-parameters';
        fields.disabled = !enabled;
        while (content.firstChild) fields.append(content.firstChild);
        content.append(fields);
        section.classList.toggle('protocol-disabled', !enabled);
        section.dataset.enabled = enabled ? '1' : '0';
        label.addEventListener('click', (event) => event.stopPropagation());
        checkbox.addEventListener('change', async () => {
            const next = checkbox.checked;
            if (newDiscovery && next) {
                section.querySelector('form').requestSubmit();
                return;
            }
            if (document.querySelector('#device-wizard') || section.dataset.saved !== '1') {
                fields.disabled = !next;
                section.classList.toggle('protocol-disabled', !next);
                section.dataset.enabled = next ? '1' : '0';
                // Unsaved panels may be enabled locally, but cannot create a persisted disabled assignment.
                return;
            }
            checkbox.disabled = true;
            const accepted = await icctShowMessage({
                title: next ? 'Enable protocol' : 'Disable protocol',
                text: `${next ? 'Enable' : 'Disable'} ${protocol.toUpperCase()} for this device? Saved parameters will be retained.`,
                confirm: true,
                accept: next ? 'Enable' : 'Disable',
            });
            if (!accepted) {
                checkbox.checked = section.dataset.enabled === '1';
                checkbox.disabled = false;
                return;
            }
            const form = document.querySelector('#toggle-protocol-form');
            if (form.dataset.staticPreview) {
                fields.disabled = !next;
                section.classList.toggle('protocol-disabled', !next);
                section.dataset.enabled = next ? '1' : '0';
                checkbox.disabled = false;
            }
            form.elements.protocol.value = protocol;
            form.elements.enabled.value = next ? '1' : '0';
            form.requestSubmit();
        });
    });
}

// Show only parameters used by the selected native diagnostics, preserving hidden values.
const diagnosticSettings = document.querySelector('.diagnostics-settings');
if (diagnosticSettings) {
    const dependencies = {
        ping_count: ['ping', 'arp'],
        trace_hops: [
            'traceroute',
            'traceroute_icmp',
            'traceroute_tcp',
            'pathchar',
        ],
        bandwidth_seconds: ['iperf3', 'iperf3_udp', 'netperf'],
        pathchar_hops: ['pathchar'],
        pathchar_timeout: ['pathchar'],
    };
    const traceGroup = diagnosticSettings.querySelector('[data-traceroute-group]');
    const traceMethods = [
        ...diagnosticSettings.querySelectorAll('input[name="diagnostic_tools[]"]'),
    ].filter((input) => input.value.startsWith('traceroute'));
    traceGroup?.addEventListener('change', () => {
        traceMethods.forEach((input) => {
            input.checked = traceGroup.checked;
        });
    });
    const iperfGroup = diagnosticSettings.querySelector('[data-iperf-group]');
    const iperfMethods = [
        ...diagnosticSettings.querySelectorAll('input[name="diagnostic_tools[]"]'),
    ].filter((input) => ['iperf3', 'iperf3_udp'].includes(input.value));
    iperfGroup?.addEventListener('change', () => {
        iperfMethods.forEach((input) => {
            input.checked = iperfGroup.checked;
        });
    });
    const updateDiagnostics = () => {
        if (traceGroup) {
            const checked = traceMethods.filter((input) => input.checked).length;
            traceGroup.checked = checked === traceMethods.length && checked > 0;
            traceGroup.indeterminate = checked > 0 && checked < traceMethods.length;
        }
        if (iperfGroup) {
            const checked = iperfMethods.filter((input) => input.checked).length;
            iperfGroup.checked = checked === iperfMethods.length && checked > 0;
            iperfGroup.indeterminate = checked > 0 && checked < iperfMethods.length;
        }
        const selected = [
            ...diagnosticSettings.querySelectorAll('input[type=checkbox]:checked'),
        ].map((input) => input.value);
        Object.entries(dependencies).forEach(([name, methods]) => {
            const sections = diagnosticSettings.querySelectorAll(
                `[data-diagnostic-parameter="${name}"]`,
            );
            sections.forEach((section) => {
                const inactive = !methods.some((method) => selected.includes(method));
                const input = section.querySelector('input');
                input.disabled = inactive;
                section.classList.toggle('diagnostic-inactive', inactive);
                // Disabled fields still retain their configured value when other methods are saved.
                let retained = section.querySelector('input[type=hidden]');
                if (!retained) {
                    retained = document.createElement('input');
                    retained.type = 'hidden';
                    retained.name = name;
                    section.append(retained);
                }
                retained.value = input.value;
                retained.disabled = !inactive;
            });
        });
    };
    diagnosticSettings.addEventListener('input', (event) => {
        const input = event.target;
        if (!input.matches('input[type="number"]')) return;
        diagnosticSettings
            .querySelectorAll(`input[type="number"][name="${input.name}"]`)
            .forEach((peer) => {
                peer.value = input.value;
            });
        updateDiagnostics();
    });
    diagnosticSettings.addEventListener('change', updateDiagnostics);
    updateDiagnostics();
}

// Confirm the clone action before opening its explicitly unsaved review form.
document.querySelectorAll('[data-clone-device]').forEach((link) => {
    link.addEventListener('click', async (event) => {
        event.preventDefault();
        const accepted = await icctShowMessage({
            title: 'Clone Device',
            text: `Clone ${link.dataset.deviceName}? Review the copied settings and enter a new hostname/IP address before creating the device.`,
            confirm: true,
            accept: 'Continue',
        });
        if (accepted) location.href = link.href;
    });
});

// Removing a graph association follows the same confirmation popup as other plugin actions.
document.querySelectorAll('[data-remove-graph-template]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const accepted = await icctShowMessage({
            title: 'Remove Graph Template',
            text: `Remove ${form.dataset.templateName} from this device? Existing graphs and data will remain saved.`,
            confirm: true,
            danger: true,
            accept: 'Remove',
        });
        if (!accepted) return;
        if (form.dataset.staticPreview) {
            form.closest('.graph-association, tr').remove();
            icctShowMessage({
                title: 'Graph template removed',
                text: `${form.dataset.templateName} removed from this preview. Live graphs and data are unchanged.`,
            });
        } else HTMLFormElement.prototype.submit.call(form);
    });
});

// Native query removal uses the shared confirmation dialog.
document.querySelectorAll('[data-remove-data-query]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const accepted = await icctShowMessage({
            title: 'Remove Data Query',
            text: `Remove ${form.dataset.queryName} from this device? Existing graphs and data sources remain saved.`,
            confirm: true,
            danger: true,
            accept: 'Remove',
        });
        if (!accepted) return;
        if (form.dataset.staticPreview) {
            form.closest('tr').remove();
            icctShowMessage({
                title: 'Data query removed',
                text: 'Association removed from this preview. Live device configuration is unchanged.',
            });
        } else HTMLFormElement.prototype.submit.call(form);
    });
});
// Re-index method changes are staged by wizard.js; selecting a method never submits or shows save feedback.

// Preserve unsaved panel visibility if a legacy native form returns a validation error.
document.querySelectorAll('.protocol-item form').forEach((form) =>
    form.addEventListener('submit', () => {
        form.querySelectorAll('[name="draft_protocols[]"]').forEach((input) => input.remove());
        document.querySelectorAll('.protocol-item:not([hidden])').forEach((panel) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'draft_protocols[]';
            input.value = panel.id.replace('protocol-', '');
            form.append(input);
        });
    }),
);

// Graph template selection floats above the existing accordion list.
const graphAddButton = document.querySelector('.add-graph-button');
const graphAddPanel = document.querySelector('#graph-add-panel');
if (graphAddButton && graphAddPanel) {
    const closeGraphAdd = () => {
        graphAddPanel.hidden = true;
        graphAddButton.setAttribute('aria-expanded', 'false');
    };
    graphAddButton.addEventListener('click', () => {
        graphAddPanel.hidden = !graphAddPanel.hidden;
        graphAddButton.setAttribute('aria-expanded', String(!graphAddPanel.hidden));
    });
    document.addEventListener('click', (event) => {
        if (!event.target.closest('.graph-add-control, .template-search-dropdown')) closeGraphAdd();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !graphAddPanel.hidden) {
            closeGraphAdd();
            graphAddButton.focus();
        }
    });
    window.addEventListener('hashchange', closeGraphAdd);
}

// Data query selection shares the graph add control and keeps native form actions.
const queryAddButton = document.querySelector('.add-data-query-button');
const queryAddPanel = document.querySelector('#data-query-add-panel');
if (queryAddButton && queryAddPanel) {
    const closeQueryAdd = () => {
        queryAddPanel.hidden = true;
        queryAddButton.setAttribute('aria-expanded', 'false');
    };
    queryAddButton.addEventListener('click', () => {
        queryAddPanel.hidden = !queryAddPanel.hidden;
        queryAddButton.setAttribute('aria-expanded', String(!queryAddPanel.hidden));
    });
    document.addEventListener('click', (event) => {
        if (!event.target.closest('.data-query-add-control, .template-search-dropdown'))
            closeQueryAdd();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !queryAddPanel.hidden) {
            closeQueryAdd();
            queryAddButton.focus();
        }
    });
    window.addEventListener('hashchange', closeQueryAdd);
}

// Reserve the real header height when the responsive header wraps.
const applicationHeader = document.querySelector('.topbar');
if (applicationHeader) {
    const reserveHeaderSpace = () =>
        document.body.style.setProperty(
            '--app-header-height',
            `${applicationHeader.getBoundingClientRect().height}px`,
        );
    reserveHeaderSpace();
    if (typeof ResizeObserver === 'function')
        new ResizeObserver(reserveHeaderSpace).observe(applicationHeader);
    else window.addEventListener('resize', reserveHeaderSpace);
}

// Dismiss Syslog option menus without collapsing their protocol section.
const pendingProtocolMenus = [...document.querySelectorAll('.pending-protocol-options')];
pendingProtocolMenus.forEach((menu) => {
    menu.querySelector('summary').addEventListener('click', () => {
        if (!menu.open)
            pendingProtocolMenus.forEach((other) => {
                if (other !== menu) other.open = false;
            });
    });
    menu.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menu.open) {
            event.preventDefault();
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
});
document.addEventListener('click', (event) => {
    pendingProtocolMenus.forEach((menu) => {
        if (!menu.contains(event.target)) menu.open = false;
    });
});

// Presets hold reusable settings; credentials and endpoints are always entered on each device.
const protocolDefaultEditor = document.querySelector('#protocol-defaults');
if (protocolDefaultEditor) {
    protocolDefaultEditor
        .querySelectorAll(
            'input[type=password], input[type=file], [name=connection_id], [name=device_address]',
        )
        .forEach((field) => {
            if (field.hasAttribute('data-core-secret')) return;
            field.disabled = true;
            field.closest('.field, .ssh-private-key, .upload-zone')?.setAttribute('hidden', '');
        });
    protocolDefaultEditor.querySelector('.ssh-private-key')?.setAttribute('hidden', '');
}
// Discovery timings belong to the device and are shared by its protocol forms.
const discoveryTimingNames = new Set(['interval_seconds', 'refresh_seconds']);
const syncDiscoveryTiming = (field) => {
    document.querySelectorAll('#protocol-workspace form').forEach((form) => {
        if (
            form.elements.action?.value === 'discovery' &&
            form !== field.form &&
            form.elements[field.name]
        ) {
            form.elements[field.name].value = field.value;
        }
    });
};
document.querySelector('#device-wizard')?.addEventListener('input', (event) => {
    const field = event.target;
    if (
        discoveryTimingNames.has(field.name) &&
        field.form?.elements.action?.value === 'discovery'
    ) {
        let pending = false;
        document
            .querySelectorAll('#protocol-workspace form[data-discovery-timing-source]')
            .forEach((form) => {
                pending ||= form.dataset.presetSyncPending === '1';
                delete form.dataset.discoveryTimingSource;
                delete form.dataset.presetSyncPending;
            });
        field.form.dataset.discoveryTimingSource = '1';
        if (pending) field.form.dataset.presetSyncPending = '1';
        syncDiscoveryTiming(field);
    }
});
const protocolDefaultData = document.querySelector('#protocol-default-values');
if (protocolDefaultData) {
    const defaults = JSON.parse(protocolDefaultData.textContent);
    const overrides = JSON.parse(
        document.querySelector('#protocol-device-overrides')?.textContent || '{}',
    );
    const inheritance = JSON.parse(
        document.querySelector('#protocol-inheritance')?.textContent || '{}',
    );
    const copied = new Set();
    const dirty = new Map();
    const previousVariants = new Map();
    const newDevice = document.querySelector('#device-wizard')?.dataset.deviceId === '0';
    const discoveryPresets = new Set(['snmp_discovery', 'lldp', 'cdp']);
    let discoveryPreset = inheritance.discoveryPreset || '';
    const sectionFor = (protocol) =>
        document.getElementById('protocol-' + (protocol === 'snmp_discovery' ? 'snmp' : protocol));
    const formFor = (protocol) =>
        sectionFor(protocol)?.querySelector(
            protocol === 'snmp_discovery' ? '#snmp-discovery-policy' : 'form',
        );
    const controlsFor = (form, name) => [...form.elements].filter((field) => field.name === name);
    const controlValue = (controls) => {
        const first = controls[0];
        if (!first) return undefined;
        if (first.type === 'radio') return controls.find((field) => field.checked)?.value || '';
        if (first.type === 'checkbox') return first.checked ? '1' : '0';
        return first.value;
    };
    const matches = (current, preset, type) =>
        String(current) === String(preset) ||
        (type === 'number' &&
            current !== '' &&
            preset !== '' &&
            Number.isFinite(Number(current)) &&
            Number(current) === Number(preset));
    for (const protocol of Object.keys(defaults)) {
        const form = formFor(protocol);
        if (!form) continue;
        dirty.set(protocol, new Set());
        for (const eventName of ['input', 'change']) {
            form.addEventListener(eventName, (event) => {
                if (event.isTrusted && event.target.name)
                    dirty.get(protocol).add(event.target.name);
            });
        }
    }
    const copyDefaults = (protocol, switching = false) => {
        // NTP is loaded from its saved assignment/type snapshot or explicit named picker.
        // The legacy default copier must not overwrite those values on page load.
        if (protocol === 'ntp' || protocol === 'snmp_notifications') return;
        const section = sectionFor(protocol);
        const form = formFor(protocol);
        if (!form || (!switching && copied.has(protocol)) || !defaults[protocol]) return;
        const isDiscovery = discoveryPresets.has(protocol);
        const saved =
            !newDevice &&
            (isDiscovery ? !!inheritance.discoveryPreset : section.dataset.saved === '1');
        const variantField = inheritance.variants?.[protocol]?.field;
        const variant =
            (saved || switching) && variantField
                ? controlValue(controlsFor(form, variantField))
                : 'default';
        const profile = inheritance.profiles?.[protocol]?.[variant];
        // A selected version or authentication mode belongs to the device.
        if ((saved || switching) && variantField && !profile) return;
        const values = profile || defaults[protocol];
        const priorVariant = switching ? previousVariants.get(protocol) : variant;
        const baseline = inheritance.baseline?.[protocol]?.[priorVariant] || {};
        const priorProfile = inheritance.profiles?.[protocol]?.[priorVariant] || {};
        if (isDiscovery) form.dataset.discoveryTimingSource = '1';
        for (const [name, value] of Object.entries(values)) {
            const deviceChoice =
                (protocol === 'ntp' && name === 'method') ||
                (saved && protocol === 'serial' && name === 'serial_interface') ||
                ((saved || switching) && name === variantField);
            if (
                deviceChoice ||
                overrides[protocol]?.includes(name) ||
                dirty.get(protocol)?.has(name)
            )
                continue;
            const controls = controlsFor(form, name);
            const previous = controlValue(controls);
            const type = controls[0]?.type;
            if (previous === undefined || matches(previous, value, type)) continue;
            // For legacy devices without an override record, require a match with the old preset.
            if (
                saved &&
                overrides[protocol] == null &&
                !matches(previous, baseline[name], type) &&
                !(switching && matches(previous, priorProfile[name], type))
            )
                continue;
            controls.forEach((field) => {
                if (field.type === 'radio') field.checked = String(field.value) === String(value);
                else if (field.type === 'checkbox') field.checked = String(value) === '1';
                else field.value = String(value);
                if (protocol === 'syslog')
                    field.dispatchEvent(new Event('input', { bubbles: true }));
                if (isDiscovery) syncDiscoveryTiming(field);
            });
            if (saved) form.dataset.presetSyncPending = '1';
        }
        if (variantField)
            previousVariants.set(protocol, controlValue(controlsFor(form, variantField)));
        copied.add(protocol);
        // SNMP presets can change which ping fields the device wizard must submit.
        form.querySelector('[name=availability_method]')?.dispatchEvent(
            new Event('change', { bubbles: true }),
        );
        form.querySelector('[name=snmp_version]:checked')?.dispatchEvent(
            new Event('change', { bubbles: true }),
        );
        form.querySelector('[name=auth_method]')?.dispatchEvent(
            new Event('change', { bubbles: true }),
        );
        form.querySelector('[name=serial_interface]:checked')?.dispatchEvent(
            new Event('change', { bubbles: true }),
        );
    };
    for (const protocol of Object.keys(defaults)) {
        if (!discoveryPresets.has(protocol)) copyDefaults(protocol);
        const variantField = inheritance.variants?.[protocol]?.field;
        if (variantField)
            formFor(protocol)?.addEventListener('change', (event) => {
                if (event.isTrusted && event.target.name === variantField)
                    copyDefaults(protocol, true);
            });
    }
    if (!discoveryPreset) {
        discoveryPreset =
            ['lldp', 'cdp'].find((protocol) => sectionFor(protocol)?.hidden === false) || '';
    }
    if (discoveryPreset) copyDefaults(discoveryPreset);
    document.querySelector('#confirm-protocols')?.addEventListener('click', () => {
        const selected = [...document.querySelectorAll('[data-protocol-target]:checked')].map(
            (option) => option.dataset.protocolTarget,
        );
        for (const protocol of selected) {
            if (!discoveryPresets.has(protocol)) copyDefaults(protocol);
        }
        if (!discoveryPreset) {
            discoveryPreset =
                selected.find((protocol) => discoveryPresets.has(protocol)) ||
                (selected.includes('snmp') ? 'snmp_discovery' : '');
            if (discoveryPreset) copyDefaults(discoveryPreset);
        }
    });
    document.querySelector('[name=connection_id]')?.addEventListener('change', () => {
        const section = document.getElementById('protocol-serial');
        if (section?.hidden) return;
        copied.delete('serial');
        section
            .querySelector('[name=serial_interface]:checked')
            ?.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

// Read-only device tabs never submit configuration or start diagnostics.
(() => {
    const tabs = [...document.querySelectorAll('[data-device-view-tab]')];
    if (!tabs.length) return;
    const panels = [...document.querySelectorAll('[data-device-view-panel]')];
    const available = new Set(panels.map((panel) => panel.dataset.deviceViewPanel));
    const fallback = available.has('details') ? 'details' : 'ntp';
    // Preserve links to panels served by a separate request and the focused NTP route.
    tabs.forEach((tab) => {
        const key = tab.dataset.deviceViewTab;
        if (key === 'ntp' || !available.has(key)) return;
        const url = new URL(location.href);
        url.hash = 'view-' + key;
        tab.href = url.href;
    });
    const render = () => {
        const requested = location.hash.replace('#view-', '');
        const active = available.has(requested) ? requested : fallback;
        tabs.forEach((tab) => {
            const selected = tab.dataset.deviceViewTab === active;
            tab.classList.toggle('current', selected);
            if (selected) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
        });
        panels.forEach((panel) => {
            panel.hidden = panel.dataset.deviceViewPanel !== active;
        });
    };
    window.addEventListener('hashchange', render);
    render();
})();

// Close the protocol picker after opening the shared diagnostic dialog.
document.addEventListener('click', (event) => {
    const link = event.target.closest('.device-diagnostic-menu a[data-tool]');
    if (link) link.closest('details').open = false;
});

// Filter only ACL-authorized graphs rendered for the selected device.
(() => {
    const grid = document.querySelector('#device-view-graphs');
    if (!grid) return;
    const field = (name) => document.querySelector('#device-graph-' + name);
    const names = ['search', 'columns', 'limit', 'thumbnails', 'preset', 'from', 'to'];
    const graphs = [...grid.querySelectorAll('figure')];
    let page = 1,
        range = null;
    const status = field('filter-status');
    const key =
        'icct.graph.filters.' + document.querySelector('.device-graph-controls').dataset.deviceId;
    const localDate = (stamp) => {
        const d = new Date(stamp);
        return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    };
    const setPreset = () => {
        if (field('preset').value === 'custom') return;
        const end = Date.now();
        field('to').value = localDate(end);
        field('from').value = localDate(end - Number(field('preset').value) * 1000);
    };
    const render = () => {
        const query = field('search').value.trim().toLowerCase();
        const matches = graphs.filter((g) =>
            g.querySelector('figcaption').textContent.toLowerCase().includes(query),
        );
        const size = Number(field('limit').value) || 10,
            pages = Math.max(1, Math.ceil(matches.length / size));
        page = Math.max(1, Math.min(page, pages));
        graphs.forEach((g) => (g.hidden = true));
        matches.slice((page - 1) * size, page * size).forEach((g) => (g.hidden = false));
        grid.style.setProperty(
            '--graph-columns',
            Math.max(1, Math.min(6, Number(field('columns').value))),
        );
        grid.dataset.columns = field('columns').value;
        grid.classList.toggle('graph-thumbnails', field('thumbnails').checked);
        field('count').textContent = matches.length
            ? `${(page - 1) * size + 1}–${Math.min(page * size, matches.length)} of ${matches.length} matching graphs (${graphs.length} total)`
            : `0 of ${graphs.length} graphs`;
        field('empty').hidden = !graphs.length || matches.length > 0;
        field('page').textContent = `Page ${page} of ${pages}`;
        field('prev').disabled = page === 1;
        field('next').disabled = page === pages;
    };
    const applyRange = (visibleOnly = false) => {
        const start = Math.floor(new Date(field('from').value).getTime() / 1000),
            end = Math.floor(new Date(field('to').value).getTime() / 1000);
        if (!Number.isFinite(start) || !Number.isFinite(end) || start >= end || start < 0) {
            status.textContent = 'Choose a valid start and end time; From must be earlier than To.';
            return false;
        }
        range = { start, end };
        graphs.forEach((g) => {
            if ((visibleOnly === true && g.hidden) || g.dataset.realtime === 'true') return;
            const image = g.querySelector('.device-graph-image img');
            const url = new URL(image.src, location.href);
            url.searchParams.set('graph_start', start);
            url.searchParams.set('graph_end', end);
            url.searchParams.set('_refresh', Date.now());
            if (field('thumbnails').checked) {
                url.searchParams.set('graph_width', '250');
                url.searchParams.set('graph_height', '80');
                url.searchParams.set('graph_nolegend', 'true');
            } else
                ['graph_width', 'graph_height', 'graph_nolegend'].forEach((k) =>
                    url.searchParams.delete(k),
                );
            image.src = url.href;
            g.querySelectorAll('a').forEach((a) => {
                const u = new URL(a.href, location.href);
                if (/\/(graph.php|graph_xport.php)$/.test(u.pathname)) {
                    u.searchParams.set('graph_start', start);
                    u.searchParams.set('graph_end', end);
                    a.href = u.href;
                }
            });
        });
        status.textContent = '';
        return true;
    };
    setPreset();
    try {
        const saved = JSON.parse(localStorage.getItem(key));
        if (saved) {
            ['search', 'columns', 'limit', 'preset'].forEach((n) => {
                if (
                    saved[n] !== undefined &&
                    (n === 'search' || [...field(n).options].some((o) => o.value === saved[n]))
                )
                    field(n).value = saved[n];
            });
            field('thumbnails').checked = saved.thumbnails === true;
            if (saved.preset === 'custom') {
                field('from').value = saved.from || '';
                field('to').value = saved.to || '';
            } else setPreset();
        }
    } catch {}
    ['search', 'columns', 'limit'].forEach((n) =>
        field(n).addEventListener(n === 'search' ? 'input' : 'change', () => {
            page = 1;
            render();
        }),
    );
    field('thumbnails').addEventListener('change', () => {
        render();
        applyRange();
    });
    field('preset').addEventListener('change', () => {
        setPreset();
        applyRange();
    });
    ['from', 'to'].forEach((n) =>
        field(n).addEventListener('change', () => {
            field('preset').value = 'custom';
        }),
    );
    field('refresh').addEventListener('click', () => {
        setPreset();
        applyRange();
        render();
    });
    ['earlier', 'later'].forEach((n) =>
        field(n).addEventListener('click', () => {
            if (!applyRange()) return;
            const shift = (range.end - range.start) * (n === 'earlier' ? -1 : 1);
            field('preset').value = 'custom';
            field('from').value = localDate((range.start + shift) * 1000);
            field('to').value = localDate((range.end + shift) * 1000);
            applyRange();
        }),
    );
    field('prev').addEventListener('click', () => {
        page--;
        render();
    });
    field('next').addEventListener('click', () => {
        page++;
        render();
    });
    field('save').addEventListener('click', () => {
        if (!applyRange()) return;
        try {
            localStorage.setItem(
                key,
                JSON.stringify(
                    Object.fromEntries(
                        names.map((n) => [
                            n,
                            n === 'thumbnails' ? field(n).checked : field(n).value,
                        ]),
                    ),
                ),
            );
            status.textContent = 'Filters saved in this browser for this device.';
        } catch {
            status.textContent = 'This browser cannot save filters.';
        }
    });
    field('clear').addEventListener('click', () => {
        field('search').value = '';
        field('columns').value = '2';
        field('limit').value = '10';
        field('thumbnails').checked = false;
        field('preset').value = '86400';
        try {
            localStorage.removeItem(key);
        } catch {}
        page = 1;
        setPreset();
        applyRange();
        render();
    });
    // Roll relative windows forward even on devices without NTP or NetFlow.
    // Preserve historical ranges, user edits and independently running real-time graphs.
    function refreshWindow() {
        if (document.hidden || grid.closest('[hidden]') || field('preset').value === 'custom' ||
            document.activeElement === field('from') || document.activeElement === field('to')) return;
        setPreset();
        applyRange(true);
    }
    setInterval(refreshWindow, window.icctRefreshMs);
    document.addEventListener('visibilitychange', refreshWindow);
    window.addEventListener('hashchange', refreshWindow);
    document.addEventListener('icct-realtime-stopped', applyRange);
    for (const event of ['icct-ntp-graphs-updated', 'icct-netflow-graphs-updated']) {
        document.addEventListener(event, () => {
            setPreset();
            applyRange();
        });
    }
    render();
    applyRange();
})();

// Run selected graphs in place through Cacti's authenticated real-time endpoint.
(function () {
    'use strict';
    const grid = document.querySelector('#device-view-graphs'),
        filters = document.querySelector('.device-graph-controls');
    if (!grid || !document.querySelector('[data-graph-popup]')) return;
    const controls = document.createElement('div');
    controls.className = 'device-realtime-controls';
    controls.hidden = true;
    const windowSelect = document.createElement('select');
    windowSelect.setAttribute('aria-label', 'Real-time window');
    for (const [value, label] of [
        [60, '1 minute'],
        [300, '5 minutes'],
        [900, '15 minutes'],
        [1800, '30 minutes'],
        [3600, '1 hour'],
    ])
        windowSelect.append(new Option(label, value));
    const interval = document.createElement('select');
    interval.setAttribute('aria-label', 'Real-time refresh interval');
    const minimum = Math.max(
        1,
        ...[...document.querySelectorAll('[data-graph-popup]')].map(
            (e) => Number(e.dataset.realtimeStep) || 10,
        ),
    );
    for (const seconds of [...new Set([minimum, 10, 20, 30, 60].filter((n) => n >= minimum))].sort(
        (a, b) => a - b,
    ))
        interval.append(new Option(seconds + ' seconds', seconds));
    const stopButton = document.createElement('button');
    stopButton.type = 'button';
    stopButton.className = 'button';
    stopButton.textContent = 'Stop';
    for (const [text, select] of [
        ['Window', windowSelect],
        ['Refresh', interval],
    ]) {
        const label = document.createElement('label');
        label.append(document.createTextNode(text + ' '), select);
        controls.append(label);
    }
    controls.append(stopButton);
    filters.after(controls);
    const active = new Map();
    function cancel(state) {
        clearTimeout(state.timer);
        state.request?.abort();
        state.version++;
    }
    function stop(figure) {
        const state = active.get(figure);
        if (!state) return;
        cancel(state);
        active.delete(figure);
        delete figure.dataset.realtime;
        state.image.src = state.original;
        state.button.setAttribute('aria-pressed', 'false');
        state.button.setAttribute('aria-label', 'Real-time graph');
        state.button.dataset.tooltip = 'Real-time graph';
        state.status.remove();
        controls.hidden = !active.size;
        filters.hidden = !!active.size;
        document.dispatchEvent(new Event('icct-realtime-stopped'));
    }
    function stopAll() {
        [...active.keys()].forEach(stop);
    }
    async function refresh(state) {
        cancel(state);
        const v = state.version;
        if (!active.has(state.figure)) return;
        state.request = new AbortController();
        const request = state.request;
        const deadline = setTimeout(() => request.abort(),
            Math.max(window.icctRefreshMs, Number(interval.value) * 1000));
        state.status.textContent = 'Collecting real-time data…';
        const body = new URLSearchParams({
            action: 'init',
            local_graph_id: state.endpoint.searchParams.get('local_graph_id'),
            graph_start: String(-Number(windowSelect.value)),
            ds_step: interval.value,
            size: '100',
            graph_nolegend: document.querySelector('#device-graph-thumbnails')?.checked
                ? 'true'
                : 'false',
        });
        const token = document.querySelector('#shared-diagnostic-form input[name=__csrf_magic]');
        if (token) body.set('__csrf_magic', token.value);
        try {
            const response = await fetch(state.endpoint, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                cache: 'no-store',
                signal: state.request.signal,
            });
            if (!response.ok)
                throw Error(
                    'Real-time graph unavailable. Check graph permissions and the collector.',
                );
            const data = await response.json();
            if (v !== state.version || !active.has(state.figure)) return;
            if (!data.data || !['png', 'svg+xml'].includes(data.image_format))
                throw Error(
                    'No real-time image returned. Check the real-time cache and collector.',
                );
            state.image.src = 'data:image/' + data.image_format + ';base64,' + data.data;
            state.status.textContent =
                'Real-time · Updated ' +
                new Intl.DateTimeFormat('en-GB', {timeZone: 'Asia/Kolkata', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'}).format(new Date()) +
                ' · Every ' +
                interval.value +
                ' seconds';
        } catch (error) {
            if (v !== state.version) return;
            state.status.textContent = (error instanceof SyntaxError
                ? 'Real-time response unavailable. Check the session or collector.'
                : error.message) + ' Retrying automatically.';
        } finally {
            clearTimeout(deadline);
            if (v === state.version && active.get(state.figure) === state)
                state.timer = setTimeout(() => refresh(state), Number(interval.value) * 1000);
        }
    }
    stopButton.addEventListener('click', stopAll);
    for (const select of [windowSelect, interval])
        select.addEventListener('change', () => active.forEach(refresh));
    document.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-graph-popup]');
        if (!button) {
            if (
                event.target.closest('[data-device-view-tab],#device-graph-prev,#device-graph-next')
            )
                stopAll();
            return;
        }
        const endpoint = new URL(button.dataset.graphUrl, document.baseURI);
        if (endpoint.origin !== location.origin) return;
        event.preventDefault();
        const figure = button.closest('figure');
        if (active.has(figure)) {
            stop(figure);
            return;
        }
        const image = figure.querySelector('.device-graph-image img'),
            status = document.createElement('p');
        status.className = 'device-realtime-status';
        status.setAttribute('role', 'status');
        status.setAttribute('aria-live', 'polite');
        figure.append(status);
        const state = {
            figure,
            image,
            button,
            status,
            endpoint,
            original: image.src,
            version: 0,
            timer: null,
            request: null,
        };
        active.set(figure, state);
        figure.dataset.realtime = 'true';
        button.setAttribute('aria-pressed', 'true');
        button.setAttribute('aria-label', 'Stop real-time graph');
        button.dataset.tooltip = 'Stop real-time graph';
        controls.hidden = false;
        filters.hidden = true;
        refresh(state);
    });
    window.addEventListener('pagehide', () => active.forEach(cancel));
})();

// Filter all authorized segment entries; expand matches without losing the prior folder state.
(() => {
    const search = document.querySelector('#segment-tree-search');
    if (!search) return;
    const segments = [...document.querySelectorAll('.inventory-segment')];
    let priorOpen = null;
    search.addEventListener('input', () => {
        const query = search.value.trim().toLocaleLowerCase();
        if (query && !priorOpen) priorOpen = segments.map((segment) => segment.open);
        let count = 0;
        segments.forEach((segment, index) => {
            const entries = [...segment.querySelectorAll('[data-tree-search]')];
            entries.forEach((entry) => {
                entry.hidden = !entry.dataset.treeSearch.toLocaleLowerCase().includes(query);
                if (!entry.hidden) count++;
            });
            segment.hidden = entries.every((entry) => entry.hidden);
            if (query && !segment.hidden) segment.open = true;
            else if (!query && priorOpen) segment.open = priorOpen[index];
        });
        if (!query) priorOpen = null;
        document.querySelector('#segment-tree-empty').hidden = count > 0;
    });
})();

function initDiagnosticReadingTabs(root = document) {
root.querySelectorAll('.diagnostic-reading-tabs').forEach((tabList) => {
    if (tabList.dataset.tabsBound) return;
    tabList.dataset.tabsBound = '1';
    const tabs = [...tabList.querySelectorAll('[role="tab"]')];
    function selectTab(selected, focus = true) {
        tabs.forEach((tab) => {
            const active = tab === selected;
            tab.setAttribute('aria-selected', String(active));
            tab.tabIndex = active ? 0 : -1;
            document.getElementById(tab.getAttribute('aria-controls')).hidden = !active;
        });
        if (focus) selected.focus();
    }
    tabList
        .closest('.diagnostic-reading')
        ?.addEventListener('diagnostic-reset', () => selectTab(tabs[0], false));
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', () => selectTab(tab));
        tab.addEventListener('keydown', (event) => {
            const next = {
                ArrowLeft: (index + tabs.length - 1) % tabs.length,
                ArrowRight: (index + 1) % tabs.length,
                Home: 0,
                End: tabs.length - 1,
            }[event.key];
            if (next === undefined) return;
            event.preventDefault();
            selectTab(tabs[next]);
        });
    });
});

}
initDiagnosticReadingTabs();
document.addEventListener('device-readings-replaced', () => initDiagnosticReadingTabs());

(() => {
    const table = document.querySelector('[data-device-alarm-list]');
    if (!table) return;
    const control = (name) => document.getElementById('device-alarm-' + name);
    const search = control('search');
    const severity = control('severity');
    const enabled = control('enabled');
    const status = control('status');
    const source = control('source');
    const pageControls = control('page-controls');
    const clear = control('clear');
    const size = control('page-size');
    const pageNumber = control('page-number');
    const previous = control('previous');
    const next = control('next');
    const empty = control('empty');
    const emptyMessage = empty.cells[0].textContent;
    const count = control('result-count');
    const pageCount = control('page-count');
    const readRows = () => [...table.querySelectorAll('tr[data-alarm-severity]')].map((row) => ({
        row,
        text: [...row.cells].map((cell) => cell.textContent.trim()).join(' ').toLocaleLowerCase(),
    }));
    let rows = readRows();
    let page = 1;

    function render() {
        const query = search.value.trim().toLocaleLowerCase();
        const filtered = Boolean(query || severity.value || enabled?.value || status?.value || source?.value);
        const matches = rows.filter(({ row, text }) => {
            row.hidden = true;
            return (!severity.value || row.dataset.alarmSeverity === severity.value) &&
                (!enabled?.value || row.dataset.alarmEnabled === enabled.value) &&
                (!status?.value || row.dataset.alarmStatus === status.value) &&
                (!source?.value || row.dataset.alarmSource === source.value) &&
                text.includes(query);
        });
        const all = size.value === 'all';
        const limit = all ? Math.max(1, matches.length) : Math.max(1, Number(size.value) || 10);
        if (pageControls) pageControls.hidden = all;
        const pages = Math.max(1, Math.ceil(matches.length / limit));
        page = Math.min(pages, Math.max(1, page));
        const start = (page - 1) * limit;
        const end = Math.min(start + limit, matches.length);
        matches.slice(start, end).forEach(({ row }) => (row.hidden = false));
        if (pageNumber.options.length !== pages) {
            pageNumber.replaceChildren(
                ...Array.from({ length: pages }, (_, index) => new Option(index + 1, index + 1)),
            );
        }
        pageNumber.value = String(page);
        pageNumber.disabled = pages === 1;
        previous.disabled = page === 1;
        next.disabled = page === pages;
        clear.disabled = !filtered;
        count.textContent = matches.length ? `${start + 1}–${end} of ${matches.length} items` : '0 items';
        pageCount.textContent = `of ${pages} ${pages === 1 ? 'page' : 'pages'}`;
        empty.hidden = matches.length > 0;
        empty.cells[0].textContent = filtered ? empty.dataset.noMatches : emptyMessage;
    }

    function resetPage() {
        page = 1;
        render();
    }
    search.addEventListener('input', resetPage);
    for (const filter of [severity, enabled, status, source, size]) filter?.addEventListener('change', resetPage);
    clear.addEventListener('click', () => {
        search.value = severity.value = '';
        for (const filter of [enabled, status, source]) if (filter) filter.value = '';
        resetPage();
        search.focus();
    });
    pageNumber.addEventListener('change', () => {
        page = Number(pageNumber.value);
        render();
    });
    previous.addEventListener('click', () => {
        page--;
        render();
    });
    next.addEventListener('click', () => {
        page++;
        render();
    });
    render();
    control('filters').hidden = false;
    control('pagination').hidden = false;
    // Read the saved journal at the native poller interval. Do not run SNMP or
    // alter alarm state from the browser. Filters and the selected page size survive.
    if (table.dataset?.alarmRefreshUrl) {
        const refreshStatus = control('refresh-status');
        const interval = Math.max(1000, Number(table.dataset.alarmRefreshMs) || 60000);
        const normalMessage = refreshStatus.textContent;
        let updating = false;
        async function refresh() {
            if (updating || document.hidden || table.closest('[hidden]') || !table.getClientRects().length ||
                table.contains(document.activeElement)) return;
            updating = true;
            try {
                const response = await fetch(table.dataset.alarmRefreshUrl, {
                    cache: 'no-store', credentials: 'same-origin'
                });
                if (!response.ok) throw new Error('Refresh failed');
                const html = new DOMParser().parseFromString(await response.text(), 'text/html');
                const body = html.querySelector('table[data-alarm-refresh-result] tbody');
                if (!body) throw new Error('Invalid alarm response');
                const fresh = [...body.querySelectorAll('tr[data-alarm-severity]')];
                rows.forEach(({row}) => row.remove());
                empty.before(...fresh);
                rows = readRows();
                const selectedSource = source.value;
                const sources = [...new Set(rows.map(({row}) => row.dataset.alarmSource))].filter(Boolean);
                if (selectedSource && !sources.includes(selectedSource)) sources.push(selectedSource);
                sources.sort((a,b) => a.localeCompare(b));
                source.replaceChildren(new Option('All sources', ''), ...sources.map(value => new Option(value, value)));
                source.value = selectedSource;
                render();
                refreshStatus.textContent = normalMessage;
            } catch (_) {
                refreshStatus.textContent = 'Unable to refresh alarms. Showing the last loaded list; will retry automatically.';
            } finally {
                updating = false;
            }
        }
        setInterval(refresh, interval);
    }

})();

const diagnosticPager = document.querySelector('[data-diagnostic-pager]');
diagnosticPager?.addEventListener('change', (event) => {
    if (event.target.name === 'diagnostics_size') {
        diagnosticPager.elements.diagnostics_page.value = '1';
    }
    diagnosticPager.requestSubmit();
});
