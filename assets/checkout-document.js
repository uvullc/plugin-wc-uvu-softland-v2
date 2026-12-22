(() => {
    const $ = window.jQuery;

    function setup(form, publish = () => {}) {
        const invoice = form.querySelector('[data-uvu-invoice]');
        const status = form.querySelector('[data-uvu-invoice-status]');
        const panel = invoice.querySelector('.uvu-invoice-fields');
        const fields = [...panel.querySelectorAll('input, select')];
        const region = form.querySelector('#uvu-invoice-region_code');
        const commune = form.querySelector('#uvu-invoice-commune_code');
        const activity = form.querySelector('#uvu-invoice-activity_code');
        const signedIn = form.dataset.signedIn === '1';
        let catalogs;
        let loading;
        let disposed = false;
        const type = () => form.querySelector('input[type="radio"]:checked').value;

        function publishValues() {
            const selected = type();
            const values = { type: selected };
            for (const field of fields) {
                values[field.name.slice('uvu_document['.length, -1)] = selected === 'F' ? field.value : '';
            }
            publish(values);
        }

        function options(select, items, selected) {
            select.replaceChildren(new Option('Selecciona', ''));
            for (const item of items) select.add(new Option(item.name, String(item.code)));
            select.value = items.some(item => String(item.code) === selected) ? selected : '';
        }

        function updateCommunes(selected = commune.value) {
            options(commune, catalogs.communes.filter(item => String(item.region_code) === region.value), selected);
            commune.disabled = type() !== 'F' || !region.value;
        }

        function loadCatalogs() {
            if (loading || catalogs) return;
            status.textContent = 'Cargando opciones de facturación…';
            const url = new URL(form.dataset.catalogUrl);
            url.searchParams.set('action', 'uvu_invoice_catalogs');
            url.searchParams.set('_ajax_nonce', form.dataset.nonce);
            loading = fetch(url, { credentials: 'same-origin', cache: 'no-store' })
                .then(response => {
                    if (!response.ok) throw new Error();
                    return response.json();
                })
                .then(result => {
                    if (disposed) return;
                    const data = result.data;
                    if (!result.success || !['activities', 'regions', 'communes'].every(key => Array.isArray(data?.[key]))) {
                        throw new Error();
                    }
                    catalogs = data;
                    options(activity, catalogs.activities, activity.dataset.initial);
                    options(region, catalogs.regions, region.dataset.initial);
                    updateCommunes(commune.dataset.initial);
                    status.textContent = '';
                    update();
                })
                .catch(() => {
                    if (disposed) return;
                    status.textContent = 'No se pudieron cargar las opciones. ';
                    const retry = document.createElement('button');
                    retry.type = 'button';
                    retry.textContent = 'Reintentar';
                    retry.addEventListener('click', loadCatalogs, { once: true });
                    status.append(retry);
                })
                .finally(() => { loading = null; });
        }

        function update() {
            const isInvoice = type() === 'F';
            for (const option of form.querySelectorAll('.wc-block-components-radio-control__option')) {
                option.classList.toggle('wc-block-components-radio-control__option--checked-option-highlighted',
                    option.querySelector('input').checked);
            }
            invoice.hidden = !isInvoice;
            panel.hidden = !signedIn;
            for (const field of fields) field.disabled = !isInvoice || !signedIn || (field.tagName === 'SELECT' && !catalogs);
            commune.disabled = commune.disabled || !region.value;
            if (isInvoice && !signedIn) status.textContent = 'Inicia sesión con tu cuenta para pedir factura.';
            if (isInvoice && signedIn) {
                loadCatalogs();
                if (catalogs && $.fn.selectWoo && !$(activity).data('select2')) {
                    $(activity).selectWoo({ width: '100%', placeholder: 'Busca un giro por nombre', dropdownParent: $(invoice) });
                    if (activity.classList.contains('wc-blocks-components-select__select')) {
                        $(activity).next('.select2').find('.select2-selection').addClass('wc-blocks-components-select__select');
                    }
                }
            }
            if (!isInvoice && $(activity).data('select2')) $(activity).selectWoo('close');
            publishValues();
        }

        $(form).on('change.uvuDocument', event => {
            if (event.target.name === 'uvu_document[type]') update();
            else {
                if (event.target === region && catalogs) updateCommunes('');
                publishValues();
            }
        });
        $(form).on('input.uvuDocument', 'input[type="text"]', publishValues);
        update();
        return () => {
            disposed = true;
            $(form).off('.uvuDocument');
            if ($(activity).data('select2')) $(activity).selectWoo('destroy');
        };
    }

    window.uvuSetupCheckoutDocument = setup;
    $(() => {
        document.querySelectorAll('[data-uvu-document]').forEach(form => {
            if (!form.closest('.wp-block-uvu-softland-checkout-document')) setup(form);
        });
    });
})();
