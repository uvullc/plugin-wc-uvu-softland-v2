<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-uvu-sales-history.php';

final class UVU_Sales {
    public const PAGE = 'uvu-softland-sales';
    private const ENABLED = 'uvu_softland_sales_enabled';
    private const OUTBOX = 'uvu_softland_sale_outbox_';
    private const HOOK = 'uvu_softland_notify_sale';
    private const FIELDS = [
        'document_user' => ['Usuario de Softland', 'Genera la nota y, si corresponde, también registra su aprobación.'],
        'warehouse' => ['Bodega de venta', 'Bodega que quedará registrada en la nota de venta.'],
        'salesperson' => ['Vendedor', 'Si se deja vacío, usa el vendedor del auxiliar cuando sea único.'],
        'condition' => ['Condición de venta', 'Si se deja vacía, usa la condición del auxiliar.'],
        'channel' => ['Canal de venta', 'Si se deja vacío, usa el canal del auxiliar cuando esté configurado.'],
        'cost_center' => ['Centro de costo', 'Centro de costo opcional para la nota de venta.'],
    ];

    public static function register(): void {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_post_uvu_sales_settings', [self::class, 'save']);
        add_action('admin_post_uvu_sales_retry', [self::class, 'retry']);
        add_action('admin_post_uvu_sales_recover', [self::class, 'recover_history']);
        add_action('woocommerce_payment_complete', [self::class, 'capture']);
        add_action('woocommerce_order_status_processing', [self::class, 'capture']);
        add_action('woocommerce_order_status_completed', [self::class, 'capture']);
        add_action(self::HOOK, [self::class, 'notify']);
        add_action('rest_api_init', [self::class, 'routes']);
    }

    public static function checkout_enabled(): bool {
        return (bool) get_option(self::ENABLED);
    }

    public static function capture($id): void {
        $enabled_since = (int) get_option(self::ENABLED);
        if (!$enabled_since || !function_exists('wc_get_order')) return;
        $order = wc_get_order($id);
        if (!$order instanceof WC_Order || !$order->get_customer_id() || !$order->is_paid() || !$order->get_date_paid()
            || $order->get_payment_method() === 'cod'
            || $order->get_date_paid()->getTimestamp() < $enabled_since) return;
        $id = (int) $order->get_id();
        add_option(self::OUTBOX . $id, 'pending', '', false);
        if (function_exists('as_enqueue_async_action')) as_enqueue_async_action(self::HOOK, [$id], 'uvu-softland', true);
    }

    public static function notify(int $id): void {
        if (!get_option(self::ENABLED) || !get_option(self::OUTBOX . $id)) return;
        $response = self::api('POST', '', ['order_id' => $id]);
        if (!is_wp_error($response) && !empty($response['accepted'])) delete_option(self::OUTBOX . $id);
    }

    public static function routes(): void {
        $permission = static function () { return is_ssl() && current_user_can('manage_woocommerce'); };
        register_rest_route('wc/v3', '/uvu-softland/sales-outbox', [
            ['methods' => 'GET', 'callback' => [self::class, 'outbox'], 'permission_callback' => $permission],
            ['methods' => 'POST', 'callback' => [self::class, 'acknowledge'], 'permission_callback' => $permission],
        ]);
    }

