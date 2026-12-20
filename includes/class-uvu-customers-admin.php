<?php

defined('ABSPATH') || exit;

final class UVU_Customers_Admin {
    private const PAGE = 'uvu-softland-customers';
    private const CAPABILITY = 'manage_woocommerce';
    private const COMMERCIAL = ['condition' => 'Condición de venta', 'category' => 'Categoría', 'channel' => 'Canal',
        'salesperson' => 'Vendedor', 'price_list' => 'Lista de precios', 'zone' => 'Zona', 'payment' => 'Condición de pago'];

    public static function menu(): void {
        $hook = add_submenu_page('woocommerce', 'Clientes Softland', 'Clientes Softland',
            self::CAPABILITY, self::PAGE, [self::class, 'page']);
        if ($hook) add_action('load-' . $hook, function () { add_action('admin_enqueue_scripts', [UVU_Customers::class, 'enqueue']); });
    }

    private static function url(array $params = []): string {
        return add_query_arg(['page' => self::PAGE] + $params, admin_url('admin.php'));
    }

    private static function require_access(): void {
        if (!current_user_can(self::CAPABILITY)) wp_die('Acceso no autorizado.', '', ['response' => 403]);
    }

    private static function customer(int $id): WP_User {
        $user = get_userdata($id);
        if (!$user || (is_multisite() && !is_user_member_of_blog($id, get_current_blog_id()))
            || (!in_array('customer', $user->roles, true) && !metadata_exists('user', $id, '_uvu_customer_profile')
            && !metadata_exists('user', $id, 'billing_email'))) {
            wp_die('Cuenta de cliente no encontrada.', '', ['response' => 404]);
        }
        return $user;
    }

    public static function page(): void {
        self::require_access();
        echo '<div class="wrap"><h1>Clientes Softland</h1>';
        $notice = get_transient('uvu_customer_admin_' . get_current_user_id());
        if (is_array($notice)) {
            delete_transient('uvu_customer_admin_' . get_current_user_id());
            UVU_Products_View::notice($notice['message'], $notice['error']);
        }
        echo '<p><a href="' . esc_url(self::url()) . '">Cuentas</a>';
        if (current_user_can('manage_options')) echo ' · <a href="' . esc_url(self::url(['tab' => 'settings'])) . '">Configuración</a>';
        echo '</p>';
        $customer_id = absint(UVU_Customers::text($_GET, 'customer_id'));
        if (UVU_Customers::text($_GET, 'tab') === 'settings' && current_user_can('manage_options')) self::settings();
        elseif ($customer_id) self::details(self::customer($customer_id));
        else self::listing();
        echo '</div>';
    }

