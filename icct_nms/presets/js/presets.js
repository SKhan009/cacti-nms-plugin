const segmentEditor = document.querySelector('#segment-editor');
function openSegmentEditor(id = '0', name = '') {
    segmentEditor.hidden = false;
    segmentEditor.elements.segment_id.value = id;
    segmentEditor.elements.segment_name.value = name;
    segmentEditor.elements.segment_name.focus();
}
document.querySelector('#add-segment')?.addEventListener('click', () => openSegmentEditor());
document.querySelector('#cancel-segment')?.addEventListener('click', () => {
    segmentEditor.hidden = true;
});
document
    .querySelectorAll('[data-edit-segment]')
    .forEach((button) =>
        button.addEventListener('click', () =>
            openSegmentEditor(button.dataset.editSegment, button.dataset.segmentName),
        ),
    );
document.querySelectorAll('[data-delete-segment]').forEach((form) =>
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (
            await icctShowMessage({
                title: 'Delete segment',
                text: `Delete “${form.dataset.segmentName}”? Segments assigned to devices or imported templates cannot be deleted.`,
                confirm: true,
                danger: true,
                accept: 'Delete',
            })
        ) {
            if (form.dataset.staticPreview)
                icctToast({
                    title: 'Preview',
                    text: 'Delete segments in the deployed plugin. Saved segments are unchanged.',
                });
            else form.submit();
        }
    }),
);
const typeEditor = document.querySelector('#device-type-editor');
const iconPreview = document.querySelector('#device-type-icon-preview');
const iconGrid = document.querySelector('#icon-picker-grid');
const iconToggle = document.querySelector('#icon-picker-toggle');
const typeSaveButton = document.querySelector('#save-device-type');
function updateTypeSaveState() {
    if (!typeEditor || !typeSaveButton) return;
    typeSaveButton.textContent = typeEditor.elements.type_id.value ? 'Save' : 'Add';
    typeSaveButton.disabled = false;
}
typeEditor?.elements.type_name.addEventListener('input', updateTypeSaveState);
const typeList = document.querySelector('.device-types-list');
const typeAdd = document.querySelector('#add-device-type');
const typeShell = document.querySelector('#device-type-shell');
let typeStep = 0;
const initialTypeStep = /^#type-step-[0-5]$/.test(location.hash)
    ? Number(location.hash.slice(-1)) : 0;

function showTypeStep(step) {
    const count = typeShell.querySelectorAll('[data-type-panel]').length;
    step = Number.isInteger(step) && step >= 0 && step < count ? step : 0;
    typeStep = step;
    // The shared <base> points to the plugin root, so use the current document URL.
    const url = new URL(location.href);
    url.hash = 'type-step-' + step;
    history.replaceState(history.state, '', url.href);
    if (step === 4) typeShell.dispatchEvent(new Event('show-port-config'));
    typeShell.querySelectorAll('[data-type-panel]').forEach((panel, index) => {
        panel.hidden = index !== step;
    });
    typeEditor.querySelectorAll('.steps li').forEach((item, index) => {
        item.classList.toggle('current', index === step);
        item.classList.toggle('completed', index < step);
        const button = item.querySelector('button');
        if (index === step) button.setAttribute('aria-current', 'step');
        else button.removeAttribute('aria-current');
    });
    document.querySelector('#type-previous').disabled = step === 0;
    const lastStep = step === typeShell.querySelectorAll('[data-type-panel]').length - 1;
    document.querySelector('#type-next').hidden = lastStep;
    document.querySelector('#type-done').hidden = !lastStep;
    typeList.hidden = true;
    typeAdd.hidden = true;
}

const typeProtocolPanel = document.querySelector('#type-panel-1');
const coreSnmpPreset = document.querySelector('#type-core-snmp-preset');
const newSnmp = document.querySelector('#type-new-snmp');
const newSnmpVersion = document.querySelector('#type-new-snmp-version');
function showPresetVersion() {
    const adding = newSnmp && !newSnmp.hidden;
    if (newSnmp) {
        document.querySelector('#type-new-snmp-name-field').hidden = coreSnmpPreset.value !== '0';
        document.querySelector('#type-add-snmp').hidden = adding;
    }
    let version;
    for (const choices of typeProtocolPanel.querySelectorAll('[data-preset-versions]')) {
        choices.hidden = adding || choices.dataset.presetVersions !== coreSnmpPreset.value;
        if (!choices.hidden) version = choices.querySelector(':checked')?.value;
    }
    for (const option of typeProtocolPanel.querySelectorAll('[data-snmp-preset]')) {
        option.hidden = option.dataset.snmpPreset !== (adding ? '-1' : coreSnmpPreset.value) ||
            option.dataset.snmpVersion !== (adding ? newSnmpVersion.value : version);
    }
}
async function saveTypeItem(button, payload, apply) {
    if (typeShell.inert) return;
    typeShell.inert = true;
    try {
        payload.set('action', 'create_type_item');
        payload.set('kind', button.dataset.saveItem);
        payload.set('__csrf_magic', typeEditor.elements.__csrf_magic.value);
        const response = await fetch(location.href, {method: 'POST', body: payload});
        const result = await response.json();
        if (!response.ok) throw new Error(result.error || 'Could not save this item.');
        apply(result);
        icctToast({title: 'Saved', text: 'The new item is selected for this device type.'});
    } catch (error) {
        await icctShowMessage({title: 'Save item', text: error.message});
    } finally {
        typeShell.inert = false;
    }
}

