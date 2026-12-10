'use strict';
(() => {
    const root = document.querySelector('.authentication-page');
    if (!root) return;
    const control = (name) => root.querySelector(`[name="${name}"]`);
    const showField = (name, show) => {
        const field = control(name)?.closest('.field');
        if (field) field.hidden = !show;
    };
    const showSection = (name, show) => {
        const section = root.querySelector(`[data-auth-section="${name}"]`);
        if (section) section.hidden = !show;
    };
    const update = () => {
        const method = control('auth_method').value;
        const ldap = method === '3';
        const mode = control('ldap_mode')?.value;
        showField('auth_cache_enabled', method !== '0');
        showSection('special_users_header', method !== '0');
        showSection('basic_header', method === '2');
        showSection('secpass_header', ['1', '3', '4'].includes(method));
        showSection('secpass_lock_header', ['1', '3', '4'].includes(method));
        showSection('ldap_general_header', ldap);
        showSection('cn_header', ldap);
        showSection('ldap_group_header', ldap && control('ldap_group_require')?.checked);
        showSection('ldap_search_base_header', ldap && mode !== '0');
        showField('ldap_specific_dn', mode === '2');
        showField('ldap_specific_password', mode === '2');
        showField('ldap_specific_password_confirm', mode === '2');
    };
    ['auth_method', 'ldap_mode', 'ldap_group_require'].forEach((name) =>
        control(name)?.addEventListener('change', update),
    );
    update();
})();