    private static function listing(): void {
        global $wpdb;
        $search = UVU_Customers::text($_GET, 's');
        $auxiliary = UVU_Customers::text($_GET, 'auxiliary');
        $filter = UVU_Customers::text($_GET, 'state');
        $filters = ['' => 'Todos los estados', 'ACTIVE' => 'Vinculado', 'REVIEW_REQUIRED' => 'Contacto pendiente',
            'UNLINKED' => 'Sin vínculo', 'REVIEW' => 'Requiere revisión'];
        if (!isset($filters[$filter])) $filter = '';
        $page = max(1, absint(UVU_Customers::text($_GET, 'paged')));
        $query = ['orderby' => 'registered', 'order' => 'DESC', 'number' => 25, 'paged' => $page,
            'meta_query' => ['relation' => 'AND', ['relation' => 'OR',
                ['key' => $wpdb->get_blog_prefix() . 'capabilities', 'value' => '"customer"', 'compare' => 'LIKE'],
                ['key' => '_uvu_customer_profile', 'compare' => 'EXISTS'], ['key' => 'billing_email', 'compare' => 'EXISTS']]]];
        if (is_multisite()) $query['meta_query'][] = ['key' => $wpdb->get_blog_prefix() . 'capabilities', 'compare' => 'EXISTS'];
        $rut = UVU_Customers::format_rut($search);
        if ($rut) {
            $query['meta_query'][] = ['relation' => 'OR', ['key' => '_uvu_customer_rut', 'value' => $rut],
                ['key' => 'billing_rut', 'value' => [$rut, str_replace('.', '', $rut), str_replace(['.', '-'], '', $rut)], 'compare' => 'IN']];
        } elseif ($search !== '') {
            $query['search'] = '*' . $search . '*';
            $query['search_columns'] = ['user_login', 'user_email', 'display_name'];
        }
        if ($filter !== '' || $auxiliary !== '') {
            $exclude = in_array($filter, ['UNLINKED', 'REVIEW'], true);
            $filter_ids = UVU_Customers::api('POST', 'links', [
                'status' => in_array($filter, ['ACTIVE', 'REVIEW_REQUIRED'], true) ? $filter : '',
                'auxiliary_code' => $exclude ? '' : $auxiliary,
            ]);
            if (is_wp_error($filter_ids)) {
                UVU_Products_View::notice($filter_ids->get_error_message(), true);
                $query['include'] = [0];
            } elseif ($exclude && $auxiliary !== '') {
                $query['include'] = [0];
            } else {
                $query[$exclude ? 'exclude' : 'include'] = $exclude ? (array) $filter_ids : ((array) $filter_ids ?: [0]);
            }
            if ($filter === 'REVIEW') {
                $query['meta_query'][] = ['key' => UVU_Customers::STATE, 'value' => 'REVIEW_REQUIRED'];
            }
        }
        $users = new WP_User_Query($query);
        $accounts = $users->get_results();
        $links = $accounts ? UVU_Customers::api('POST', 'links', ['ids' => array_map('intval', wp_list_pluck($accounts, 'ID'))]) : [];
        $lookup_failed = is_wp_error($links);
        if ($lookup_failed) {
            UVU_Products_View::notice($links->get_error_message(), true);
            $links = [];
        }
        $by_id = array_column((array) $links, null, 'customer_id');
        echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">'
            . '<label for="uvu-customer-search">Buscar por nombre, correo o RUT</label> '
            . '<input id="uvu-customer-search" name="s" type="search" value="' . esc_attr($search) . '"> '
            . '<label for="uvu-aux-filter">Auxiliar</label> <input id="uvu-aux-filter" name="auxiliary" maxlength="64" value="'
            . esc_attr($auxiliary) . '"> <label for="uvu-state-filter">Estado</label> <select id="uvu-state-filter" name="state">';
        foreach ($filters as $state => $label) echo '<option value="' . esc_attr($state) . '"' . selected($filter, $state, false) . '>' . esc_html($label) . '</option>';
        echo '</select> ';
        submit_button('Buscar', 'secondary', 'submit', false);
        echo '</form><table class="widefat striped"><thead><tr><th scope="col">Cuenta</th><th scope="col">Correo</th>'
            . '<th scope="col">RUT</th><th scope="col">Auxiliar</th><th scope="col">Contacto</th><th scope="col">Estado</th><th scope="col">Acción</th></tr></thead><tbody>';
        foreach ($accounts as $user) {
            $profile = UVU_Customers::profile($user);
            $link = $by_id[$user->ID] ?? [];
            $status = UVU_Customers::status((int) $user->ID);
            $state = $lookup_failed ? 'Sin verificar' : ($link ? ($link['status'] === 'ACTIVE' ? 'Vinculado' : 'Contacto pendiente') :
                (['PENDING' => 'Pendiente de sincronización', 'REVIEW_REQUIRED' => 'Requiere revisión'][$status['state'] ?? ''] ?? 'Sin vínculo'));
            echo '<tr><td>' . esc_html($user->display_name) . '</td><td>' . esc_html($profile['email']) . '</td><td>'
                . esc_html($profile['rut'] ?: '—') . '</td><td>' . esc_html($link['auxiliary_code'] ?? '—') . '</td><td>'
                . esc_html($link ? (!empty($link['contact_ref']) ? 'Vinculado' : 'Pendiente') : '—') . '</td><td>'
                . esc_html($state) . '</td><td><a href="' . esc_url(self::url(['customer_id' => $user->ID])) . '">Administrar vínculo</a></td></tr>';
        }
        if (!$accounts) echo '<tr><td colspan="7">No se encontraron cuentas.</td></tr>';
        echo '</tbody></table><p>';
        $filter_args = ['s' => $search, 'state' => $filter, 'auxiliary' => $auxiliary];
        if ($page > 1) echo '<a class="button" href="' . esc_url(self::url($filter_args + ['paged' => $page - 1])) . '">Anterior</a> ';
        if ($page * 25 < $users->get_total()) echo '<a class="button" href="' . esc_url(self::url($filter_args + ['paged' => $page + 1])) . '">Siguiente</a>';
        echo '</p>';
    }