function bindNewRuleActions(choice, kind, save) {
    const actions = document.querySelector('[data-new-rule-actions="' + kind + '"]');
    let previous = choice.value === 'new' ? '' : choice.value;
    function refresh() {
        actions.hidden = choice.value !== 'new';
        if (actions.hidden) previous = choice.value;
    }
    choice.addEventListener('change', refresh);
    refresh();
    actions.querySelector('[data-cancel-rule]').onclick = () => {
        choice.value = previous;
        choice.dispatchEvent(new Event('change', {bubbles:true}));
        choice.focus();
    };
    actions.querySelector('[data-save-item]').onclick = event => save(event.currentTarget);
}

document.querySelectorAll('[data-create-rule]').forEach(button => button.addEventListener('click', () => {
    const choice = document.getElementById(button.dataset.createRule);
    choice.value = 'new';
    choice.dispatchEvent(new Event('change', {bubbles:true}));
    choice.closest('.type-rule-grid').querySelector('[data-rule-field], [data-graph-field="name"]')?.focus();
}));
document.querySelector('#type-add-snmp')?.addEventListener('click', () => {
    newSnmp.hidden = false;
    showPresetVersion();
    newSnmpVersion.focus();
});
document.querySelector('#type-cancel-snmp')?.addEventListener('click', () => {
    newSnmp.hidden = true;
    showPresetVersion();
    document.querySelector('#type-add-snmp').focus();
});
document.querySelector('[data-save-item="snmp"]')?.addEventListener('click', event => {
    const payload = new FormData();
    payload.set('snmp_id', coreSnmpPreset.value);
    const version = newSnmpVersion.value;
    payload.set('new_snmp[version]', version);
    payload.set('new_snmp[name]', document.querySelector('#type-new-snmp-name').value);
    const draft = typeProtocolPanel.querySelector('[data-snmp-preset="-1"]:not([hidden])');
    for (const field of draft.querySelectorAll('[data-core-field]')) {
        if (field.dataset.coreField !== 'snmp_security_level')
            payload.set('new_snmp[fields][' + field.dataset.coreField + ']', field.value);
    }
    saveTypeItem(event.currentTarget, payload, result => {
        const rendered = new DOMParser().parseFromString(result.html, 'text/html');
        const id = String(result.id);
        if (![...coreSnmpPreset.options].some(option => option.value === id))
            coreSnmpPreset.add(rendered.querySelector('#type-core-snmp-preset option[value="' + id + '"]'));
        const selector = '[data-preset-versions="' + id + '"]';
        const choices = rendered.querySelector(selector);
        const old = typeProtocolPanel.querySelector(selector);
        if (old) old.replaceWith(choices);
        else newSnmp.after(choices);
        choices.querySelector('[value="' + version + '"]').checked = true;
        choices.addEventListener('change', showPresetVersion);
        for (const section of rendered.querySelectorAll('[data-snmp-preset="' + id + '"]')) {
            const existing = typeProtocolPanel.querySelector('[data-core-item="' + section.dataset.coreItem + '"]');
            if (existing) {
                if (!existing.querySelector('h4') && section.querySelector('h4')) existing.prepend(section.querySelector('h4'));
            } else {
                draft.before(section);
                section.querySelectorAll('input[type="password"]').forEach(attachCredentialToggle);
            }
        }
        for (const field of draft.querySelectorAll('[data-core-field]')) {
            if (field.tagName === 'SELECT') field.selectedIndex = Math.max(0, [...field.options].findIndex(option => option.defaultSelected));
            else field.value = field.defaultValue;
            delete field.dataset.edited;
        }
        document.querySelector('#type-new-snmp-name').value = '';
        newSnmp.hidden = true;
        coreSnmpPreset.value = id;
        showPresetVersion();
    });
});
newSnmpVersion?.addEventListener('change', showPresetVersion);
coreSnmpPreset?.addEventListener('change', showPresetVersion);
if (coreSnmpPreset) showPresetVersion();
typeProtocolPanel?.querySelectorAll('[data-preset-versions]').forEach(choices =>
    choices.addEventListener('change', showPresetVersion)
);
const protocolSections = [...document.querySelectorAll('#type-panel-1 .protocol-item')];
const retrySections = JSON.parse(document.querySelector('#type-protocol-retry')?.textContent || '[]');
const protocolForms = [...(typeProtocolPanel?.querySelectorAll('form') || [])]
    .filter(form => form.elements.preset_protocol);
