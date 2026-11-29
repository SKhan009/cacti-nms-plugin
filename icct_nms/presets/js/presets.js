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
const typeList = document.querySelector('.device-types-list');
const typeAdd = document.querySelector('#add-device-type');
let typeStep = 0;

function showTypeStep(step) {
    typeStep = step;
    if (step === 1) updateSnmpEditor();
    typeEditor.querySelectorAll('[data-type-panel]').forEach((panel, index) => {
        panel.hidden = index !== step;
    });
    typeEditor.querySelectorAll('.steps li').forEach((item, index) => {
        item.classList.toggle('current', index === step);
        const button = item.querySelector('button');
        if (index === step) button.setAttribute('aria-current', 'step');
        else button.removeAttribute('aria-current');
    });
    document.querySelector('#type-previous').disabled = step === 0;
    document.querySelector('#type-next').hidden = step === 1;
    typeSaveButton.hidden = step !== 1;
    typeList.hidden = true;
    typeAdd.hidden = true;
}

const typePicker = document.querySelector('#type-picker');
const protocolSections = [...document.querySelectorAll('[data-type-protocol]')];
let typeSnmpItems = JSON.parse(document.querySelector('#type-snmp-data')?.textContent || '{}');

function selectTypeProtocols(keys) {
    for (const section of protocolSections) {
        const selected = keys.includes(section.dataset.typeProtocol);
        section.hidden = !selected;
        section.querySelector('[name="type_protocols[]"]').disabled = !selected;
        if (!selected) section.open = false;
    }
}
document.querySelector('#type-add-protocol')?.addEventListener('click', () => {
    for (const option of typePicker.querySelectorAll('[data-type-choice]')) {
        option.checked = protocolSections.some(section =>
            section.dataset.typeProtocol === option.dataset.typeChoice && !section.hidden);
    }
    typePicker.showModal();
});
document.querySelector('#type-confirm-protocols')?.addEventListener('click', () => {
    const choices = [...typePicker.querySelectorAll(':checked')].map(option => option.dataset.typeChoice);
    const added = protocolSections.find(section => section.hidden && choices.includes(section.dataset.typeProtocol));
    selectTypeProtocols(choices);
    if (added) added.open = true;
    typePicker.close();
});
for (const section of protocolSections) {
    section.querySelector('[data-remove-type-protocol]').addEventListener('click', () => {
        selectTypeProtocols(protocolSections.filter(item => item !== section && !item.hidden)
            .map(item => item.dataset.typeProtocol));
    });
}
function updateSnmpEditor() {
    const link = document.querySelector('#type-snmp-link');
    if (!link) return;
    const id = typeEditor.elements.snmp_id.value;
    const url = new URL(link.dataset.url, document.baseURI);
    if (Number(id) > 0) {
        url.searchParams.set('action', 'edit');
        url.searchParams.set('id', id);
    }
    link.href = url.href;
    const container = document.querySelector('#type-snmp-items');
    container.replaceChildren();
    for (const item of typeSnmpItems[id] || []) {
        const heading = document.createElement('h4');
        heading.textContent = 'SNMP option ' + item.sequence;
        const grid = document.createElement('div');
        grid.className = 'protocol-grid cols-4';
        const labels = {snmp_version:'SNMP Version', snmp_port:'SNMP Port', snmp_timeout:'SNMP Timeout (ms)',
            snmp_retries:'SNMP Retries', max_oids:'Maximum OIDs Per Get Request'};
        if (Number(item.snmp_version) === 3) Object.assign(labels, {
            snmp_auth_protocol:'SNMP Auth Protocol (V3)', snmp_priv_protocol:'SNMP Privacy Protocol (V3)',
            snmp_context:'SNMP Context', snmp_engine_id:'SNMP Engine ID'
        });
        for (const [key, label] of Object.entries(labels)) {
            const field = document.createElement('label');
            field.className = 'field';
            const caption = document.createElement('span');
            caption.className = 'field-label';
            caption.textContent = label;
            const input = document.createElement('input');
            input.readOnly = true;
            input.value = item[key] ?? '';
            field.append(caption, input);
            grid.append(field);
        }
        container.append(heading, grid);
    }
}
document.querySelector('#refresh-type-snmp')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const select = typeEditor.elements.snmp_id;
    const status = document.querySelector('#type-snmp-status');
    button.disabled = true;
    try {
        const response = await fetch('presets/controllers/presets.php?tab=device-type&options=snmp');
        if (!response.ok) throw new Error();
        const {groups, items} = await response.json();
        typeSnmpItems = items;
        const selected = select.value;
        select.replaceChildren(new Option('Unassigned', '0'));
        for (const [id, name] of Object.entries(groups)) select.add(new Option(name, id));
        select.value = Object.hasOwn(groups, selected) ? selected : '0';
        updateSnmpEditor();
        status.textContent = 'Option sets refreshed.';
    } catch {
        status.textContent = 'Could not refresh SNMP option sets.';
    } finally {
        button.disabled = false;
    }
});

typeEditor?.elements.snmp_id?.addEventListener('change', updateSnmpEditor);
typeEditor?.querySelectorAll('[data-type-step]').forEach((button) => {
    button.addEventListener('click', () => showTypeStep(Number(button.dataset.typeStep)));
});
function nextTypeStep() {
    const panel = typeEditor.querySelectorAll('[data-type-panel]')[typeStep];
    for (const input of panel.querySelectorAll('input, select, textarea')) {
        if (!input.reportValidity()) return;
    }
    showTypeStep(typeStep + 1);
}
document.querySelector('#type-next')?.addEventListener('click', nextTypeStep);
document.querySelector('#type-previous')?.addEventListener('click', () => showTypeStep(typeStep - 1));
typeEditor?.addEventListener('invalid', (event) => {
    const panel = event.target.closest('[data-type-panel]');
    if (panel?.hidden) showTypeStep(Number(panel.id.slice(-1)));
}, true);
typeEditor?.addEventListener('submit', (event) => {
    if (typeStep < 1) {
        event.preventDefault();
        nextTypeStep();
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
    selectTypeProtocols(type.protocols ?? (Number(type.snmp_id) > 0 ? ['snmp'] : []));
    for (const section of protocolSections) section.open = false;
    const status = document.querySelector('#type-snmp-status');
    if (status) status.textContent = '';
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
    if (typeEditor.elements.snmp_id) typeEditor.elements.snmp_id.value = type.snmp_id ?? 0;
    for (const view of ['network', 'rack'])
        fields[`display_${view}`] = type.display_modes?.[view] ?? (type.type_id ? 'icon' : '');
    for (const [name, value] of Object.entries(fields)) typeEditor.elements[name].value = value;
    document.querySelector('#type-editor-title').textContent = type.type_id
        ? 'Edit Device Type'
        : 'Add Device Type';
    typeSaveButton.textContent = type.type_id ? 'Save' : 'Add';
    typeEditor.hidden = false;
    showTypeStep(0);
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
document.querySelector('#add-device-type')?.addEventListener('click', () => openTypeEditor());
document.querySelector('#cancel-device-type')?.addEventListener('click', () => {
    typeEditor.hidden = true;
    typeList.hidden = false;
    typeAdd.hidden = false;
    typeAdd.focus();
    closeIconPicker();
});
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
if (typeEditor && !typeEditor.hidden) {
    showTypeStep(0);
    updateTypeIcon();
}
document
    .querySelectorAll('[data-edit-type]')
    .forEach((button) =>
        button.addEventListener('click', () => openTypeEditor(JSON.parse(button.dataset.editType))),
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