    private static function details(WP_User $user): void {
        $id = (int) $user->ID;
        $profile = UVU_Customers::profile($user);
        $links = UVU_Customers::api('POST', 'links', ['ids' => [$id]]);
        $status = UVU_Customers::status($id);
        $catalogs = UVU_Customers::catalogs();
        echo '<h2>' . esc_html($user->display_name) . '</h2><p>' . esc_html($user->user_email) . '</p>';
        if (!empty($status['message'])) UVU_Products_View::notice($status['message'], true);
        if (is_wp_error($links)) {
            UVU_Products_View::notice($links->get_error_message(), true);
            return;
        }
        if (is_wp_error($catalogs)) {
            UVU_Products_View::notice($catalogs->get_error_message(), true);
            $catalogs = [];
        }
        $link = $links[0] ?? [];
        if ($link) echo '<p>Auxiliar vinculado: <strong>' . esc_html($link['auxiliary_code']) . '</strong> · '
            . esc_html($link['status'] === 'ACTIVE' ? 'Contacto vinculado' : 'Contacto pendiente') . '</p>';
        self::form('uvu_customer_manage');
        echo '<input type="hidden" name="customer_id" value="' . esc_attr($id) . '">';
        echo '<input type="hidden" name="expected_id" value="' . esc_attr($link['id'] ?? '') . '">';
        UVU_Customers::fields($profile, $catalogs, false);
        submit_button('Guardar ficha del cliente', 'secondary', 'profile', false);
        echo '</form><hr><h2>Auxiliar y contacto en Softland</h2>';
        $rut = UVU_Customers::format_rut($profile['rut']);
        if (!$rut) {
            echo '<p>Guarda el RUT y los datos del contacto para administrar el vínculo.</p>';
            return;
        }
        $lookup = UVU_Customers::text($_GET, 'lookup') === '1';
        $selected = UVU_Customers::text($_GET, 'auxiliary');
        echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">'
            . '<input type="hidden" name="customer_id" value="' . esc_attr($id) . '"><input type="hidden" name="lookup" value="1">'
            . '<label for="uvu-find-aux">Código auxiliar (opcional)</label> '
            . '<input id="uvu-find-aux" name="auxiliary" maxlength="64" value="' . esc_attr($selected) . '"> ';
        submit_button('Buscar en Softland', 'secondary', 'submit', false);
        echo '</form>';
        if (!$lookup && !$link) return;
        $query = ['rut' => $rut, 'admin' => true, 'by_rut' => $lookup && $selected === ''];
        if ($selected !== '' || (!$lookup && $link)) $query['auxiliary_code'] = $selected ?: $link['auxiliary_code'];
        $found = UVU_Customers::api('POST', 'lookup', $query);
        if (is_wp_error($found)) {
            UVU_Products_View::notice($found->get_error_message(), true);
            return;
        }
        $rows = $found['candidates'] ?? [];
        if (!empty($found['truncated'])) echo '<p>Hay más coincidencias. Busca por código auxiliar para acotar los resultados.</p>';
        if (!$rows && !$selected && !$link) {
            echo '<p>Softland no devolvió un auxiliar para la búsqueda de esta tienda.</p>';
            self::link_form($id, '', '', [], true);
            return;
        }
        if (!$rows) echo '<p>No se encontró el auxiliar solicitado.</p>';
        foreach ($rows as $candidate) {
            $code = (string) $candidate['auxiliary_code'];
            echo '<h3>' . esc_html($code . ' · ' . ($candidate['name'] ?? '')) . '</h3><p>'
                . esc_html(trim(($candidate['rut'] ?? '') . ' · ' . ($candidate['region_code'] ?? '') . ' · ' . ($candidate['email'] ?? ''))) . '</p>';
            $remote = str_replace(['.', '-', ' '], '', strtoupper((string) ($candidate['rut'] ?? '')));
            if ($remote !== str_replace(['.', '-'], '', $rut) || strtoupper((string) ($candidate['active'] ?? '')) !== 'S'
                || in_array(strtoupper((string) ($candidate['blocked'] ?? '')), ['1', '-1', 'S', 'TRUE'], true)) {
                echo '<p>Este auxiliar no se puede vincular. Revisa el RUT y su estado en Softland.</p>';
                continue;
            }
            if (count($rows) > 1) {
                echo '<p><a class="button" href="' . esc_url(self::url(['customer_id' => $id, 'lookup' => '1', 'auxiliary' => $code]))
                    . '">Seleccionar y ver contactos</a></p>';
                continue;
            }
            $contact_response = UVU_Customers::api('POST', 'contacts', ['auxiliary_code' => $code]);
            if (is_wp_error($contact_response)) UVU_Products_View::notice($contact_response->get_error_message(), true);
            else self::link_form($id, $link['id'] ?? '', $code, $contact_response['contacts'] ?? [], false, $link['contact_ref'] ?? '');
        }
    }