const changedForms = new Set(protocolForms.filter(form => retrySections.includes(form.elements.preset_protocol.value)));
const formSnapshot = form => JSON.stringify([...new FormData(form)]);
const initialValues = new Map(protocolForms.map(form => [form, formSnapshot(form)]));
// A disabled protocol remains configured; removing it drops it from the preset.
for (const section of protocolSections) {
    const key = section.id.slice('protocol-'.length);
    const protocolLabel = key === 'snmp_notifications' ? 'SNMP Traps' : key.toUpperCase();
    section.querySelector('.delete-protocol').setAttribute('aria-label', 'Remove ' + protocolLabel);
    const toggle = document.createElement('input');
    toggle.type = 'checkbox';
    toggle.className = 'type-protocol-switch';
    toggle.setAttribute('role', 'switch');
    toggle.setAttribute('aria-label', 'Enable ' + protocolLabel);
    toggle.checked = true;
    toggle.addEventListener('click', event => event.stopPropagation());
    toggle.addEventListener('change', () => {
        section.dataset.enabled = toggle.checked ? 'true' : 'false';
    });
    section.querySelector('summary, .protocol-heading').insertBefore(toggle, section.querySelector('.delete-protocol'));
}
function selectTypeProtocols(keys, enabled = keys) {
    for (const section of protocolSections) {
        const key = section.id.slice('protocol-'.length);
        section.hidden = !keys.includes(key);
        section.querySelector('.type-protocol-switch').checked = !keys.includes(key) || enabled.includes(key);
        section.dataset.enabled = section.querySelector('.type-protocol-switch').checked ? 'true' : 'false';
        section.open = false;
    }
}
function updateCoreSecurity(field) {
    const panel = field.closest('[data-core-item]');
    if (!panel || panel.dataset.snmpVersion !== '3') return;
    const level = panel.querySelector('[data-core-field="snmp_security_level"]');
    const auth = panel.querySelector('[data-core-field="snmp_auth_protocol"]');
    const privacy = panel.querySelector('[data-core-field="snmp_priv_protocol"]');
    function set(control, value) {
        if (control.value !== value) {
            control.value = value;
            control.dataset.edited = '1';
        }
    }
    if (field === level) {
        if (level.value === 'noAuthNoPriv') set(auth, '[None]');
        else if (auth.value === '[None]') set(auth, 'SHA');
        if (level.value !== 'authPriv') set(privacy, '[None]');
        else if (privacy.value === '[None]') set(privacy, 'AES');
    } else if (field === auth || field === privacy) {
        if (field === privacy && privacy.value !== '[None]' && auth.value === '[None]') set(auth, 'SHA');
        if (auth.value === '[None]') set(privacy, '[None]');
        level.value = auth.value === '[None]' ? 'noAuthNoPriv' : (privacy.value === '[None]' ? 'authNoPriv' : 'authPriv');
    }
}
function markTypeProtocol(event) {
    if (event.target.hasAttribute('data-core-field')) {
        event.target.dataset.edited = '1';
        if (event.type === 'change') updateCoreSecurity(event.target);
    }
    const form = event.target.closest('form');
    if (form?.elements.preset_protocol) changedForms.add(form);
}
typeProtocolPanel?.addEventListener('input', markTypeProtocol);
typeProtocolPanel?.addEventListener('change', markTypeProtocol);
typeProtocolPanel?.addEventListener('submit', event => {
    event.preventDefault();
    if (event.target.id === 'type-diagnostics-fields') typeEditor.requestSubmit(typeSaveButton);
    if (event.target.elements.preset_protocol) {
        changedForms.add(event.target);
        typeEditor.requestSubmit(typeSaveButton);
    }
});
typeEditor?.addEventListener('formdata', event => {
    const diagnostics = document.getElementById('type-diagnostics-fields');
    if (diagnostics) {
        event.formData.append('type_diagnostics_present', '1');
        for (const [key, value] of new FormData(diagnostics)) event.formData.append(key, value);
    }
    for (const section of protocolSections.filter(item => !item.hidden)) {
        const key = section.id.slice('protocol-'.length);
        event.formData.append('type_protocols[]', key);
        if (!section.querySelector('.type-protocol-switch').checked) event.formData.append('type_disabled_protocols[]', key);
        if (key === 'snmp' && coreSnmpPreset) {
            if (newSnmp && !newSnmp.hidden) {
                event.formData.set('new_snmp[version]', newSnmpVersion.value);
                event.formData.set('new_snmp[name]', document.querySelector('#type-new-snmp-name').value);
                const draft = section.querySelector('[data-snmp-preset="-1"]:not([hidden])');
                for (const field of draft.querySelectorAll('[data-core-field]')) {
                    if (field.dataset.coreField !== 'snmp_security_level')
                        event.formData.set(`new_snmp[fields][${field.dataset.coreField}]`, field.value);
                }
            }
            for (const panel of section.querySelectorAll('[data-core-item]')) {
                if (!/^[1-9]\d*$/.test(panel.dataset.snmpPreset)) continue;
                for (const field of panel.querySelectorAll('[data-core-field][data-edited]')) {
                    if (field.dataset.coreField === 'snmp_security_level') continue;
                    event.formData.append(`core_option_sets[${panel.dataset.snmpPreset}][${panel.dataset.coreItem}][${field.dataset.coreField}]`, field.value);
                }
            }
        }
        for (const form of section.querySelectorAll('form')) {
            if (!initialValues.has(form) || (!changedForms.has(form) && formSnapshot(form) === initialValues.get(form))) continue;
            const sectionKey = form.elements.preset_protocol.value;
            for (const [name, value] of new FormData(form)) {
                if (typeof value === 'string' && !['action', 'preset_protocol', '__csrf_magic', 'snmp_community'].includes(name) && form.elements.namedItem(name)?.type !== 'password') {
                    const arrayField = name.endsWith('[]');
                    const fieldName = arrayField ? name.slice(0, -2) : name;
                    event.formData.append(`type_settings[${sectionKey}][${fieldName}]${arrayField ? '[]' : ''}`, value);
                }
            }
        }
    }
});
const pendingProtocol = document.querySelector('#type-panel-1 [data-protocol-target="tacacs"]');
if (pendingProtocol) pendingProtocol.disabled = true;
typeEditor?.querySelectorAll('[data-type-step]').forEach((button) => {
    button.addEventListener('click', () => showTypeStep(Number(button.dataset.typeStep)));
});
function nextTypeStep() {
    const panel = typeShell.querySelectorAll('[data-type-panel]')[typeStep];
    for (const input of panel.querySelectorAll('input, select, textarea')) {
        if (input.getClientRects().length && !input.reportValidity()) return;
    }
    showTypeStep(typeStep + 1);
}
document.querySelector('#type-next')?.addEventListener('click', nextTypeStep);
document.querySelector('#type-previous')?.addEventListener('click', () => showTypeStep(typeStep - 1));
// Validate one field at a time so an error in a hidden step can be focused.
// Native validation of every hidden panel can leave the user on the wrong step.
if (typeEditor) typeEditor.noValidate = true;
function validateTypeSubmission(event) {
    const name = typeEditor.elements.type_name;
    name.setCustomValidity(name.value.trim() ? '' : 'Enter a device type name.');
    for (const field of Array.from(typeEditor.elements)) {
        if (!field.willValidate || field.validity.valid) continue;
        event.preventDefault();
        const panel = field.closest('[data-type-panel]');
        if (panel) showTypeStep(Number(panel.id.slice(-1)));
        field.reportValidity();
        field.focus();
        return;
    }
}
typeEditor?.elements.type_name.addEventListener('input', () => {
    typeEditor.elements.type_name.setCustomValidity('');
});
typeEditor?.addEventListener('submit', validateTypeSubmission);
let typeSavePending = false;
typeEditor?.addEventListener('submit', async (event) => {
    if (event.defaultPrevented) return;
    event.preventDefault();
    if (typeSavePending) return;
    const feedback = document.querySelector('#type-save-error');
    const payload = new FormData(typeEditor);
    feedback.hidden = true;
    typeSavePending = true;
    typeShell.inert = true;
    let leaving = false;
    try {
        const response = await fetch(location.href, {
            method: 'POST',
            body: payload,
            headers: { Accept: 'application/json' },
        });
        if (!response.headers.get('content-type')?.includes('application/json')) {
            throw new Error('Could not confirm the save. Your entries are still in this form.');
        }
        const result = await response.json();
        if (!response.ok || !result.redirect) throw new Error(result.error || 'Could not save the device type.');
        location.assign(new URL(result.redirect, document.baseURI));
        leaving = true;
    } catch (error) {
        feedback.textContent = error.message;
        feedback.hidden = false;
    } finally {
        if (!leaving) {
            typeSavePending = false;
            typeShell.inert = false;
            if (!feedback.hidden) feedback.focus();
        }
    }
});

