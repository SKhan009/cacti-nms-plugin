(() => {
    const preview = document.querySelector('.discovery-preview');
    if (!preview) return;
    const items = [...preview.querySelectorAll('.discovery-preview-item')];
    const size = preview.querySelector('#previewSize');
    if (!size) return;
    const previous = preview.querySelector('#previewPrevious');
    const next = preview.querySelector('#previewNext');
    const pageNumber = preview.querySelector('#previewPageNumber');
    preview.querySelectorAll('.preview-accordion-toggle').forEach(button => {
        button.addEventListener('click', () => {
            const expanded = button.getAttribute('aria-expanded') !== 'true';
            button.setAttribute('aria-expanded', String(expanded));
            button.title = expanded ? 'Collapse device details' : 'Expand device details';
            document.getElementById(button.getAttribute('aria-controls')).hidden = !expanded;
        });
    });
    let page = 1;
    function render() {
        const limit = [10, 25, 50, 100].includes(Number(size.value)) ? Number(size.value) : 10;
        const pages = Math.max(1, Math.ceil(items.length / limit));
        page = Math.max(1, Math.min(page, pages));
        items.forEach((item, index) => { item.hidden = index < (page - 1) * limit || index >= page * limit; });
        preview.querySelector('#previewRange').textContent = `${items.length ? (page - 1) * limit + 1 : 0}–${Math.min(page * limit, items.length)} of ${items.length} devices`;
        pageNumber.replaceChildren(...Array.from({length: pages}, (_, i) =>
            new Option(String(i + 1), String(i + 1), false, i + 1 === page)));
        preview.querySelector('#previewPage').textContent = `of ${pages} ${pages === 1 ? 'page' : 'pages'}`;
        previous.disabled = page === 1;
        next.disabled = page === pages;
    }
    pageNumber.addEventListener('change', () => { page = Number(pageNumber.value); render(); });
    size.addEventListener('change', () => { page = 1; render(); });
    previous.addEventListener('click', () => { page--; render(); });
    next.addEventListener('click', () => { page++; render(); });
    render();
})();
