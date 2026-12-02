/** Keep section links on the current feature page while assets use the plugin base. */
document.addEventListener(
    'click',
    function (event) {
        const link = event.target.closest('a[href^="#"]');
        if (
            !link ||
            event.defaultPrevented ||
            event.button !== 0 ||
            event.metaKey ||
            event.ctrlKey ||
            event.shiftKey ||
            event.altKey
        )
            return;
        event.preventDefault();
        const hash = link.getAttribute('href');
        if (hash !== '#') window.location.hash = hash;
    },
    true,
);

document.addEventListener('DOMContentLoaded', function () {
    const menu = document.querySelector('.header-menu');
    if (!menu) return;

    const button = menu.querySelector('.icon-button');
    const sections = menu.querySelectorAll('.settings-menu-trigger');

    function openSection(selected) {
        sections.forEach(function (trigger) {
            const open = trigger === selected;
            trigger.setAttribute('aria-expanded', String(open));
            document.getElementById(trigger.getAttribute('aria-controls')).hidden = !open;
        });
    }

    function openMenu(open) {
        button.setAttribute('aria-expanded', String(open));
        document.body.classList.toggle('navigation-menu-open', open);
        if (!open) openSection(null);
    }

    button.addEventListener('click', function () {
        openMenu(button.getAttribute('aria-expanded') !== 'true');
    });

    sections.forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            openSection(trigger.getAttribute('aria-expanded') === 'true' ? null : trigger);
        });
    });

    document.addEventListener('click', function (event) {
        if (!menu.contains(event.target)) openMenu(false);
    });

    menu.addEventListener('focusout', function (event) {
        if (event.relatedTarget && !menu.contains(event.relatedTarget)) openMenu(false);
    });

    menu.addEventListener('keydown', function (event) {
        const section = event.target.closest('.installation-settings-menu');
        const trigger = section?.querySelector('.settings-menu-trigger');
        if (event.key === 'ArrowRight' && trigger && event.target === trigger) {
            openSection(trigger);
            section.querySelector('.settings-submenu a')?.focus();
        } else if ((event.key === 'ArrowLeft' || event.key === 'Escape') &&
                   trigger?.getAttribute('aria-expanded') === 'true') {
            trigger.focus();
            openSection(null);
        } else if (event.key === 'Escape') {
            openMenu(false);
            button.focus();
        } else {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
    });
});