function updateTypeIcon() {
    if (!typeEditor) return;
    const option = [...iconGrid.querySelectorAll('[data-icon]')].find(
        (button) => button.dataset.icon === typeEditor.elements.icon.value,
    );
    iconPreview.hidden = !option;
    document.querySelector('#icon-picker-value').textContent =
        option?.dataset.iconLabel ?? 'Select Icon';
    if (option) iconPreview.src = option.dataset.iconAsset;
    else iconPreview.removeAttribute('src');
    iconGrid
        .querySelectorAll('[data-icon]')
        .forEach((button) => button.setAttribute('aria-selected', String(button === option)));

}
function closeIconPicker() {
    if (iconGrid) {
        iconGrid.hidden = true;
        iconToggle.setAttribute('aria-expanded', 'false');
    }
}
function openTypeEditor(type = {}) {
    clearTypeImagePreview();
    typeEditor.reset();
    typeEditor.elements.remove_image.value = '0';
    typeEditor.elements.device_image.setCustomValidity('');
    selectTypeProtocols(type.configured_protocols ?? type.protocols ?? (Number(type.snmp_id) > 0 ? ['snmp'] : []),
        type.protocols ?? (Number(type.snmp_id) > 0 ? ['snmp'] : []));
    for (const section of protocolSections) section.open = false;
    const fields = {
        type_id: type.type_id ?? '',
        type_name: type.name ?? '',
        rack_id: type.rack_id ?? 0,
        cross_launch_url: type.cross_launch_url ?? '',
        notes: type.notes ?? '',
        category_id: type.category_id ?? 0,
        physical_ports: type.physical_ports ?? '',
        icon: type.icon ?? '',
        shape: type.shape ?? (type.icon === 'switch' ? 'wide' : 'rectangle'),
    };
    for (const view of ['network', 'rack'])
        fields[`display_${view}`] = type.display_modes?.[view] ?? (type.type_id ? 'icon' : '');
    for (const [name, value] of Object.entries(fields)) typeEditor.elements[name].value = value;
    // inventory.js creates searchable controls before this editor is hydrated.
    // Notify those controls once the native form values have been restored.
    for (const name of ['category_id', 'rack_id'])
        typeEditor.elements[name].dispatchEvent(new Event('change', { bubbles: true }));
    updateTypeSaveState();
    document.querySelector('#type-editor-title').textContent = type.type_id
        ? 'Edit Device Type'
        : 'Add Device Type';
    const subtitle = document.querySelector('#type-editor-name');
    subtitle.textContent = type.type_id ? type.name ?? '' : '';
    subtitle.hidden = !subtitle.textContent;
    typeShell.hidden = false;
    showTypeStep(initialTypeStep);
    const preview = document.querySelector('#type-upload-preview');
    const validImage = /^(?:uploads\/[a-f0-9]{32}\.(?:png|jpg|webp)|defaults\/[a-z0-9][a-z0-9_-]*\.svg)$/.test(type.image ?? '');
    preview.hidden = !validImage;
    document.querySelector('#type-remove-image').hidden = !validImage;
    if (validImage)
        preview.src = new URL(
            'shared/assets/images/device-types/' + type.image,
            document.baseURI,
        ).href;
    else preview.removeAttribute('src');
    document.querySelector('#type-upload-name').textContent = '';
    closeIconPicker();
    updateTypeIcon();
    typeEditor.querySelector('[data-type-step]').focus();
}
function navigateTypeEditor(id) {
    const url = new URL(location.href);
    url.hash = '';
    if (id === null) url.searchParams.delete('edit_type');
    else url.searchParams.set('edit_type', id);
    location.assign(url);
}
typeAdd?.addEventListener('click', () => navigateTypeEditor('new'));
document.querySelector('#cancel-device-type')?.addEventListener('click', () => navigateTypeEditor(null));
iconToggle?.addEventListener('click', () => {
    iconGrid.hidden = !iconGrid.hidden;
    iconToggle.setAttribute('aria-expanded', String(!iconGrid.hidden));
    if (!iconGrid.hidden) iconGrid.querySelector('[aria-selected="true"], [data-icon]')?.focus();
});
iconGrid?.querySelectorAll('[data-icon]').forEach((button, index, buttons) => {
    button.addEventListener('click', () => {
        typeEditor.elements.icon.value = button.dataset.icon;
        updateTypeIcon();
        closeIconPicker();
        iconToggle.focus();
    });
    button.addEventListener('keydown', (event) => {
        const offsets = { ArrowRight: 1, ArrowLeft: -1, ArrowDown: 6, ArrowUp: -6 };
        if (event.key in offsets) {
            event.preventDefault();
            buttons[(index + offsets[event.key] + buttons.length) % buttons.length].focus();
        }
        if (event.key === 'Escape') {
            closeIconPicker();
            iconToggle.focus();
        }
    });
});
document.addEventListener('click', (event) => {
    if (iconGrid && !event.target.closest('.icon-picker')) closeIconPicker();
});
typeEditor?.addEventListener('input', updateTypeIcon);
const typeImagePreview = document.querySelector('#type-upload-preview');
const removeTypeImage = document.querySelector('#type-remove-image');

