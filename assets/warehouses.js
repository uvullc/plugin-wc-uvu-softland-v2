document.querySelectorAll('[data-uvu-warehouse-picker]').forEach((picker) => {
    const field = picker.querySelector('[data-uvu-warehouse-filter]');
    if (!field) return;

    const search = field.querySelector('input');
    const list = picker.querySelector('[data-uvu-warehouse-list]');
    const empty = picker.querySelector('[data-uvu-warehouse-empty]');
    const counter = picker.querySelector('[data-uvu-warehouse-count]');
    const warning = picker.querySelector('[data-uvu-warehouse-limit]');
    const normalize = (text) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().trim();
    const rows = Array.from(list.querySelectorAll('[data-uvu-warehouse-row]'), (row) => ({
        element: row, searchText: normalize(row.textContent),
    }));

    field.hidden = false;
    search.addEventListener('input', () => {
        const terms = normalize(search.value).split(/\s+/);
        let found = false;
        rows.forEach(({ element, searchText }) => {
            element.hidden = !terms.every((term) => searchText.includes(term));
            if (!element.hidden) found = true;
        });
        empty.hidden = found;
        list.scrollTop = 0;
    });

    list.addEventListener('change', (event) => {
        const selected = list.querySelectorAll('input:checked').length;
        const exceedsLimit = selected > 20 && event.target.checked;
        if (exceedsLimit) event.target.checked = false;
        warning.hidden = !exceedsLimit;
        counter.textContent = `${exceedsLimit ? selected - 1 : selected} de 20 seleccionadas`;
    });
});
