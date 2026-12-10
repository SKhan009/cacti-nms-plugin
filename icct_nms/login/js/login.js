(() => {
    const password = document.getElementById('login_password');
    const reveal = document.querySelector('.login-reveal');
    reveal?.addEventListener('click', () => {
        const show = password.type === 'password';
        password.type = show ? 'text' : 'password';
        reveal.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        reveal.setAttribute('aria-pressed', String(show));
    });
    const username = document.getElementById('login_username');
    (username?.value ? password : username)?.focus();
    const realm = document.getElementById('realm');
    document.getElementById('login')?.addEventListener('submit', () => {
        if (realm) {
            try {
                localStorage.setItem('icct_login_realm', realm.value);
            } catch (_) {}
        }
    });
    if (realm) {
        try {
            const preferred = localStorage.getItem('icct_login_realm');
            if ([...realm.options].some((option) => option.value === preferred))
                realm.value = preferred;
        } catch (_) {}
    }
})();