function clearTypeImagePreview() {
    if (typeImagePreview.src.startsWith('blob:')) URL.revokeObjectURL(typeImagePreview.src);
    typeImagePreview.removeAttribute('src');
    typeImagePreview.hidden = true;
}

removeTypeImage?.addEventListener('click', () => {
    const upload = typeEditor.elements.device_image;
    upload.value = '';
    upload.setCustomValidity('');
    typeEditor.elements.remove_image.value = '1';
    clearTypeImagePreview();
    removeTypeImage.hidden = true;
    document.querySelector('#type-upload-name').textContent = '';
    upload.focus();
});
typeEditor?.elements.device_image.addEventListener('change', () => {
    const upload = typeEditor.elements.device_image;
    const file = upload.files[0];
    if (!file) return;
    const oversized = file.size > 512000;
    upload.setCustomValidity(oversized ? 'Use an image up to 500 KB.' : '');
    document.querySelector('#type-upload-name').textContent = file.name;
    clearTypeImagePreview();
    removeTypeImage.hidden = false;
    if (!oversized) {
        typeImagePreview.src = URL.createObjectURL(file);
        typeImagePreview.hidden = false;
    }
});
updateTypeSaveState();
const initialType = document.querySelector('#initial-device-type');
if (initialType) openTypeEditor(JSON.parse(initialType.textContent));
else if (typeShell && !typeShell.hidden) {
    selectTypeProtocols(JSON.parse(typeProtocolPanel.dataset.selected || '[]'), JSON.parse(typeProtocolPanel.dataset.enabled || '[]'));
    showTypeStep(initialTypeStep);
    updateTypeIcon();
}
document
    .querySelectorAll('[data-edit-type]')
    .forEach((button) =>
        button.addEventListener('click', () => navigateTypeEditor(JSON.parse(button.dataset.editType).type_id)),
    );
