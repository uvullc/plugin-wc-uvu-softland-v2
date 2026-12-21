(() => {
    const normalizeName = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

    function formatRut(value) {
        const raw = value.trim().toUpperCase().replace(/[.-]/g, '');
        if (!/^[1-9]\d{0,7}[\dK]$/.test(raw)) return '';
        const body = raw.slice(0, -1);
        const digit = raw.slice(-1);
        const remainder = 11 - [...body].reverse().reduce((sum, number, i) => sum + Number(number) * (2 + i % 6), 0) % 11;
        if (digit !== (remainder === 11 ? '0' : remainder === 10 ? 'K' : String(remainder))) return '';
        return body.replace(/\B(?=(\d{3})+(?!\d))/g, '.') + '-' + digit;
    }

    function searchableActivity(select, wrapper) {
        const options = [...select.options].filter(option => option.value && !option.disabled);
        const label = wrapper.querySelector('label');
        if (!label || !options.length) return null;
        wrapper.querySelector('#uvu-activity-search')?.remove();
        wrapper.querySelector('label[for="uvu-activity-search"]')?.remove();

        const control = document.createElement('div');
        control.className = 'uvu-activity-picker';
        const input = document.createElement('input');
        input.type = 'text';
        input.id = 'uvu-activity-search';
        input.className = 'input-text';
        input.placeholder = 'Escribe o selecciona un giro';
        input.autocomplete = 'off';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        const list = document.createElement('ul');
        list.id = 'uvu-activity-options';
        list.className = 'uvu-activity-options';
        list.hidden = true;
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', 'Giros disponibles');
        input.setAttribute('aria-controls', list.id);
        const code = document.createElement('input');
        code.type = 'hidden';
        code.name = select.name;
        control.append(input, list, code);
        select.replaceWith(control);
        label.htmlFor = input.id;

        let matches = [];
        let active = -1;
        let committed = select.value;
        function sync() {
            committed = select.value;
            code.value = committed;
            input.value = options.find(option => option.value === committed)?.text ?? '';
            input.setCustomValidity('');
        }
        function close() {
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        }
        function highlight(index, scroll = false) {
            if (!matches.length) return;
            active = Math.max(0, Math.min(index, matches.length - 1));
            [...list.children].forEach((element, position) => {
                element.classList.toggle('is-active', position === active);
            });
            const element = list.children[active];
            input.setAttribute('aria-activedescendant', element.id);
            if (scroll) element.scrollIntoView({ block: 'nearest' });
        }
        function choose(option) {
            select.value = option.value;
            sync();
            close();
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
        function open(all = false) {
            const term = all ? '' : normalizeName(input.value);
            matches = options.filter(option => normalizeName(option.text).includes(term));
            const items = matches.map((option, index) => {
                const item = document.createElement('li');
                item.id = `uvu-activity-option-${index}`;
                item.textContent = option.text;
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', String(option.value === select.value));
                item.addEventListener('mousedown', event => event.preventDefault());
                item.addEventListener('click', () => choose(option));
                return item;
            });
            if (!items.length) {
                const message = document.createElement('li');
                message.textContent = 'No hay giros que coincidan.';
                message.setAttribute('role', 'presentation');
                items.push(message);
            }
            list.replaceChildren(...items);
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            input.removeAttribute('aria-activedescendant');
            active = -1;
        }
        input.addEventListener('focus', () => open(Boolean(select.value)));
        input.addEventListener('click', () => { if (list.hidden) open(Boolean(select.value)); });
        input.addEventListener('input', () => {
            select.value = '';
            code.value = '';
            input.setCustomValidity(input.value.trim() ? 'Selecciona un giro de la lista.' : '');
            select.dispatchEvent(new Event('change', { bubbles: true }));
            open();
        });
        input.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                if (list.hidden) return;
                event.preventDefault();
                select.value = committed;
                sync();
                close();
            } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) open(Boolean(select.value));
                highlight(active === -1 && event.key === 'ArrowUp' ? matches.length - 1 : active + (event.key === 'ArrowDown' ? 1 : -1), true);
            } else if (event.key === 'Enter' && !list.hidden) {
                event.preventDefault();
                if (active >= 0) choose(matches[active]);
                else if (matches.length === 1) choose(matches[0]);
            }
        });
        input.addEventListener('blur', close);
        sync();
        return { input, code, sync };
    }

    const field = name => document.getElementById('uvu_' + name);
    const region = field('region_code');
    const commune = field('commune_code');
    const business = field('business_name');
    const activity = field('activity_code');
    const rut = field('rut');
    if (!region || !commune || !business || !activity || !rut) return;
    if (rut.dataset.uvuInitialized) return;
    rut.dataset.uvuInitialized = '1';

    const form = rut.form;
    const registration = region.required;
    const status = document.getElementById('uvu-prefill-status');
    const activityRow = activity.closest('[data-uvu-activity]');
    const picker = activityRow && searchableActivity(activity, activityRow);
    let suggestedActivity = '';
    const updateCommunes = () => {
        for (const option of commune.options) {
            if (!option.value) continue;
            option.hidden = option.disabled = option.dataset.region !== region.value;
        }
        if (commune.selectedOptions[0]?.disabled) commune.value = '';
    };
    const updateActivity = () => {
        const visible = business.value.trim() !== '';
        activityRow.hidden = !visible;
        activity.disabled = !visible;
        const constraint = picker ? picker.input : activity;
        constraint.disabled = !visible;
        constraint.required = visible && registration;
        if (picker) picker.code.disabled = !visible;
        if (visible && !activity.value && suggestedActivity) activity.value = suggestedActivity;
        picker?.sync();
    };

    region.addEventListener('change', updateCommunes);
    business.addEventListener('input', updateActivity);
    rut.addEventListener('blur', () => {
        const formatted = formatRut(rut.value);
        if (formatted) rut.value = formatted;
    });
    updateCommunes();
    updateActivity();

    if (!registration || !form || !status) return;
    const email = form.querySelector('input[name=email]');
    const emailRow = email?.closest('.form-row, p');
    const phoneRow = field('phone')?.closest('.form-row, p');
    if (emailRow && phoneRow && emailRow !== phoneRow) phoneRow.after(emailRow);
    const emailLabel = emailRow?.querySelector('label');
    if (emailLabel && !emailLabel.querySelector('.required')) {
        const star = document.createElement('span');
        star.className = 'required';
        star.setAttribute('aria-hidden', 'true');
        star.textContent = ' *';
        emailLabel.append(star);
    }

    const autoFilled = new Map();
    let activeRequest;
    let lastLookup = '';
    function clearSuggestions() {
        activeRequest?.abort();
        activeRequest = undefined;
        lastLookup = '';
        status.textContent = '';
        suggestedActivity = '';
        for (const [input, value] of autoFilled) {
            if (input.value === value) input.value = '';
        }
        autoFilled.clear();
        updateCommunes();
        picker?.sync();
    }

    function fill(input, value) {
        if (!value || input.value || !Array.from(input.options).some(option => option.value === value && !option.disabled)) return;
        input.value = value;
        autoFilled.set(input, value);
    }

    async function prefill() {
        const identity = formatRut(rut.value);
        if (!identity || identity === lastLookup) return;
        rut.value = identity;
        lastLookup = identity;
        const controller = new AbortController();
        activeRequest = controller;
        status.textContent = 'Consultando Softland…';
        try {
            const body = new URLSearchParams({ action: 'uvu_customer_prefill', nonce: uvuCustomers.nonce, rut: identity });
            const response = await fetch(uvuCustomers.url, { method: 'POST', body, credentials: 'same-origin', signal: controller.signal });
            const result = await response.json();
            if (controller !== activeRequest) return;
            if (!result.success) {
                status.textContent = result.data?.message ?? 'Completa los datos manualmente.';
                lastLookup = '';
                return;
            }
            const profile = result.data.profile;
            if (profile) {
                fill(region, profile.region_code);
                updateCommunes();
                if (region.value === profile.region_code) fill(commune, profile.commune_code);
                if (!activity.value && !picker?.input.value.trim()) suggestedActivity = profile.activity_code ?? '';
                if (!activity.disabled && !picker?.input.value.trim()) {
                    fill(activity, suggestedActivity);
                    if (autoFilled.has(activity)) picker?.sync();
                }
                status.textContent = 'Revisa los datos precargados y completa los campos restantes.';
            } else {
                status.textContent = '';
            }
        } catch {
            if (controller !== activeRequest) return;
            lastLookup = '';
            status.textContent = 'No se pudo consultar Softland. Puedes completar los datos manualmente.';
        }
    }

    for (const input of [region, commune, activity]) input.addEventListener('change', () => {
        autoFilled.delete(input);
        if (input === activity) suggestedActivity = '';
    });
    business.addEventListener('input', () => {
        if (!activity.disabled && suggestedActivity && activity.value === suggestedActivity) autoFilled.set(activity, suggestedActivity);
    });
    rut.addEventListener('input', clearSuggestions);
    rut.addEventListener('blur', prefill);
})();
