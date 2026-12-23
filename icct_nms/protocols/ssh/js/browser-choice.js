(() => {
    const group = document.querySelector('[data-ssh-browser]');
    if (!group || group.dataset.ready) return;
    group.dataset.ready = '1';
    const sync = () => group.querySelectorAll('input').forEach(input => {
        input.checked = input.value ? new URL(input.value).origin === location.origin :
            input.disabled && location.protocol === 'http:';
    });
    sync();
    group.addEventListener('change', event => {
        if (event.target.disabled || !event.target.value) return;
        const next = new URL(event.target.value);
        sync();
        if (next.origin === location.origin) return;
        next.pathname = location.pathname;
        const current = new URL(location.href);
        for (const key of ['id', 'host_id', 'view']) {
            const value = current.searchParams.get(key);
            if (/^\d+$/.test(value)) next.searchParams.set(key, value);
        }
        next.hash = 'protocol';
        location.assign(next.href);
    });
})();