document.querySelectorAll('[data-delete-type]').forEach((form) =>
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (
            await icctShowMessage({
                title: 'Delete device type',
                text: `Delete “${form.dataset.typeName}”? Reassign devices using this type before deleting it.`,
                confirm: true,
                danger: true,
                accept: 'Delete',
            })
        ) {
            if (form.dataset.staticPreview)
                icctToast({
                    title: 'Preview',
                    text: 'Delete device types in the deployed plugin. Saved device types are unchanged.',
                });
            else form.submit();
        }
    }),
);
const connectionEditor = document.querySelector('#connection-editor');
function updateConnectionPreview() {
    if (!connectionEditor) return;
    const fields = connectionEditor.elements;
    document.querySelector('#connection-color-label').textContent =
        fields.color.value || 'Select color';
    document
        .querySelector('.connection-color-control')
        .classList.toggle('unselected', !fields.color.value);
    if (fields.color.value)
        document.querySelector('#connection-color-picker').value = fields.color.value;
    document.querySelectorAll('[data-connection-choice]').forEach((picker) => {
        const selected = picker.querySelector(
            `[data-connection-value="${fields[picker.dataset.connectionChoice].value}"]`,
        );
        const label = picker.querySelector('[data-choice-label]');
        label.replaceChildren();
        if (selected) {
            for (const child of selected.children) label.append(child.cloneNode(true));
        } else
            label.textContent =
                picker.dataset.connectionChoice === 'line_style'
                    ? 'Select line style'
                    : 'Select endpoint symbol';
        picker
            .querySelectorAll('[data-connection-value]')
            .forEach((option) => option.setAttribute('aria-pressed', String(option === selected)));
    });
}
function openConnectionEditor(profile = {}) {
    connectionEditor.reset();
    for (const [name, value] of Object.entries({
        connection_id: profile.connection_id ?? '',
        connection_name: profile.name ?? '',
        color: profile.color ?? '',
        line_style: profile.line_style ?? '',
        symbol: profile.symbol ?? '',
    }))
        connectionEditor.elements[name].value = value;
    document.querySelector('#connection-editor-title').textContent = profile.connection_id
        ? 'Edit Network Connection'
        : 'Add Network Connection';
    connectionEditor.hidden = false;
    updateConnectionPreview();
    connectionEditor.elements.connection_name.focus();
}
document
    .querySelector('#add-network-connections')
    ?.addEventListener('click', () => openConnectionEditor());
document.querySelector('#cancel-connection')?.addEventListener('click', () => {
    connectionEditor.hidden = true;
});
connectionEditor?.addEventListener('input', updateConnectionPreview);
document.querySelector('#connection-color-picker')?.addEventListener('input', (event) => {
    connectionEditor.elements.color.value = event.target.value;
    updateConnectionPreview();
});
document.querySelectorAll('[data-connection-value]').forEach((option) =>
    option.addEventListener('click', () => {
        const picker = option.closest('[data-connection-choice]');
        connectionEditor.elements[picker.dataset.connectionChoice].value =
            option.dataset.connectionValue;
        picker.open = false;
        picker.querySelector('summary').focus();
        updateConnectionPreview();
    }),
);
document.querySelectorAll('[data-connection-choice]').forEach((picker) =>
    picker.addEventListener('toggle', () => {
        if (picker.open)
            document.querySelectorAll('[data-connection-choice]').forEach((other) => {
                if (other !== picker) other.open = false;
            });
    }),
);
document.addEventListener('click', (event) =>
    document.querySelectorAll('[data-connection-choice]').forEach((picker) => {
        if (!picker.contains(event.target)) picker.open = false;
    }),
);
connectionEditor?.addEventListener('keydown', (event) => {
    if (event.key === 'Escape')
        document.querySelectorAll('[data-connection-choice][open]').forEach((picker) => {
            picker.open = false;
            picker.querySelector('summary').focus();
        });
});
if (connectionEditor) updateConnectionPreview();
document
    .querySelectorAll('[data-edit-connection]')
    .forEach((button) =>
        button.addEventListener('click', () =>
            openConnectionEditor(JSON.parse(button.dataset.editConnection)),
        ),
    );
