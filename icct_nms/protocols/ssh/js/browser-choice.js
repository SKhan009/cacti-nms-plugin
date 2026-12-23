(() => {
    const group = document.querySelector('[data-ssh-browser]');
    if (!group || group.dataset.ready) return;
    group.dataset.ready = '1';
    const sync = () => group.querySelectorAll('input').forEach(input => {
        input.checked = new URL(input.value).origin === location.origin;
    });
    sync();
    group.addEventListener('change', event => {
        const next = new URL(event.target.value);
        sync();
        if (next.origin === location.origin) return;
        const warning = next.protocol === 'http:' ? 'HTTP exposes credentials and terminal traffic. ' : '';
        if (!window.confirm(warning + 'Switch browser connection? This reloads the page, closes this terminal and discards unsaved edits.')) return;
        next.pathname = location.pathname;
        const current = new URL(location.href);
        for (const key of ['id', 'host_id', 'view']) {
            const value = current.searchParams.get(key);
            if (/^\d+$/.test(value)) next.searchParams.set(key, value);
        }
        if (location.hash === '#protocol') next.hash = 'protocol';
        location.assign(next.href);
    });
})();