    private static function link_form(int $id, string $expected, string $code, array $contacts, bool $create, string $current = ''): void {
        self::form('uvu_customer_manage');
        foreach (['customer_id' => $id, 'expected_id' => $expected, 'auxiliary_code' => $code] as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        if ($create) echo '<input type="hidden" name="create_auxiliary" value="1">';
        else {
            echo '<p><label for="uvu-contact-ref">Contacto</label> <select id="uvu-contact-ref" name="contact_ref">'
                . '<option value="">Resolver por correo de la cuenta</option>';
            foreach ($contacts as $contact) {
                echo '<option value="' . esc_attr($contact['contact_ref']) . '"'
                    . selected($current, $contact['contact_ref'], false) . disabled(!empty($contact['ambiguous']), true, false) . '>'
                    . esc_html($contact['name'] . ' · ' . ($contact['email'] ?? 'Sin correo')) . '</option>';
            }
            echo '</select></p>';
        }
        echo '<p><label><input type="checkbox" name="create_contact" value="1"' . ($create ? ' checked' : '') . '> Crear el contacto si falta</label></p>';
        submit_button($create ? 'Crear auxiliar y vincular' : 'Guardar vínculo', 'primary', 'link', false);
        echo '</form>';
    }

    private static function settings(): void {
        $settings = UVU_Customers::api('GET', 'settings');
        $catalogs = UVU_Customers::catalogs();
        foreach ([$settings, $catalogs] as $source) {
            if (is_wp_error($source)) { UVU_Products_View::notice($source->get_error_message(), true); return; }
        }
        echo '<h2>Configuración del registro</h2>';
        self::form('uvu_customer_settings');
        echo '<p><label>Buscar auxiliar por <select name="lookup_mode">';
        foreach (['CODE' => 'Código auxiliar (CodAux)', 'RUT' => 'RUT del auxiliar (RutAux)'] as $mode => $label) {
            echo '<option value="' . esc_attr($mode) . '"' . selected($settings['lookup_mode'] ?? 'CODE', $mode, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label></p><p><label>Formato para calcular CodAux <select name="auxiliary_code_format">';
        foreach (['BODY_DV' => '123456785', 'BODY_DASH_DV' => '12345678-5', 'PAD8_BODY_DV' => '076543216',
            'PAD8_BODY_DASH_DV' => '07654321-6', 'BODY_ONLY' => '7654321', 'PAD8_BODY_ONLY' => '07654321'] as $format => $example) {
            echo '<option value="' . esc_attr($format) . '"' . selected($settings['auxiliary_code_format'] ?? 'BODY_DASH_DV', $format, false) . '>'
                . esc_html($format . ' (' . $example . ')') . '</option>';
        }
        echo '</select></label></p><p><label>Cargo para contactos nuevos <select name="contact_role" required><option value="">Selecciona</option>';
        foreach ($catalogs['contact_roles'] as $role) {
            echo '<option value="' . esc_attr($role['code']) . '"' . selected($settings['contact_role'] ?? '', (string) $role['code'], false)
                . '>' . esc_html($role['name']) . '</option>';
        }
        echo '</select></label></p><p><label><input type="checkbox" name="enabled" value="1"'
            . checked(UVU_Customers::enabled(), true, false) . '> Habilitar los campos Softland en el registro de Mi cuenta</label></p>';
        echo '<details><summary>Ficha comercial opcional en Softland</summary><p>Ingresa los códigos de tu empresa si debe crearse una ficha CWTCVCL con el auxiliar. La condición de venta activa esta opción.</p>';
        foreach (self::COMMERCIAL as $key => $label) {
            echo '<p><label>' . esc_html($label) . ' <input type="text" maxlength="24" name="commercial_' . esc_attr($key)
                . '" value="' . esc_attr($settings['commercial'][$key] ?? '') . '"></label></p>';
        }
        echo '</details>';
        submit_button('Guardar configuración');
        echo '</form>';
    }

    public static function save_settings(): void {
        self::require_access();
        if (!current_user_can('manage_options')) wp_die('Acceso no autorizado.', '', ['response' => 403]);
        check_admin_referer('uvu_customer_settings');
        $settings = [];
        foreach (['lookup_mode', 'auxiliary_code_format', 'contact_role'] as $key) $settings[$key] = UVU_Customers::text($_POST, $key);
        if (UVU_Customers::text($_POST, 'commercial_condition') !== '') {
            foreach (self::COMMERCIAL as $key => $label) $settings['commercial'][$key] = UVU_Customers::text($_POST, 'commercial_' . $key);
        }
        $result = UVU_Customers::api('PATCH', 'settings', $settings);
        if (!is_wp_error($result)) UVU_Customers::enable(UVU_Customers::text($_POST, 'enabled') === '1');
        self::finish($result, ['tab' => 'settings'], 'Configuración guardada.');
    }

    public static function save(): void {
        self::require_access();
        check_admin_referer('uvu_customer_manage');
        $user = self::customer(absint(UVU_Customers::text($_POST, 'customer_id')));
        $redirect = ['customer_id' => $user->ID];
        if (isset($_POST['profile'])) {
            $profile = UVU_Customers::posted_profile($_POST, $user->user_email);
            $catalogs = UVU_Customers::catalogs();
            $errors = UVU_Customers::validate($profile, $catalogs, false);
            if ($errors) self::finish(new WP_Error('uvu_profile', implode(' ', $errors)), $redirect, '');
            UVU_Customers::save_profile((int) $user->ID, $profile);
            self::finish(true, $redirect, 'Ficha guardada.');
        }
        if (!isset($_POST['link'])) self::finish(new WP_Error('uvu_link', 'Acción inválida.'), $redirect, '');
        $code = UVU_Customers::text($_POST, 'auxiliary_code');
        $result = UVU_Customers::submit($user, UVU_Customers::profile($user), [
            'operator_id' => get_current_user_id(), 'auxiliary_code' => $code,
            'expected_id' => UVU_Customers::text($_POST, 'expected_id'), 'contact_ref' => UVU_Customers::text($_POST, 'contact_ref'),
            'create_auxiliary' => UVU_Customers::text($_POST, 'create_auxiliary') === '1',
            'create_contact' => UVU_Customers::text($_POST, 'create_contact') === '1',
        ]);
        self::finish($result, $redirect, is_array($result) && ($result['status'] ?? '') === 'ACTIVE'
            ? 'Auxiliar y contacto vinculados.' : 'Auxiliar vinculado. El contacto queda pendiente.');
    }

    private static function form(string $action): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="' . esc_attr($action) . '">';
        wp_nonce_field($action);
    }

    private static function finish($result, array $redirect, string $message): void {
        set_transient('uvu_customer_admin_' . get_current_user_id(), ['error' => is_wp_error($result),
            'message' => is_wp_error($result) ? $result->get_error_message() : $message], MINUTE_IN_SECONDS);
        wp_safe_redirect(self::url($redirect), 303);
        exit;
    }
}