document.querySelectorAll('[data-delete-connection]').forEach((form) =>
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (
            await icctShowMessage({
                title: 'Delete network connection',
                text: `Delete “${form.dataset.connectionName}”?`,
                confirm: true,
                danger: true,
                accept: 'Delete',
            })
        ) {
            if (form.dataset.staticPreview)
                icctToast({
                    title: 'Preview',
                    text: 'Delete connections in the deployed plugin. Saved connections are unchanged.',
                });
            else form.submit();
        }
    }),
);

const siteEditor = document.querySelector('#site-editor');
function openSiteEditor(site = {}) {
    siteEditor.reset();
    siteEditor.elements.site_id.value = site.id ?? '0';
    for (const field of siteEditor.querySelectorAll('input:not([type=hidden]),select,textarea'))
        field.value = site[field.name] ?? (field.name === 'zoom' ? '12' : '');
    siteEditor.elements.timezone.dispatchEvent(new Event('change', { bubbles: true }));
    document.querySelector('#site-editor-title').textContent = site.id ? 'Edit Site' : 'Add Site';
    siteEditor.hidden = false;
    document.querySelector('#site-list').hidden = true;
    siteEditor.elements.name.focus();
}
document.querySelector('#add-site')?.addEventListener('click', () => openSiteEditor());
document
    .querySelectorAll('[data-edit-site]')
    .forEach((button) =>
        button.addEventListener('click', () => openSiteEditor(JSON.parse(button.dataset.editSite))),
    );
document.querySelector('#cancel-site')?.addEventListener('click', () => {
    siteEditor.hidden = true;
    document.querySelector('#site-list').hidden = false;
});
if (siteEditor && !siteEditor.hidden) document.querySelector('#site-list').hidden = true;
document.querySelector('#site-search')?.addEventListener('input', (event) => {
    let count = 0;
    const search = event.target.value.toLocaleLowerCase().trim();
    document.querySelectorAll('[data-site-row]').forEach((row) => {
        row.hidden = !row.dataset.siteSearch.includes(search);
        if (!row.hidden) count++;
    });
    document.querySelector('#site-empty').hidden = count > 0;
});

const rackEditor = document.querySelector('#rack-editor');
function openRackEditor(profile = {}) {
    rackEditor.reset();
    for (const name of ['rack_profile_id', 'rack_name', 'unit_count'])
        rackEditor.elements[name].value = profile[name] ?? '';
    document.querySelector('#rack-editor-title').textContent = profile.rack_profile_id
        ? 'Edit Rack Configuration'
        : 'Add Rack Configuration';
    rackEditor.hidden = false;
    rackEditor.elements.rack_name.focus();
}
document.querySelector('#add-rack-config')?.addEventListener('click', () => openRackEditor());
document.querySelector('#cancel-rack-config')?.addEventListener('click', () => {
    rackEditor.hidden = true;
});
document
    .querySelectorAll('[data-edit-rack-profile]')
    .forEach((button) =>
        button.addEventListener('click', () =>
            openRackEditor(JSON.parse(button.dataset.editRackProfile)),
        ),
    );
document.querySelector('#rack-profile-search')?.addEventListener('input', (event) => {
    const query = event.target.value.toLowerCase().trim();
    document.querySelectorAll('[data-rack-profile-search]').forEach((row) => {
        row.hidden = !row.dataset.rackProfileSearch.includes(query);
    });
});

document.querySelectorAll('[data-delete-rack-profile]').forEach((form) =>
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (form.dataset.deleteBlocked) {
            await icctShowMessage({
                title: 'Cannot delete rack',
                text: form.dataset.deleteBlocked,
                modal: true,
            });
            return;
        }
        if (
            await icctShowMessage({
                title: 'Delete rack',
                text: `Delete “${form.dataset.rackName}”? This removes the empty rack from presets and Rack View.`,
                confirm: true,
                danger: true,
                accept: 'Delete',
            })
        ) {
            if (form.dataset.staticPreview)
                icctToast({
                    title: 'Preview',
                    text: 'Delete rack configurations in the live application.',
                });
            else form.submit();
        }
    }),
);

// Use Inventory's page-size/page controls without changing device-type sort or tab.
const typePager = document.getElementById('device-type-pagination');
if (typePager) {
    typePager.addEventListener('change', (event) => {
        if (event.target.name === 'per_page') typePager.elements.page.value = '1';
        if (['per_page', 'page'].includes(event.target.name)) typePager.requestSubmit();
    });
}

