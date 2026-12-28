<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/class-uvu-products-view.php';

final class UVU_Products_Admin {
    public const PAGE = 'uvu-softland-products';
    private const CAPABILITY = 'manage_woocommerce';

    public static function register(): void {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'menu_style']);
        add_action('admin_post_uvu_products_connect', [self::class, 'save_connection']);
        add_action('admin_post_uvu_products_catalog', [self::class, 'save_catalog']);
        add_action('admin_post_uvu_products_fields', [self::class, 'save_fields']);
        add_action('admin_post_uvu_products_start_sync', [self::class, 'start_sync']);
    }

    public static function menu(): void {
        $icon = add_query_arg('ver', UVU_SOFTLAND_VERSION, plugin_dir_url(dirname(__DIR__) . '/uvu-softland-products.php') . 'assets/uvu-menu.png');
        add_menu_page('Integración', 'Integración', self::CAPABILITY, self::PAGE, [self::class, 'page'], $icon);
        add_submenu_page(self::PAGE, 'Productos Softland', 'Productos Softland',
            self::CAPABILITY, self::PAGE, [self::class, 'page']);
    }

    public static function menu_style(): void {
        if (!current_user_can(self::CAPABILITY)) return;
        $base = plugin_dir_url(dirname(__DIR__) . '/uvu-softland-products.php');
        wp_enqueue_style('uvu-softland-menu', $base . 'assets/menu.css', [], UVU_SOFTLAND_VERSION);
        $page = self::input($_GET, 'page');
        if (in_array($page, [self::PAGE, UVU_Customers_Admin::PAGE, UVU_Sales::PAGE], true)) {
            wp_enqueue_style('uvu-softland-admin', $base . 'assets/admin.css', [], UVU_SOFTLAND_VERSION);
        }
        if ($page === self::PAGE && in_array(self::input($_GET, 'tab'), ['', 'catalog'], true)) {
            wp_enqueue_script('uvu-softland-warehouses', $base . 'assets/warehouses.js', [], UVU_SOFTLAND_VERSION, true);
        }
    }

    public static function url(string $tab, array $parameters = []): string {
        return add_query_arg(array_merge(['page' => self::PAGE, 'tab' => $tab], $parameters), admin_url('admin.php'));
    }

    public static function page(): void {
        self::require_capability(self::CAPABILITY);
        $tab = self::input($_GET, 'tab');
        $tabs = ['catalog' => 'Configuración', 'sync' => 'Sincronización', 'history' => 'Historial'];
        if (current_user_can('manage_options')) {
            $tabs['connection'] = 'Conexión';
        }
        $connection = UVU_Products_Api::connection();
        if (!isset($tabs[$tab])) {
            $tab = empty($connection['key']) && isset($tabs['connection']) ? 'connection' : 'catalog';
        }
        echo '<div class="wrap uvu-admin"><h1>Productos Softland</h1><nav class="nav-tab-wrapper" aria-label="Productos Softland">';
        foreach ($tabs as $key => $label) {
            $class = $tab === $key ? 'nav-tab nav-tab-active' : 'nav-tab';
            $current = $tab === $key ? ' aria-current="page"' : '';
            echo '<a class="' . esc_attr($class) . '" href="' . esc_url(self::url($key)) . '"' . $current . '>'
                . esc_html($label) . '</a>';
        }
        echo '</nav>';

        $notice_key = self::notice_key();
        $notice = get_transient($notice_key);
        if (is_array($notice) && isset($notice['error'], $notice['message'])) {
            delete_transient($notice_key);
            UVU_Products_View::notice((string) $notice['message'], (bool) $notice['error']);
        }
        if ($tab === 'connection') {
            UVU_Products_View::connection($connection);
        } elseif (empty($connection['key'])) {
            UVU_Products_View::notice('Un administrador de WordPress debe configurar la conexión con UVU.', true);
        } elseif ($tab === 'catalog') {
            $settings = UVU_Products_Api::catalog_settings();
            $warehouses = !is_wp_error($settings) ? UVU_Products_Api::warehouses() : null;
            UVU_Products_View::catalog($settings, UVU_Products_Api::update_fields(), UVU_Products_Api::price_lists(), $warehouses);
        } elseif ($tab === 'sync') {
            UVU_Products_View::sync();
        } else {
            $id = self::input($_GET, 'sync_id');
            $offset = min(100000, absint(self::input($_GET, 'offset')));
            UVU_Products_View::history(UVU_Products_Api::history($offset, $id), $offset, $id);
        }
        echo '</div>';
    }

    public static function start_sync(): void {
        self::require_capability(self::CAPABILITY);
        check_admin_referer('uvu_products_start_sync');
        $result = UVU_Products_Api::start_sync(self::input($_POST, 'mode'));
        if (is_wp_error($result)) {
            self::finish($result, 'sync', '');
        }
        self::finish($result, 'history', 'Sincronización iniciada. Puedes consultar su avance en esta pantalla.', ['sync_id' => $result]);
    }

    public static function save_connection(): void {
        self::require_capability(self::CAPABILITY);
        self::require_capability('manage_options');
        check_admin_referer('uvu_products_connect');
        $result = UVU_Products_Api::connect(self::input($_POST, 'api_url'), self::input($_POST, 'api_key'));
        self::finish($result, 'connection', 'Conexión comprobada y guardada.');
    }

    public static function save_catalog(): void {
        self::require_capability(self::CAPABILITY);
        check_admin_referer('uvu_products_catalog');
        $source = self::input($_POST, 'regular_price_source');
        $tracking = self::input($_POST, 'manage_stock');
        $connection_id = self::input($_POST, 'connection_id');
        if (!in_array($source, ['', 'PRECIO_VTA', 'PRECIO_BOL'], true) || !in_array($tracking, ['', '1', '0'], true)
            || !wp_is_uuid($connection_id)) {
            self::finish(new WP_Error('uvu_catalog', 'Revisa la conexión o los valores ingresados.'), 'catalog', '');
        }
        $patch = [
            'regular_price_source' => $source === '' ? null : $source,
            'manage_stock' => $tracking === '' ? null : $tracking === '1',
            'deduct_committed_stock' => self::input($_POST, 'deduct_committed_stock') === '1',
            'sync_softland_categories' => self::input($_POST, 'sync_softland_categories') === '1',
        ];
        if (self::input($_POST, 'warehouse_selection') === '1') {
            $codes = wp_unslash($_POST['warehouses'] ?? []);
            if (!is_array($codes) || count($codes) > 20) {
                self::finish(new WP_Error('uvu_warehouse', 'Selecciona hasta 20 bodegas de Softland.'), 'catalog', '');
            }
            foreach ($codes as $code) {
                if (!is_string($code) || !preg_match('/\A[A-Za-z0-9_-]{1,24}\z/', $code)) {
                    self::finish(new WP_Error('uvu_warehouse', 'Revisa los códigos de las bodegas seleccionadas.'), 'catalog', '');
                }
            }
            if (count(array_unique(array_map('strtoupper', $codes))) !== count($codes) || ($tracking === '1' && !$codes)) {
                self::finish(new WP_Error('uvu_warehouse', 'Selecciona bodegas distintas y al menos una si activas el seguimiento de stock.'), 'catalog', '');
            }
            $patch['warehouses'] = array_values($codes);
            $patch['expected_connection_id'] = $connection_id;
        }
        self::finish(UVU_Products_Api::catalog_settings($patch), 'catalog', 'Origen e inventario guardados.');
    }

    public static function save_fields(): void {
        self::require_capability(self::CAPABILITY);
        check_admin_referer('uvu_products_fields');
        $policy = self::input($_POST, 'web_disabled_action');
        $price_decimals = self::input($_POST, 'price_decimals');
        $stock_decimals = self::input($_POST, 'stock_decimals');
        $dimension_unit = self::input($_POST, 'softland_dimension_unit');
        if (!in_array($policy, ['KEEP', 'DRAFT'], true)
            || !in_array($dimension_unit, ['', 'm', 'cm', 'mm', 'in', 'yd'], true)
            || ($price_decimals !== '' && !preg_match('/\A[0-8]\z/', $price_decimals))
            || !preg_match('/\A[0-6]\z/', $stock_decimals)) {
            self::finish(new WP_Error('uvu_fields', 'Revisa la regla de publicación y la cantidad de decimales.'), 'catalog', '');
        }

        $fields = [
            'web_disabled_action' => $policy,
            'price_decimals' => $price_decimals === '' ? null : (int) $price_decimals,
            'stock_decimals' => (int) $stock_decimals,
            'softland_dimension_unit' => $dimension_unit === '' ? null : $dimension_unit,
        ];
        foreach (UVU_Products_View::UPDATE_FIELDS as $key => $label) {
            $fields[$key] = self::input($_POST, $key) === '1';
        }
        foreach (['regular_price_list_code', 'sale_price_list_code'] as $key) {
            if (!array_key_exists($key, $_POST)) continue;
            $code = self::input($_POST, $key);
            if (!is_string($_POST[$key]) || ($code !== '' && !preg_match('/\A[A-Za-z0-9_-]{1,24}\z/', $code))) {
                self::finish(new WP_Error('uvu_price_list', 'Los códigos de lista deben contener letras, números, guiones o guiones bajos.'), 'catalog', '');
            }
            $fields[$key] = $code === '' ? null : $code;
        }
        self::finish(UVU_Products_Api::update_fields($fields), 'catalog', 'Reglas de productos guardadas.');
    }

    private static function input(array $request, string $key): string {
        return isset($request[$key]) && is_string($request[$key]) ? trim(wp_unslash($request[$key])) : '';
    }

    private static function require_capability(string $capability): void {
        if (!current_user_can($capability)) {
            wp_die('Acceso no autorizado.', '', ['response' => 403]);
        }
    }

    private static function notice_key(): string {
        return 'uvu_products_notice_' . get_current_user_id();
    }

    private static function finish($result, string $tab, string $message, array $parameters = []): void {
        $error = is_wp_error($result);
        set_transient(self::notice_key(), [
            'error' => $error,
            'message' => $error ? $result->get_error_message() : $message,
        ], 60);
        wp_safe_redirect(self::url($tab, $parameters));
        exit;
    }
}
