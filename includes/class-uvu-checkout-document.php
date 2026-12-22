<?php

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;

defined('ABSPATH') || exit;

final class UVU_Checkout_Document {
    private const NAMESPACE = 'uvu-document';
    private const BLOCK = 'uvu-softland/checkout-document';
    private const ASSET_VERSION = '0.2.23';
    private const TYPE_META = 'uvu_document_type';
    private const INVOICE_META = '_uvu_invoice_details';
    private const FIELDS = [
        'rut' => 'RUT de facturación',
        'business_name' => 'Razón social',
        'activity_code' => 'Giro',
        'address' => 'Dirección de facturación',
        'region_code' => 'Región',
        'commune_code' => 'Comuna',
    ];
    private static $classic_document;

    public static function register(): void {
        add_action('woocommerce_checkout_after_customer_details', [self::class, 'classic_fields']);
        add_action('woocommerce_after_checkout_validation', [self::class, 'validate_classic'], 10, 2);
        add_action('woocommerce_checkout_create_order', [self::class, 'save_classic']);
        add_action('woocommerce_blocks_loaded', [self::class, 'register_store_api']);
        add_action('woocommerce_blocks_checkout_block_registration', [self::class, 'register_checkout_integration']);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'save_block'], 10, 2);
        add_action('init', [self::class, 'register_block']);
        add_filter('render_block_woocommerce/checkout', [self::class, 'block_fields']);
        add_action('wp_ajax_uvu_invoice_catalogs', [self::class, 'send_catalogs']);
        add_action('woocommerce_admin_order_data_after_billing_address', [self::class, 'show_document']);
    }

    public static function register_store_api(): void {
        woocommerce_store_api_register_endpoint_data([
            'endpoint' => CheckoutSchema::IDENTIFIER,
            'namespace' => self::NAMESPACE,
            'schema_callback' => static function () {
                return array_fill_keys(array_merge(['type'], array_keys(self::FIELDS)), [
                    'type' => 'string',
                    'readonly' => false,
                    'context' => ['view', 'edit'],
                ]);
            },
            'schema_type' => ARRAY_A,
        ]);
    }

    public static function register_block(): void {
        register_block_type(self::BLOCK, [
            'api_version' => 3,
            'title' => 'Documento de compra',
            'parent' => ['woocommerce/checkout-fields-block'],
        ]);
    }

    public static function register_checkout_integration(IntegrationRegistry $registry): void {
        if (!UVU_Sales::checkout_enabled()) return;
        $registry->register(new class implements IntegrationInterface {
            public function get_name() { return 'uvu-checkout-document'; }
            public function initialize() { UVU_Checkout_Document::register_assets(); }
            public function get_script_handles() { return ['uvu-checkout-document-block']; }
            public function get_editor_script_handles() { return []; }
            public function get_script_data() { return []; }
        });
    }

    public static function classic_fields(): void {
        if (!UVU_Sales::checkout_enabled()) return;
        self::register_assets();
        self::enqueue_styles();
        wp_enqueue_script('uvu-checkout-document');
        echo self::form();
    }

    public static function block_fields(string $content): string {
        if (!UVU_Sales::checkout_enabled() || is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) return $content;
        // Insert into the rendered checkout so existing block layouts also get the field.
        $payment = '/<div\b[^>]*\bdata-block-name="woocommerce\/checkout-payment-block"[^>]*>/';
        if (!preg_match($payment, $content)) return $content;
        self::enqueue_styles();
        wp_add_inline_script('uvu-checkout-document-block', 'window.uvuCheckoutDocumentForm = '
            . wp_json_encode(self::form(true), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        $placeholder = '<div data-block-name="' . esc_attr(self::BLOCK) . '" class="wp-block-uvu-softland-checkout-document"></div>';
        return preg_replace_callback($payment, static function ($match) use ($placeholder) {
            return $placeholder . $match[0];
        }, $content, 1) ?? $content;
    }

    public static function register_assets(): void {
        $base = plugin_dir_url(__DIR__) . 'assets/';
        wp_register_script('uvu-checkout-document', $base . 'checkout-document.js', ['jquery', 'selectWoo'], self::ASSET_VERSION, true);
        wp_register_script('uvu-checkout-document-block', $base . 'checkout-document-block.js',
            ['uvu-checkout-document', 'wp-element', 'wc-blocks-checkout'], self::ASSET_VERSION, true);
    }

    private static function enqueue_styles(): void {
        wp_enqueue_style('uvu-checkout-document', plugin_dir_url(__DIR__) . 'assets/checkout-document.css',
            ['select2'], self::ASSET_VERSION);
    }

    private static function form(bool $block = false): string {
        $profile = is_user_logged_in() ? UVU_Customers::profile(wp_get_current_user()) : [];
        $step = $block ? ' wc-block-components-checkout-step' : '';
        $choices = $block ? ' wc-block-components-radio-control wc-block-components-radio-control--highlight-checked' : '';
        $option = $block ? 'wc-block-components-radio-control__option' : 'uvu-document-option';
        $selected = $block ? ' wc-block-components-radio-control__option--checked-option-highlighted' : '';
        $radio = $block ? 'wc-block-components-radio-control__input' : 'input-radio';
        $text = $block ? 'wc-block-components-radio-control__label' : '';
        ob_start();
        ?>
        <fieldset class="uvu-checkout-document<?php echo esc_attr($step); ?>" data-uvu-document aria-labelledby="uvu-document-heading"
            data-catalog-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
            data-nonce="<?php echo esc_attr(wp_create_nonce('uvu_invoice_catalogs')); ?>"
            data-signed-in="<?php echo $profile ? '1' : '0'; ?>">
            <?php if ($block) : ?>
                <div class="wc-block-components-checkout-step__heading-container">
                    <h2 class="wc-block-components-title wc-block-components-checkout-step__title" id="uvu-document-heading">Documento de compra</h2>
                </div>
            <?php else : ?>
                <legend class="uvu-document-title" id="uvu-document-heading">Documento de compra</legend>
            <?php endif; ?>
            <div class="uvu-document-choices<?php echo esc_attr($choices); ?>">
                <label class="<?php echo esc_attr($option . $selected); ?>">
                    <input class="<?php echo esc_attr($radio); ?>" type="radio" name="uvu_document[type]" value="B" checked>
                    <span class="<?php echo esc_attr($text); ?>">Boleta</span>
                </label>
                <label class="<?php echo esc_attr($option); ?>">
                    <input class="<?php echo esc_attr($radio); ?>" type="radio" name="uvu_document[type]" value="F">
                    <span class="<?php echo esc_attr($text); ?>">Factura</span>
                </label>
            </div>
            <div data-uvu-invoice hidden>
                <p data-uvu-invoice-status role="status"></p>
                <div class="uvu-invoice-fields">
                    <?php foreach (self::FIELDS as $field => $label) :
                        $value = (string) ($profile[$field] ?? '');
                        if ($field === 'rut') $value = UVU_Customers::format_rut($value) ?: $value;
                        $id = 'uvu-invoice-' . $field;
                        $name = 'uvu_document[' . $field . ']';
                        $select = in_array($field, ['activity_code', 'region_code', 'commune_code'], true);
                        ?>
                        <?php if ($select) : ?>
                            <div class="<?php echo $block ? 'wc-blocks-components-select' : 'form-row'; ?>">
                                <div class="<?php echo $block ? 'wc-blocks-components-select__container' : ''; ?>">
                                    <label class="<?php echo $block ? 'wc-blocks-components-select__label' : ''; ?>" for="<?php echo esc_attr($id); ?>">
                                        <?php echo esc_html($label); ?> <span class="required" aria-hidden="true">*</span>
                                    </label>
                                    <select class="<?php echo $block ? 'wc-blocks-components-select__select' : 'select'; ?>"
                                        id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>"
                                        data-initial="<?php echo esc_attr($value); ?>" aria-required="true" disabled>
                                        <option value="">Selecciona</option>
                                    </select>
                                    <?php if ($block) : ?>
                                        <svg class="wc-blocks-components-select__expand" aria-hidden="true" focusable="false"
                                            width="24" height="24" viewBox="0 0 24 24" fill="none">
                                            <path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="1.5"/>
                                        </svg>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php else : ?>
                            <div class="<?php echo $block ? 'wc-block-components-text-input is-active' : 'form-row uvu-invoice-text'; ?>">
                                <input type="text" class="input-text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>"
                                    value="<?php echo esc_attr($value); ?>" maxlength="<?php echo $field === 'rut' ? 12 : ($field === 'address' ? 200 : 120); ?>"
                                    aria-required="true" disabled>
                                <label for="<?php echo esc_attr($id); ?>">
                                    <?php echo esc_html($label); ?> <span class="required" aria-hidden="true">*</span>
                                </label>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </fieldset>
        <?php
        return (string) ob_get_clean();
    }

    private static function catalogs() {
        $catalogs = UVU_Customers::catalogs();
        return is_wp_error($catalogs) ? $catalogs : UVU_Customers::visible_catalogs($catalogs, UVU_Customers::hidden_locations());
    }

    public static function send_catalogs(): void {
        check_ajax_referer('uvu_invoice_catalogs');
        if (!UVU_Sales::checkout_enabled()) wp_send_json_error(null, 403);
        $catalogs = self::catalogs();
        if (is_wp_error($catalogs)) wp_send_json_error(null, 503);
        wp_send_json_success(array_intersect_key($catalogs, array_flip(['activities', 'regions', 'communes'])));
    }

    private static function document(array $input, int $customer_id): array {
        $type = $input['type'] ?? 'B';
        if ($type === 'B' || $type === '') return ['type' => 'B'];
        if ($type !== 'F') throw new InvalidArgumentException('Selecciona boleta o factura.');
        if (!$customer_id) throw new InvalidArgumentException('Inicia sesión con la cuenta asociada al RUT para pedir factura.');

        $details = ['type' => 'F'];
        foreach (self::FIELDS as $field => $label) {
            $raw = $input[$field] ?? '';
            $value = is_string($raw) ? sanitize_text_field($raw) : '';
            if ($value === '') throw new InvalidArgumentException(sprintf('Completa el campo %s para pedir factura.', $label));
            $details[$field] = $value;
        }
        $details['rut'] = UVU_Customers::format_rut($details['rut']);
        if (!$details['rut']) throw new InvalidArgumentException('Ingresa un RUT de facturación válido.');
        $user = get_user_by('id', $customer_id);
        if (!$user || UVU_Customers::format_rut(UVU_Customers::profile($user)['rut']) !== $details['rut']) {
            throw new InvalidArgumentException('El RUT de facturación debe coincidir con el RUT de tu cuenta.');
        }
        $length = static function ($value) { return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value); };
        if ($length($details['business_name']) > 120 || $length($details['address']) > 200) {
            throw new InvalidArgumentException('La razón social o la dirección de facturación supera el largo permitido.');
        }
        $catalogs = self::catalogs();
        if (is_wp_error($catalogs)) throw new InvalidArgumentException('No se pudieron consultar los catálogos de facturación. Intenta nuevamente.');
        foreach (['activity_code' => 'activities', 'region_code' => 'regions', 'commune_code' => 'communes'] as $field => $catalog) {
            $match = null;
            foreach ($catalogs[$catalog] as $item) {
                if ((string) $item['code'] === $details[$field]
                    && ($field !== 'commune_code' || (string) $item['region_code'] === $details['region_code'])) {
                    $match = $item;
                    break;
                }
            }
            if (!$match) throw new InvalidArgumentException(sprintf('Revisa la selección de %s.', self::FIELDS[$field]));
            $details['labels'][$field] = $match['name'];
        }
        return $details;
    }

    public static function validate_classic(array $data, WP_Error $errors): void {
        if (!UVU_Sales::checkout_enabled()) return;
        $input = isset($_POST['uvu_document']) ? wp_unslash($_POST['uvu_document']) : [];
        try {
            if (!is_array($input)) throw new InvalidArgumentException('Selecciona boleta o factura.');
            self::$classic_document = self::document($input, get_current_user_id());
        } catch (InvalidArgumentException $error) {
            $errors->add('uvu_document', $error->getMessage());
        }
    }

    public static function save_classic(WC_Order $order): void {
        if (is_array(self::$classic_document)) self::save($order, self::$classic_document);
    }

    public static function save_block(WC_Order $order, WP_REST_Request $request): void {
        if (!UVU_Sales::checkout_enabled() || $request->get_method() !== 'POST' || $order->is_paid()) return;
        $extensions = $request->get_param('extensions') ?? [];
        // A payment retry can omit extension data. Keep the document confirmed for that order.
        $input = $extensions[self::NAMESPACE] ?? [];
        if (($input['type'] ?? '') === '' && $order->get_meta(self::TYPE_META)) return;
        try {
            self::save($order, self::document($input, get_current_user_id()));
        } catch (InvalidArgumentException $error) {
            throw new RouteException('uvu_document', $error->getMessage(), 400);
        }
    }

    private static function save(WC_Order $order, array $document): void {
        $order->update_meta_data(self::TYPE_META, $document['type']);
        if ($document['type'] === 'F') {
            unset($document['type']);
            $order->update_meta_data(self::INVOICE_META, $document);
        } else {
            $order->delete_meta_data(self::INVOICE_META);
        }
    }

    public static function show_document(WC_Order $order): void {
        $type = $order->get_meta(self::TYPE_META);
        if ($type !== 'B' && $type !== 'F') return;
        echo '<p><strong>Documento de compra</strong><br>' . ($type === 'F' ? 'Factura' : 'Boleta') . '</p>';
        if ($type !== 'F') return;
        $details = (array) $order->get_meta(self::INVOICE_META);
        foreach (self::FIELDS as $field => $label) {
            echo '<p><strong>' . esc_html($label) . '</strong><br>'
                . esc_html($details['labels'][$field] ?? $details[$field] ?? '') . '</p>';
        }
    }
}