const ruleChoice = document.querySelector('#type-rule-choice');
if (ruleChoice) {
    const data = JSON.parse(document.querySelector('#type-rule-data').textContent);
    const fields = document.querySelector('#type-rule-fields');
    function displayRule(draft, revision) {
        const rule = data.rules[ruleChoice.value] || {};
        fields.hidden = !ruleChoice.value;
        for (const control of fields.querySelectorAll('[data-rule-field]')) {
            const key = control.dataset.ruleField;
            control.disabled = fields.hidden;
            const fallback = key === 'availability_method' ? data.availability : control.options?.[0]?.value;
            control.value = draft[key] ?? rule[key] ?? fallback ?? '';
            if (key === 'host_template') control.dispatchEvent(new Event('change'));
        }
        document.querySelector('#type-rule-revision').value = revision ?? rule.revision ?? '';
    }
    const drafts = new Map();
    let previousChoice = ruleChoice.value;
    ruleChoice.addEventListener('change', () => {
        if (previousChoice) {
            const draft = {};
            for (const control of fields.querySelectorAll('[data-rule-field]')) {
                draft[control.dataset.ruleField] = control.value;
            }
            drafts.set(previousChoice, draft);
        }
        previousChoice = ruleChoice.value;
        displayRule(drafts.get(previousChoice) ?? {}, null);
    });
    bindNewRuleActions(ruleChoice, 'device', button => {
        const payload = new FormData();
        for (const control of fields.querySelectorAll('[data-rule-field]')) payload.set(control.name, control.value);
        saveTypeItem(button, payload, ({rule}) => {
            const template = fields.querySelector('[data-rule-field="host_template"]');
            data.rules[rule.id] = rule;
            ruleChoice.add(new Option(template.selectedOptions[0].text, rule.id));
            ruleChoice.value = String(rule.id);
            ruleChoice.dispatchEvent(new Event('change', {bubbles:true}));
            drafts.delete('new');
        });
    });
    typeEditor.addEventListener('formdata', event => {
        const current = {};
        for (const control of fields.querySelectorAll('[data-rule-field]')) current[control.dataset.ruleField] = control.value;
        if (ruleChoice.value) drafts.set(ruleChoice.value, current);
        const edits = {};
        for (const [id, values] of drafts) {
            if (!data.rules[id]) continue;
            if (Object.keys(values).some(key => String(values[key]) !== String(data.rules[id][key] ?? ''))) {
                edits[id] = {rule_choice:id, device_rule:values, rule_revision:data.rules[id].revision};
            }
        }
        event.formData.set('device_rule_edits', JSON.stringify(edits));
    });
    displayRule(data.draft, data.revision);
}

const diagnosticsPicker = document.querySelector('#diagnostics-picker');
if (diagnosticsPicker) {
    const trigger = document.querySelector('#add-diagnostics');
    const form = document.querySelector('#type-diagnostics-fields');
    const choices = [...form.querySelectorAll('.diagnostic-row')].map(row => {
        const label = document.createElement('label');
        label.className = 'check-row';
        const option = document.createElement('input');
        option.type = 'checkbox';
        const caption = document.createElement('span');
        caption.textContent = row.querySelector('.diagnostic-primary').textContent.trim();
        caption.title = caption.textContent;
        label.append(option, caption);
        diagnosticsPicker.querySelector('.diagnostics-options').append(label);
        return {row, option, methods: [...row.querySelectorAll('[name="diagnostic_tools[]"]')]};
    });
    function refreshRows() {
        for (const {row, methods} of choices) row.hidden = !methods.some(input => input.checked);
        form.hidden = choices.every(({row}) => row.hidden);
    }
    trigger.addEventListener('click', () => {
        for (const {option, methods} of choices) option.checked = methods.some(input => input.checked);
        diagnosticsPicker.showModal();
        diagnosticsPicker.querySelector('.diagnostics-options').scrollTop = 0;
        trigger.setAttribute('aria-expanded', 'true');
    });
    diagnosticsPicker.addEventListener('close', () => trigger.setAttribute('aria-expanded', 'false'));
    diagnosticsPicker.addEventListener('click', event => {
        if (event.target !== diagnosticsPicker) return;
        const bounds = diagnosticsPicker.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right ||
            event.clientY < bounds.top || event.clientY > bounds.bottom) diagnosticsPicker.close();
    });
    diagnosticsPicker.querySelector('[data-apply-diagnostics]').addEventListener('click', () => {
        for (const {option, methods} of choices) {
            if (option.checked !== methods.some(input => input.checked))
                for (const input of methods) input.checked = option.checked;
        }
        form.querySelector('.diagnostics-settings').dispatchEvent(new Event('change', {bubbles:true}));
        diagnosticsPicker.close();
        if (!form.hidden) form.closest('.type-diagnostics').open = true;
    });
    form.addEventListener('change', refreshRows);
    refreshRows();
}
