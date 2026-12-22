(() => {
    const { createElement, useEffect, useRef } = window.wp.element;
    const { registerCheckoutBlock } = window.wc.blocksCheckout;

    function CheckoutDocument({ checkoutExtensionData }) {
        const root = useRef();
        const extension = useRef(checkoutExtensionData);
        extension.current = checkoutExtensionData;
        useEffect(() => {
            const form = root.current.querySelector('[data-uvu-document]');
            return window.uvuSetupCheckoutDocument(form, values => {
                for (const [key, value] of Object.entries(values)) {
                    extension.current.setExtensionData('uvu-document', key, value);
                }
            });
        }, []);
        return createElement('div', {
            ref: root,
            className: 'wp-block-uvu-softland-checkout-document',
            dangerouslySetInnerHTML: { __html: window.uvuCheckoutDocumentForm }
        });
    }

    registerCheckoutBlock({
        metadata: { name: 'uvu-softland/checkout-document', parent: ['woocommerce/checkout-fields-block'] },
        component: CheckoutDocument
    });
})();
