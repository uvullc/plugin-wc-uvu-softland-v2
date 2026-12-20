(() => {
    const field = name => document.getElementById(`uvu_${name}`);
    const region = field('region_code');
    const commune = field('commune_code');
    const business = field('business_name');
    const activity = field('activity_code');
    const rut = field('rut');
    if (!region || !commune || !business || !activity || !rut) return;

    const updateCommunes = () => {
        for (const option of commune.options) {
            if (!option.value) continue;
            option.hidden = option.disabled = option.dataset.region !== region.value;
        }
        if (commune.selectedOptions[0]?.disabled) commune.value = '';
    };
    const updateActivity = () => {
        const visible = business.value.trim() !== '';
        activity.closest('p').hidden = !visible;
        activity.disabled = !visible;
        activity.required = visible && region.required;
        if (!visible) activity.value = '';
    };
    const formatRut = () => {
        const raw = rut.value.trim().toUpperCase().replace(/[.-]/g, '');
        if (/^[1-9]\d{0,7}[\dK]$/.test(raw)) {
            rut.value = `${raw.slice(0, -1).replace(/\B(?=(\d{3})+(?!\d))/g, '.')}-${raw.slice(-1)}`;
        }
    };
    region.addEventListener('change', updateCommunes);
    business.addEventListener('input', updateActivity);
    rut.addEventListener('blur', formatRut);
    updateCommunes();
    updateActivity();

    const requestButton = document.getElementById('uvu-request-prefill');
    const confirmButton = document.getElementById('uvu-confirm-prefill');
    const status = document.getElementById('uvu-prefill-status');
    const email = document.querySelector('form.woocommerce-form-register input[name=email]');
    const proof = field('verified_token');
    if (!requestButton || !confirmButton || !email || !proof) return;

    async function prefill(code) {
        const identity = { email: email.value, rut: rut.value };
        const body = new URLSearchParams({ action: 'uvu_customer_prefill', nonce: uvuCustomers.nonce, ...identity, code });
        requestButton.disabled = confirmButton.disabled = true;
        status.textContent = code ? 'Consultando el RUT…' : 'Enviando el código…';
        try {
            const response = await fetch(uvuCustomers.url, { method: 'POST', body, credentials: 'same-origin' });
            const result = await response.json();
            if (identity.email !== email.value || identity.rut !== rut.value) {
                status.textContent = 'El RUT o correo cambió. Pide un código para los datos actuales.';
                return;
            }
            if (result.data?.token) proof.value = result.data.token;
            if (!result.success) {
                status.textContent = result.data?.message ?? 'Completa los datos manualmente.';
                return;
            }
            if (result.data.sent) {
                document.getElementById('uvu-prefill-code-row').hidden = false;
                document.getElementById('uvu-prefill-code').focus();
                status.textContent = 'Enviamos un código a tu correo.';
                return;
            }
            const data = result.data.profile;
            if (data) {
                for (const name of ['business_name', 'activity_code', 'region_code', 'commune_code', 'address', 'phone']) {
                    if (data[name] && !field(name).value) field(name).value = data[name];
                }
                updateCommunes();
                updateActivity();
            }
            document.getElementById('uvu-prefill-code-row').hidden = true;
            status.textContent = data ? 'Datos cargados. Revísalos antes de registrarte.' : 'Correo verificado. Completa los datos de tu registro.';
        } catch {
            status.textContent = 'No se pudo completar la consulta. Puedes continuar manualmente.';
        } finally {
            requestButton.disabled = confirmButton.disabled = false;
        }
    }

    for (const input of [email, rut]) input.addEventListener('input', () => { proof.value = ''; });
    requestButton.addEventListener('click', () => prefill(''));
    confirmButton.addEventListener('click', () => {
        const code = document.getElementById('uvu-prefill-code').value.trim();
        if (/^\d{6}$/.test(code)) void prefill(code);
        else status.textContent = 'Ingresa los seis dígitos del código.';
    });
})();
