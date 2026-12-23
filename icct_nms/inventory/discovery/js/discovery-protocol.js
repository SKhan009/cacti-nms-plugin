(() => {
    const mode = document.getElementById('discovery-mode');
    if (!mode) return;
    const form = mode.form;
    const port = form.elements.ssh_port;
    const snmp = form.elements.snmp_id;
    function update() {
        const sshOnly = mode.value === 'ssh';
        port.disabled = mode.value === 'snmp';
        port.required = !port.disabled;
        port.closest('.field').hidden = port.disabled;
        const autoAdd = form.elements.add_to_cacti;
        if (autoAdd) {
            autoAdd.disabled = sshOnly;
            autoAdd.closest('.field').hidden = sshOnly;
        }
        form.querySelectorAll('[data-ssh-review]').forEach(el => { el.hidden = !sshOnly; });
        snmp.disabled = sshOnly;
        snmp.required = !sshOnly;
        snmp.closest('.field').hidden = sshOnly;
        form.querySelectorAll('[data-snmp-discovery]').forEach(el => { el.hidden = sshOnly; });
        form.querySelectorAll('[name="scan_methods[]"],[name="scan_ports"]').forEach(el => {
            el.disabled = sshOnly;
        });
    }
    mode.addEventListener('change', update);
    update();
})();