    public static function outbox(): WP_REST_Response {
        global $wpdb;
        $names = get_option(self::ENABLED) ? $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT 25",
            $wpdb->esc_like(self::OUTBOX) . '%'
        )) : [];
        $orders = array_values(array_filter(array_map(static function ($name) {
            return (int) substr($name, strlen(self::OUTBOX));
        }, $names)));
        return new WP_REST_Response(['orders' => $orders], 200, ['Cache-Control' => 'no-store']);
    }

    public static function acknowledge(WP_REST_Request $request): WP_REST_Response {
        $data = $request->get_json_params();
        if (is_array($data['confirmed'] ?? null)) {
            foreach (array_slice($data['confirmed'], 0, 25) as $id) {
                if (is_int($id) && $id > 0) delete_option(self::OUTBOX . $id);
            }
        }
        return new WP_REST_Response(['ok' => true], 200, ['Cache-Control' => 'no-store']);
    }

    public static function menu(): void {
        add_submenu_page(UVU_Products_Admin::PAGE, 'Ventas Softland', 'Ventas Softland', 'manage_woocommerce', self::PAGE, [self::class, 'page']);
    }

    public static function api(string $method, string $route, ?array $body = null) {
        $connection = UVU_Products_Api::connection();
        if (empty($connection['url']) || empty($connection['key'])) return new WP_Error('uvu_sales_api', 'Configura primero la conexión de la tienda con UVU.');
        $headers = ['X-API-Key' => $connection['key'], 'Accept' => 'application/json'];
        $args = ['method' => $method, 'timeout' => $route === '/catalogs' ? 22 : 7, 'redirection' => 0,
            'limit_response_size' => 1048576, 'headers' => $headers];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_safe_remote_request($connection['url'] . '/api/v1/plugin/sales' . $route, $args);
        if (is_wp_error($response)) return new WP_Error('uvu_sales_api', 'WordPress no pudo comunicarse con API 1.');
        $status = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($status === 403) return new WP_Error('uvu_sales_api', 'La API key necesita ORDER_REPROCESS y CUSTOMER_LOOKUP, y una conexión Softland activa.');
        if ($status === 400 && is_string($data['message'] ?? null)) return new WP_Error('uvu_sales_api', $data['message']);
        if (!in_array($status, [200,202], true) || !is_array($data)) return new WP_Error('uvu_sales_api', 'No se pudo acceder a Ventas Softland (HTTP ' . $status . ').');
        return $data;
    }

    public static function page(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Acceso no autorizado.', '', ['response' => 403]);
        $tab = self::value($_GET, 'tab') === 'settings' && current_user_can('manage_options') ? 'settings' : 'history';
        echo '<div class="wrap uvu-admin"><h1>Ventas Softland</h1><nav class="nav-tab-wrapper" aria-label="Ventas Softland">';
        $tabs = ['history' => 'Historial'];
        if (current_user_can('manage_options')) $tabs['settings'] = 'Configuración';
        foreach ($tabs as $key => $label) {
            echo '<a class="nav-tab' . ($key === $tab ? ' nav-tab-active' : '') . '" href="' . esc_url(self::url($key)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        $notice = get_transient('uvu_sales_notice_' . get_current_user_id());
        if (is_array($notice)) {
            delete_transient('uvu_sales_notice_' . get_current_user_id());
            UVU_Products_View::notice($notice['text'], $notice['error']);
        }
        if ($tab === 'settings') self::settings();
        else UVU_Sales_History::render();
        echo '</div>';
    }

    private static function settings(): void {
        $settings = self::api('GET', '/settings');
        if (is_wp_error($settings)) { UVU_Products_View::notice($settings->get_error_message(), true); return; }
        $catalogs = self::api('GET', '/catalogs');
        echo '<section class="uvu-admin-card uvu-admin-narrow"><header class="uvu-admin-card-head"><h2>Notas de venta automáticas</h2></header>';
        self::form('uvu_sales_settings');
        echo '<div class="uvu-admin-card-body uvu-admin-fields">';
        echo '<label class="uvu-admin-full"><span><input type="checkbox" name="enabled" value="1"' . checked(!empty($settings['enabled']), true, false)
            . '> Enviar pedidos pagados de clientes registrados</span></label>';
        $catalog_error = is_wp_error($catalogs);
        if ($catalog_error) {
            UVU_Products_View::notice($catalogs->get_error_message(), true);
            $catalogs = [];
        }
        foreach (self::FIELDS as $key => [$label, $help]) {
            $value = (string) ($settings[$key] ?? '');
            $options = is_array($catalogs[$key] ?? null) ? $catalogs[$key] : [];
            $unavailable = $catalog_error || isset($catalogs['unavailable'][$key]) || !isset($catalogs[$key]);
            echo '<div class="uvu-admin-field"><label for="uvu-sale-' . esc_attr($key) . '">' . esc_html($label) . '</label>';
            if ($unavailable) echo '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr($value) . '">';
            echo '<select id="uvu-sale-' . esc_attr($key) . '" name="' . esc_attr($key) . '"' . disabled($unavailable,true,false) . '>';
            echo '<option value="">' . esc_html($key === 'warehouse' ? 'Selecciona una bodega' : 'Sin configurar') . '</option>';
            $found = false;
            foreach ($options as $option) {
                $code = (string) ($option['code'] ?? '');
                if ($key === 'document_user' ? $code === '' : !preg_match('/\A[A-Za-z0-9_-]{1,24}\z/', $code)) continue;
                if ($value === $code) $found = true;
                echo '<option value="' . esc_attr($code) . '"' . selected($value,$code,false) . '>'
                    . esc_html(($option['name'] ?? $code) . ' (' . $code . ')') . '</option>';
            }
            if ($value !== '' && !$found) echo '<option selected value="' . esc_attr($value) . '">' . esc_html($value . ' (guardado)') . '</option>';
            echo '</select><p class="description">' . esc_html($unavailable ? 'No se pudo consultar este catálogo de Softland.' : $help) . '</p></div>';
        }
        echo '<label class="uvu-admin-full"><input type="checkbox" name="auto_approve" value="1"'
            . checked(!empty($settings['auto_approve']), true, false)
            . '> Aprobar automáticamente las notas de venta</label>'
            . '<p class="description uvu-admin-full">Si desmarcas esta opción, la nota quedará pendiente de aprobación en Softland.</p>';
        if (!$catalog_error && empty($catalogs['manual_approval'])) {
            UVU_Products_View::notice('La aprobación manual requiere validar el estado pendiente de esta instalación de Softland.', true);
        }
        $shipping_mode = ($settings['shipping_mode'] ?? '') === 'FREIGHT' ? 'FREIGHT' : 'PRODUCT';
        $discount_mode = $settings['discount_mode'] ?? 'LINE';
        echo '<div class="uvu-admin-field uvu-admin-full"><label for="uvu-sale-discount-mode">Registrar descuentos</label>'
            . '<select id="uvu-sale-discount-mode" name="discount_mode" aria-describedby="uvu-sale-discount-help">'
            . '<option value="LINE"' . selected($discount_mode, 'LINE', false) . '>Por línea</option>'
            . '<option value="HEADER_WHEN_MATCHES"' . selected($discount_mode, 'HEADER_WHEN_MATCHES', false) . '>Cabecera cuando cuadren los montos</option></select>'
            . '<p id="uvu-sale-discount-help" class="description">Si el descuento global no reproduce los importes de WooCommerce, se conserva por línea.</p></div>';
        echo '<div class="uvu-admin-full uvu-admin-fields uvu-sales-shipping">'
            . '<div class="uvu-admin-field uvu-admin-full"><label for="uvu-sale-shipping-mode">Registrar despacho como</label>'
            . '<select id="uvu-sale-shipping-mode" name="shipping_mode" aria-describedby="uvu-sale-shipping-help">'
            . '<option value="PRODUCT"' . selected($shipping_mode, 'PRODUCT', false) . '>Producto de Softland</option>'
            . '<option value="FREIGHT"' . selected($shipping_mode, 'FREIGHT', false) . '>Flete en la nota de venta</option></select>'
            . '<p id="uvu-sale-shipping-help" class="description">El modo Flete guarda el valor neto del despacho en la cabecera de la nota.</p></div>'
            . '<div class="uvu-admin-field uvu-admin-full uvu-sales-shipping-sku"><label for="uvu-sale-shipping">SKU de despacho</label>'
            . '<input id="uvu-sale-shipping" name="shipping_sku" maxlength="128" value="'
            . esc_attr($settings['shipping_sku'] ?? '') . '"><p class="description">Se usa al registrar el despacho como producto.</p></div></div>';
        echo '</div><footer class="uvu-admin-card-foot">';
        submit_button('Guardar configuración', 'primary', 'submit', false);
        echo '</footer></form></section>';
    }

    public static function save(): void {
        if (!current_user_can('manage_options')) wp_die('Acceso no autorizado.', '', ['response' => 403]);
        check_admin_referer('uvu_sales_settings');
        $data = ['enabled' => self::value($_POST, 'enabled') === '1', 'shipping_sku' => self::value($_POST, 'shipping_sku'),
            'shipping_mode' => self::value($_POST, 'shipping_mode'), 'discount_mode' => self::value($_POST, 'discount_mode') ?: 'LINE'];
        $data['auto_approve'] = self::value($_POST, 'auto_approve') === '1';
        foreach (array_keys(self::FIELDS) as $key) $data[$key] = self::value($_POST, $key);
        $response = self::api('PATCH', '/settings', $data);
        if (!is_wp_error($response)) {
            $enabled_since = (int) get_option(self::ENABLED);
            update_option(self::ENABLED, $data['enabled'] ? ($enabled_since ?: time()) : 0, false);
        }
        self::finish($response, 'settings', 'Configuración de notas de venta guardada.');
    }

    public static function retry(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Acceso no autorizado.', '', ['response' => 403]);
        check_admin_referer('uvu_sales_retry');
        $response = self::api('POST', '/retry', ['order_id' => absint(self::value($_POST, 'order_id'))]);
        if (!is_wp_error($response) && empty($response['accepted'])) $response = new WP_Error('uvu_sales_retry', 'El pedido ya cambió de estado o de conexión.');
        self::finish($response, 'history', 'Pedido encolado para reintentar.');
    }

    public static function recover_history(): void {
        if (!current_user_can('manage_woocommerce')) wp_die('Acceso no autorizado.', '', ['response' => 403]);
        $id = absint(self::value($_POST, 'order_id'));
        check_admin_referer('uvu_sales_recover_' . $id);
        $order = wc_get_order($id);
        $response = self::checkout_enabled() && UVU_Sales_History::eligible($order)
            ? self::api('POST', '/recover', ['order_id' => $id])
            : new WP_Error('uvu_sales_recover', 'El pedido debe estar pagado y corresponder a un cliente registrado.');
        if (!is_wp_error($response) && empty($response['accepted'])) {
            $response = new WP_Error('uvu_sales_recover', 'El pedido ya está en el historial o el envío de ventas está desactivado.');
        }
        self::finish($response, 'history', 'Pedido encolado para enviar a Softland.');
    }

    public static function form(string $action, ?string $nonce = null): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr($action) . '">';
        wp_nonce_field($nonce ?? $action);
    }

    private static function value(array $source, string $key): string {
        return isset($source[$key]) && is_string($source[$key]) ? trim(wp_unslash($source[$key])) : '';
    }

    public static function url(string $tab, array $params = []): string {
        return add_query_arg(['page' => self::PAGE, 'tab' => $tab] + $params, admin_url('admin.php'));
    }

    private static function finish($result, string $tab, string $message): void {
        $error = is_wp_error($result);
        set_transient('uvu_sales_notice_' . get_current_user_id(), ['error'=>$error,'text'=>$error ? $result->get_error_message() : $message], MINUTE_IN_SECONDS);
        $return = $tab === 'history' ? wp_get_referer() : false;
        wp_safe_redirect($return ?: self::url($tab));
        exit;
    }
}
