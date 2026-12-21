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

    if (!registration) {
        const box = document.getElementById('uvu-load-profile');
        if (!box || typeof uvuCustomers === 'undefined') return;
        field('phone')?.closest('.form-row')?.after(box);
        const load = box.querySelector('[data-uvu-load]');
        const choices = box.querySelector('[data-uvu-choices]');
        const choice = choices.querySelector('select');
        const selectAuxiliary = box.querySelector('[data-uvu-select]');
        const emailRow = box.querySelector('[data-uvu-import-email]');
        const importedEmail = emailRow.querySelector('input');
        const message = box.querySelector('[data-uvu-import-message]');
        let request;
        box.hidden = false;

        async function loadProfile(code = '') {
            const identity = formatRut(rut.value);
            if (!identity) {
                message.textContent = 'Ingresa un RUT válido antes de cargar la ficha.';
                rut.focus();
                return;
            }
            if (!code) choices.hidden = true;
            const controller = new AbortController();
            request = controller;
            load.disabled = selectAuxiliary.disabled = true;
            message.textContent = 'Consultando Softland…';
            try {
                const body = new URLSearchParams({ action: 'uvu_customer_load_profile', nonce: box.dataset.nonce,
                    customer_id: box.dataset.customer, rut: identity, auxiliary_code: code });
                const response = await fetch(uvuCustomers.url, { method: 'POST', body, credentials: 'same-origin', signal: controller.signal });
                const result = await response.json();
                if (request !== controller) return;
                if (!result.success) {
                    message.textContent = result.data?.message ?? 'No se pudo cargar la ficha.';
                    return;
                }
                const data = result.data;
                if (Array.isArray(data.candidates)) {
                    choice.replaceChildren(new Option('Selecciona un auxiliar', ''),
                        ...data.candidates.map(aux => new Option(aux.code + (aux.name ? ' · ' + aux.name : ''), aux.code)));
                    choices.hidden = false;
                    message.textContent = 'Hay varios auxiliares con el mismo RUT. Selecciona cuál quieres cargar.';
                    choice.focus();
                    return;
                }
                const profile = data.profile;
                rut.value = data.rut;
                for (const key of ['first_name', 'last_name', 'address', 'phone']) {
                    const input = field(key);
                    if (profile[key] && (input.maxLength < 0 || profile[key].length <= input.maxLength)) input.value = profile[key];
                }
                business.value = profile.business_name;
                const hasActivity = Array.from(activity.options).some(option => option.value === profile.activity_code);
                activity.value = hasActivity ? profile.activity_code : '';
                updateActivity();
                const hasRegion = Array.from(region.options).some(option => option.value === profile.region_code);
                if (profile.region_code && hasRegion) {
                    region.value = profile.region_code;
                    updateCommunes();
                    if (Array.from(commune.options).some(option => option.value === profile.commune_code && !option.disabled)) {
                        commune.value = profile.commune_code;
                    }
                }
                importedEmail.value = profile.email;
                emailRow.hidden = !profile.email;
                const notices = ['Ficha de ' + data.auxiliary_code + ' cargada. Revisa los datos antes de guardar.'];
                if (data.contacts_unavailable) notices.push('No se pudo consultar el listado de contactos.');
                if ((profile.region_code && region.value !== profile.region_code) || (profile.commune_code && commune.value !== profile.commune_code)) {
                    notices.push('La ubicación de Softland no está disponible en las opciones visibles de la tienda.');
                }
                if (box.dataset.linkedAuxiliary && box.dataset.linkedAuxiliary !== data.auxiliary_code) {
                    notices.push('El auxiliar cargado es distinto al vínculo de esta cuenta. Revisa el vínculo antes de actualizar Softland.');
                }
                message.textContent = notices.join(' ');
            } catch {
                if (request === controller) message.textContent = 'No se pudo cargar la ficha. Intenta nuevamente.';
            } finally {
                if (request === controller) {
                    request = undefined;
                    load.disabled = selectAuxiliary.disabled = false;
                }
            }
        }
        load.addEventListener('click', () => loadProfile());
        selectAuxiliary.addEventListener('click', () => {
            if (choice.value) loadProfile(choice.value);
            else choice.focus();
        });
        rut.addEventListener('input', () => {
            request?.abort();
            request = undefined;
            load.disabled = selectAuxiliary.disabled = false;
            choices.hidden = emailRow.hidden = true;
            importedEmail.value = '';
            message.textContent = '';
        });
        return;
    }

    if (!form || !status) return;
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
                status.textContent = 'Revisa la región y comuna y completa los datos restantes.';
            } else {
                status.textContent = '';
            }
        } catch {
            if (controller !== activeRequest) return;
            lastLookup = '';
            status.textContent = 'No se pudo consultar Softland. Puedes completar los datos manualmente.';
        }
    }

    for (const input of [region, commune]) input.addEventListener('change', () => autoFilled.delete(input));
    rut.addEventListener('input', clearSuggestions);
    rut.addEventListener('blur', prefill);
})();
