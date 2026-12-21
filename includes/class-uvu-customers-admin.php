<?php

defined('ABSPATH') || exit;

final class UVU_Customers_Admin {
    public const PAGE = 'uvu-softland-customers';
    private const CAPABILITY = 'manage_woocommerce';
    private const COMMERCIAL = ['condition' => 'Condición de venta', 'category' => 'Categoría', 'channel' => 'Canal',
        'salesperson' => 'Vendedor', 'price_list' => 'Lista de precios', 'zone' => 'Zona', 'payment' => 'Condición de pago'];
    private const AUXILIARY_FIELDS = ['name' => 'Nombre o razón social', 'activity_code' => 'Giro',
        'location' => 'Región y comuna', 'address' => 'Dirección', 'phone' => 'Teléfono', 'email' => 'Correo'];
    private const COMMERCIAL_TABLES = ['condition' => 'cwtconv', 'category' => 'cwtcgau', 'channel' => 'cwtcana',
        'salesperson' => 'cwtvend', 'price_list' => 'iw_tlispre', 'zone' => 'cwtzona', 'payment' => 'CWTCVCL'];

    public static function menu(): void {
        $hook = add_submenu_page(UVU_Products_Admin::PAGE, 'Clientes Softland', 'Clientes Softland',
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
        $tabs = ['accounts' => 'Cuentas'];
        if (current_user_can('manage_options')) $tabs += ['settings' => 'Configuración', 'locations' => 'Regiones y comunas'];
        $requested = UVU_Customers::text($_GET, 'tab');
        $tab = isset($tabs[$requested]) ? $requested : 'accounts';
        $customer_id = absint(UVU_Customers::text($_GET, 'customer_id'));
        echo '<div class="wrap uvu-admin uvu-customer-admin"><h1>Clientes Softland</h1>';
        $notice = get_transient('uvu_customer_admin_' . get_current_user_id());
        if (is_array($notice)) {
            delete_transient('uvu_customer_admin_' . get_current_user_id());
            UVU_Products_View::notice($notice['message'], $notice['error']);
        }
        echo '<nav class="nav-tab-wrapper" aria-label="Clientes Softland">';
        foreach ($tabs as $key => $label) {
            $active = $tab === $key;
            echo '<a class="nav-tab' . ($active ? ' nav-tab-active' : '') . '"' . ($active ? ' aria-current="page"' : '')
                . ' href="' . esc_url(self::url(['tab' => $key])) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        if ($tab === 'settings') self::settings();
        elseif ($tab === 'locations') self::locations();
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
            'UNLINKED' => 'Sin vínculo', 'REVIEW' => 'Requiere revisión', 'QUEUED' => 'En cola o reintento'];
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
        if (in_array($filter, ['ACTIVE','REVIEW_REQUIRED','UNLINKED'], true) || $auxiliary !== '') {
            $exclude = $filter === 'UNLINKED';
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
        }
        if ($filter === 'REVIEW') $query['meta_query'][] = ['key' => UVU_Customers::STATE, 'value' => 'REVIEW_REQUIRED'];
        if ($filter === 'QUEUED') $query['meta_query'][] = ['key' => UVU_Customers::STATE, 'value' => ['PENDING','RUNNING','RETRY_PENDING'], 'compare' => 'IN'];
        $users = new WP_User_Query($query);
        $accounts = $users->get_results();
        $ids = $accounts ? array_map('intval', wp_list_pluck($accounts, 'ID')) : [];
        $links = $ids ? UVU_Customers::api('POST', 'links', ['ids' => $ids]) : [];
        self::refresh_statuses($ids);
        $lookup_failed = is_wp_error($links);
        if ($lookup_failed) {
            UVU_Products_View::notice($links->get_error_message(), true);
            $links = [];
        }
        $by_id = array_column((array) $links, null, 'customer_id');
        echo '<section class="uvu-admin-card"><header class="uvu-admin-card-head"><h2>Cuentas de WooCommerce</h2></header>'
            . '<form method="get" class="uvu-admin-card-body uvu-admin-filters"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">'
            . '<label>Nombre, correo o RUT <input name="s" type="search" value="' . esc_attr($search) . '"></label>'
            . '<label>Auxiliar <input name="auxiliary" maxlength="64" value="' . esc_attr($auxiliary) . '"></label>'
            . '<label>Estado <select name="state">';
        foreach ($filters as $state => $label) echo '<option value="' . esc_attr($state) . '"' . selected($filter, $state, false) . '>' . esc_html($label) . '</option>';
        echo '</select></label>';
        submit_button('Buscar', 'primary', 'submit', false);
        echo '</form><div class="uvu-admin-scroll"><table class="widefat uvu-admin-table"><thead><tr><th scope="col">Cuenta</th>'
            . '<th scope="col">RUT</th><th scope="col">Auxiliar</th><th scope="col">Estado</th><th scope="col">Acción</th></tr></thead><tbody>';
        foreach ($accounts as $user) {
            $profile = UVU_Customers::profile($user);
            $link = $by_id[$user->ID] ?? [];
            $status = UVU_Customers::status((int) $user->ID);
            $state = $lookup_failed ? 'Sin verificar' : self::link_state($link,$status);
            echo '<tr><th scope="row"><strong>' . esc_html($user->display_name) . '</strong><span class="uvu-admin-muted">'
                . esc_html($profile['email']) . '</span></th><td>' . esc_html($profile['rut'] ?: '—')
                . '</td><td>' . esc_html($link['auxiliary_code'] ?? '—');
            if ($link) echo '<span class="uvu-admin-muted">' . (!empty($link['contact_ref']) ? 'Contacto vinculado' : 'Contacto pendiente') . '</span>';
            echo '</td><td>';
            UVU_Products_View::badge($state, self::link_tone($state));
            echo '</td><td><a href="' . esc_url(self::url(['customer_id' => $user->ID])) . '">Administrar vínculo</a></td></tr>';
        }
        if (!$accounts) echo '<tr><td colspan="5">No se encontraron cuentas.</td></tr>';
        echo '</tbody></table></div>';
        $next = $page * 25 < $users->get_total();
        if ($page > 1 || $next) {
            $filter_args = ['s' => $search, 'state' => $filter, 'auxiliary' => $auxiliary];
            echo '<nav class="uvu-admin-card-foot uvu-admin-actions" aria-label="Páginas de cuentas">';
            if ($page > 1) echo '<a class="button" href="' . esc_url(self::url($filter_args + ['paged' => $page - 1])) . '">Anterior</a>';
            if ($next) echo '<a class="button" href="' . esc_url(self::url($filter_args + ['paged' => $page + 1])) . '">Siguiente</a>';
            echo '</nav>';
        }
        echo '</section>';
    }

    private static function link_state(array $link, array $status): string {
        if (($link['status'] ?? '') === 'ACTIVE' && !empty($link['contact_ref'])) return 'Vinculado';
        return (['PENDING' => 'Pendiente de sincronización', 'RUNNING' => 'Sincronizando', 'RETRY_PENDING' => 'Reintento programado',
            'REVIEW_REQUIRED' => 'Requiere revisión'][$status['state'] ?? ''] ?? ($link ? 'Contacto pendiente' : 'Sin vínculo'));
    }

    private static function link_tone(string $label): string {
        return [
            'Vinculado' => 'success', 'Requiere revisión' => 'warning', 'Contacto pendiente' => 'warning',
            'Reintento programado' => 'progress', 'Pendiente de sincronización' => 'progress', 'Sincronizando' => 'progress',
        ][$label] ?? 'neutral';
    }

    private static function refresh_statuses(array $ids): void {
        if (!$ids) return;
        $statuses = UVU_Customers::api('POST', 'registration-status', ['ids' => $ids], 3);
        if (!is_array($statuses)) return;
        foreach ($statuses as $status) {
            if (isset($status['customer_id'])) UVU_Customers::refresh_status((int) $status['customer_id'], $status);
        }
    }

    private static function details(WP_User $user): void {
        $id = (int) $user->ID;
        $profile = UVU_Customers::profile($user);
        $links = UVU_Customers::api('POST', 'links', ['ids' => [$id]]);
        self::refresh_statuses([$id]);
        $status = UVU_Customers::status($id);
        $link = is_wp_error($links) ? [] : ($links[0] ?? []);
        echo '<div class="uvu-customer-detail">';
        self::detail_heading($user, $link, $status, !is_wp_error($links));
        if (is_wp_error($links)) {
            self::detail_notice($links->get_error_message());
            echo '</div>';
            return;
        }
        if (!empty($status['message']) && self::link_state($link, $status) !== 'Vinculado') {
            self::detail_notice($status['message'], ($status['state'] ?? '') === 'RETRY_PENDING');
        }

        $catalogs = UVU_Customers::catalogs();
        if (is_wp_error($catalogs)) {
            self::detail_notice($catalogs->get_error_message());
            $catalogs = [];
        }
        $catalogs = UVU_Customers::visible_catalogs($catalogs, UVU_Customers::hidden_locations());
        echo '<div class="uvu-customer-detail-grid">';
        self::profile_panel($id, $profile, $catalogs, $link, $status);
        self::link_panel($id, UVU_Customers::format_rut($profile['rut']), $link);
        echo '</div></div>';
    }

    private static function detail_notice(string $message, bool $warning = false): void {
        echo '<div class="notice inline ' . ($warning ? 'notice-warning' : 'notice-error') . '"><p>'
            . esc_html($message) . '</p></div>';
    }

    private static function detail_heading(WP_User $user, array $link, array $status, bool $verified): void {
        $name = $user->display_name ?: $user->user_email;
        preg_match_all('/(?:^|\s)([\p{L}\p{N}])/u', $name, $letters);
        $initials = implode('', array_slice($letters[1] ?? [], 0, 2));
        $initials = function_exists('mb_strtoupper') ? mb_strtoupper($initials, 'UTF-8') : strtoupper($initials);
        $label = $verified ? self::link_state($link, $status) : 'Sin verificar';
        $tone = self::link_tone($label);
        $history = [];
        if (!empty($status['updated_at'])) $history[] = wp_date('d/m/Y H:i', (int) $status['updated_at']);
        $attempts = (int) ($status['attempts'] ?? 0);
        if ($attempts > 0) $history[] = $attempts === 1 ? '1 intento' : $attempts . ' intentos';

        echo '<a class="uvu-customer-back" href="' . esc_url(self::url()) . '">← Volver a cuentas</a>'
            . '<header class="uvu-customer-summary"><div class="uvu-customer-identity">'
            . '<span class="uvu-customer-initials" aria-hidden="true">' . esc_html($initials ?: 'UVU') . '</span><div>'
            . '<h2>' . esc_html($name) . '</h2><p>' . esc_html($user->user_email) . '</p></div></div>'
            . '<div class="uvu-customer-state"><span class="uvu-customer-badge is-' . esc_attr($tone) . '">'
            . ($tone === 'success' ? '<span aria-hidden="true">✓</span> ' : '') . esc_html($label) . '</span>';
        if ($history) echo '<p>' . esc_html(implode(' · ', $history)) . '</p>';
        echo '</div></header>';
    }

    private static function profile_panel(int $id, array $profile, array $catalogs, array $link, array $status): void {
        echo '<section class="uvu-customer-card" aria-labelledby="uvu-profile-heading"><div class="uvu-customer-card-head">'
            . '<h3 id="uvu-profile-heading">Ficha del cliente</h3><p>Datos de la cuenta en WooCommerce</p></div>';
        self::form('uvu_customer_manage');
        echo '<input type="hidden" name="customer_id" value="' . esc_attr($id) . '">'
            . '<input type="hidden" name="expected_id" value="' . esc_attr($link['id'] ?? '') . '">';
        UVU_Customers::fields($profile, $catalogs, false, true);
        echo '<div class="uvu-customer-import uvu-field-full" id="uvu-load-profile" data-customer="' . esc_attr($id)
            . '" data-linked-auxiliary="' . esc_attr($link['auxiliary_code'] ?? '')
            . '" data-nonce="' . esc_attr(wp_create_nonce('uvu_customer_load_profile_' . $id)) . '" hidden>'
            . '<button type="button" class="button" data-uvu-load>Cargar ficha desde Softland</button>'
            . '<div data-uvu-choices hidden><label for="uvu-import-auxiliary">Auxiliar de Softland</label>'
            . '<select id="uvu-import-auxiliary"></select><button type="button" class="button" data-uvu-select>Cargar auxiliar seleccionado</button></div>'
            . '<div data-uvu-import-email hidden><label for="uvu-softland-email">Correo en Softland</label>'
            . '<input type="email" id="uvu-softland-email" readonly></div>'
            . '<p role="status" aria-live="polite" data-uvu-import-message></p></div>';
        echo '<div class="uvu-customer-card-foot"><div class="uvu-customer-actions">';
        submit_button('Guardar ficha en WordPress', 'secondary', 'profile', false);
        if ($link) submit_button('Guardar y actualizar auxiliar en Softland', 'primary', 'update_auxiliary', false);
        if (UVU_Customers::enabled() && !in_array($status['state'] ?? '', ['PENDING', 'RUNNING', 'RETRY_PENDING'], true)
            && self::link_state($link, $status) !== 'Vinculado') {
            submit_button('Guardar y reintentar sincronización', 'secondary', 'retry_sync', false);
        }
        echo '</div>';
        if ($link) echo '<p>Solo se envían a Softland los campos habilitados en Configuración.</p>';
        else echo '<p>Guarda la ficha para poder buscar o crear el auxiliar de esta cuenta.</p>';
        echo '</div></form></section>';
    }

    public static function load_profile(): void {
        if (!current_user_can(self::CAPABILITY)) wp_send_json_error(['message' => 'Acceso no autorizado.'], 403);
        $id = absint(UVU_Customers::text($_POST, 'customer_id'));
        check_ajax_referer('uvu_customer_load_profile_' . $id, 'nonce');
        $user = self::customer($id);
        $rut = UVU_Customers::format_rut(UVU_Customers::text($_POST, 'rut'));
        if ($rut === '') wp_send_json_error(['message' => 'Ingresa un RUT válido.'], 400);

        $code = UVU_Customers::text($_POST, 'auxiliary_code');
        if (strlen($code) > 64) wp_send_json_error(['message' => 'Código auxiliar inválido.'], 400);
        $lookup = ['rut' => $rut, 'admin' => true, 'by_rut' => $code === ''];
        if ($code !== '') $lookup['auxiliary_code'] = $code;
        $found = UVU_Customers::api('POST', 'lookup', $lookup);
        if (is_wp_error($found)) wp_send_json_error(['message' => $found->get_error_message()], 503);
        $candidates = array_values(array_filter($found['candidates'] ?? [], static function (array $candidate) use ($rut, $code) {
            $candidate_rut = preg_replace('/[.\s-]/u', '', strtoupper((string) ($candidate['rut'] ?? '')));
            $candidate_code = (string) ($candidate['auxiliary_code'] ?? '');
            return $candidate_rut === str_replace(['.', '-'], '', $rut) && $candidate_code !== ''
                && ($code === '' || $candidate_code === $code);
        }));
        if (!$candidates) wp_send_json_error(['message' => 'No se encontró un auxiliar para ese RUT.'], 404);
        if (count($candidates) > 1 || !empty($found['truncated'])) {
            wp_send_json_success(['candidates' => array_map(static function (array $candidate): array {
                return ['code' => $candidate['auxiliary_code'], 'name' => $candidate['name'] ?? ''];
            }, $candidates)]);
        }

        $row = $candidates[0];
        $details = UVU_Customers::api('POST', 'contacts', ['auxiliary_code' => $row['auxiliary_code']]);
        $contacts = is_array($details) ? ($details['contacts'] ?? []) : [];
        $settings = UVU_Customers::api('GET', 'settings');
        $default_activity = is_array($settings) ? ($settings['default_activity_code'] ?? '') : '';
        $profile = self::softland_profile($row, $contacts, $user->user_email, $default_activity);
        wp_send_json_success(['rut' => $rut, 'profile' => $profile,
            'contacts_unavailable' => is_wp_error($details), 'auxiliary_code' => $row['auxiliary_code']]);
    }

    private static function softland_profile(array $row, array $contacts, string $account_email, string $default_activity): array {
        $eligible = array_values(array_filter($contacts, static function (array $contact): bool {
            return empty($contact['ambiguous']) && !empty($contact['name']);
        }));
        $contact = [];
        foreach ([$account_email, $row['email'] ?? ''] as $email) {
            if ($email === '') continue;
            $matching = array_values(array_filter($eligible, static function (array $item) use ($email): bool {
                return strcasecmp(trim((string) ($item['email'] ?? '')), trim($email)) === 0;
            }));
            if (count($matching) === 1) {
                $contact = $matching[0];
                break;
            }
        }
        if (!$contact && count($contacts) === 1 && count($eligible) === 1) $contact = $eligible[0];

        $activity = trim((string) ($row['activity_code'] ?? ''));
        $business = sanitize_text_field((string) ($row['business_name'] ?? ''));
        $name = sanitize_text_field((string) ($row['name'] ?? ''));
        $personal = ($activity === '' && $business === '') || strcasecmp($activity, 'PAR') === 0
            || ($default_activity !== '' && strcasecmp($activity, $default_activity) === 0);
        $full_name = sanitize_text_field((string) ($contact['name'] ?? ($personal ? ($name ?: $business) : '')));
        $parts = preg_split('/\s+/u', trim($full_name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $last_name = count($parts) > 1 ? array_pop($parts) : '';
        return [
            'first_name' => implode(' ', $parts), 'last_name' => $last_name,
            'business_name' => $personal ? '' : ($name ?: $business), 'activity_code' => $personal ? '' : $activity,
            'region_code' => (string) ($row['region_code'] ?? ''), 'commune_code' => (string) ($row['commune_code'] ?? ''),
            'address' => sanitize_text_field((string) ($row['address'] ?? '')),
            'phone' => sanitize_text_field((string) (($contact['phone'] ?? '') ?: ($row['phone'] ?? ''))),
            'email' => sanitize_email((string) (($contact['email'] ?? '') ?: ($row['email'] ?? ''))),
        ];
    }

    private static function link_panel(int $id, string $rut, array $link): void {
        $lookup = UVU_Customers::text($_GET, 'lookup') === '1';
        $selected = UVU_Customers::text($_GET, 'auxiliary');
        $code = $link['auxiliary_code'] ?? '';
        $current = $link['contact_ref'] ?? '';
        echo '<section class="uvu-customer-card" aria-labelledby="uvu-link-heading"><div class="uvu-customer-card-head">'
            . '<h3 id="uvu-link-heading">Vínculo en Softland</h3></div><div class="uvu-customer-card-body">';

        $found = $code && $rut ? UVU_Customers::api('POST', 'lookup', [
            'rut' => $rut, 'admin' => true, 'by_rut' => false, 'auxiliary_code' => $code,
        ]) : [];
        $candidate = is_array($found) ? ($found['candidates'][0] ?? []) : [];
        $contacts = $candidate ? UVU_Customers::api('POST', 'contacts', ['auxiliary_code' => $code]) : [];
        if ($link) self::link_summary($link, $candidate, is_array($contacts) ? ($contacts['contacts'] ?? []) : []);
        if (!$rut) {
            echo '<p class="uvu-customer-muted">Guarda el RUT y los datos del contacto para administrar el vínculo.</p>';
        } else {
            if ($link) {
                echo '<details class="uvu-customer-link-editor"' . ($lookup || !$current ? ' open' : '')
                    . '><summary class="button">Cambiar vínculo</summary>';
            }
            self::link_search($id, $selected);
            if ($lookup && ($selected === '' || $selected !== $code)) {
                $found = UVU_Customers::api('POST', 'lookup', [
                    'rut' => $rut, 'admin' => true, 'by_rut' => $selected === '', 'auxiliary_code' => $selected,
                ]);
                $contacts = null;
            }
            if ($lookup || $link) self::link_candidates($id, $rut, $selected, $link, $found, $contacts);
            if ($link) echo '</details>';
        }
        echo '</div></section>';
    }

    private static function link_summary(array $link, array $candidate, array $contacts): void {
        $code = $link['auxiliary_code'];
        $current = $link['contact_ref'] ?? '';
        $contact = [];
        foreach ($contacts as $item) {
            if ($item['contact_ref'] === $current) {
                $contact = $item;
                break;
            }
        }
        echo '<dl class="uvu-customer-relationship"><div><dt>Auxiliar</dt><dd>'
            . esc_html(!empty($candidate['name']) ? $candidate['name'] : 'Código ' . $code);
        if (!empty($candidate['name'])) echo '<span>Código ' . esc_html($code) . '</span>';
        echo '</dd></div><div><dt>Contacto</dt><dd>'
            . esc_html(!empty($contact['name']) ? $contact['name'] : ($current ? 'Vinculado' : 'Pendiente'));
        if (!empty($contact['email'])) echo '<span>' . esc_html($contact['email']) . '</span>';
        echo '</dd></div></dl>';
    }

    private static function link_search(int $id, string $selected): void {
        echo '<form method="get" class="uvu-customer-search"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '">'
            . '<input type="hidden" name="customer_id" value="' . esc_attr($id) . '"><input type="hidden" name="lookup" value="1">'
            . '<label for="uvu-auxiliary-search">Código auxiliar <span class="uvu-field-optional">opcional</span></label>'
            . '<input type="text" id="uvu-auxiliary-search" name="auxiliary" maxlength="64" value="' . esc_attr($selected) . '">';
        submit_button('Buscar en Softland', 'secondary', 'submit', false);
        echo '</form>';
    }

    private static function link_candidates(int $id, string $rut, string $selected, array $link, $found, $current_contacts): void {
        if (is_wp_error($found)) {
            self::detail_notice($found->get_error_message());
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
            $meta = array_filter([$candidate['rut'] ?? '', $candidate['region_code'] ?? '', $candidate['email'] ?? ''], 'strlen');
            echo '<div class="uvu-customer-candidate"><h4>' . esc_html($code . ' · ' . ($candidate['name'] ?? '')) . '</h4>';
            if ($meta) echo '<p class="uvu-customer-muted">' . esc_html(implode(' · ', $meta)) . '</p>';
            $remote = str_replace(['.', '-', ' '], '', strtoupper((string) ($candidate['rut'] ?? '')));
            if ($remote !== str_replace(['.', '-'], '', $rut) || strtoupper((string) ($candidate['active'] ?? '')) !== 'S'
                || in_array(strtoupper((string) ($candidate['blocked'] ?? '')), ['1', '-1', 'S', 'TRUE'], true)) {
                echo '<p>Este auxiliar no se puede vincular. Revisa el RUT y su estado en Softland.</p>';
            } elseif (count($rows) > 1) {
                echo '<p><a class="button" href="' . esc_url(self::url(['customer_id' => $id, 'lookup' => '1', 'auxiliary' => $code]))
                    . '">Seleccionar y ver contactos</a></p>';
            } else {
                $same_auxiliary = ($link['auxiliary_code'] ?? '') === $code;
                $contacts = $same_auxiliary && $current_contacts !== null ? $current_contacts
                    : UVU_Customers::api('POST', 'contacts', ['auxiliary_code' => $code]);
                if (is_wp_error($contacts)) self::detail_notice($contacts->get_error_message());
                else self::link_form($id, $link['id'] ?? '', $code, $contacts['contacts'] ?? [], false,
                    $same_auxiliary ? ($link['contact_ref'] ?? '') : '');
            }
            echo '</div>';
        }
    }
    private static function link_form(int $id, string $expected, string $code, array $contacts, bool $create, string $current = ''): void {
        self::form('uvu_customer_manage');
        foreach (['customer_id' => $id, 'expected_id' => $expected, 'auxiliary_code' => $code] as $name => $value) {
            echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }
        if ($create) echo '<input type="hidden" name="create_auxiliary" value="1">';
        else {
            echo '<p class="uvu-customer-contact-field"><label for="uvu-contact-ref">Contacto</label> <select id="uvu-contact-ref" name="contact_ref">'
                . '<option value="">Resolver por nombre y correo de la cuenta</option>';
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
        $commercial = UVU_Customers::api('GET', 'commercial-catalogs');
        self::form('uvu_customer_settings');
        echo '<div class="uvu-admin-grid uvu-admin-wide-left"><div class="uvu-admin-stack"><section class="uvu-admin-card">'
            . '<header class="uvu-admin-card-head"><h2>Configuración del registro</h2></header><div class="uvu-admin-card-body uvu-admin-fields">';
        self::setting_select('lookup_mode', 'Buscar auxiliar por', [
            'CODE' => 'Código auxiliar', 'RUT' => 'RUT del auxiliar',
        ], $settings['lookup_mode'] ?? 'CODE');
        self::setting_select('auxiliary_code_format', 'Formato de código auxiliar', [
            'BODY_ONLY' => '654321 / 12345678',
            'LOW_ZERO_BODY_ONLY' => '0654321 / 12345678',
            'ZERO_BODY_ONLY' => '0654321 / 012345678',
            'BODY_DV' => '6543219 / 123456785',
            'BODY_DASH_DV' => '654321-9 / 12345678-5',
            'LOW_ZERO_BODY_DV' => '06543219 / 123456785',
            'LOW_ZERO_BODY_DASH_DV' => '0654321-9 / 12345678-5',
            'ZERO_BODY_DV' => '06543219 / 0123456785',
            'ZERO_BODY_DASH_DV' => '0654321-9 / 012345678-5',
            'PAD8_BODY_ONLY' => '00654321 / 12345678',
            'PAD8_BODY_DV' => '006543219 / 123456785',
            'PAD8_BODY_DASH_DV' => '00654321-9 / 12345678-5',
        ], $settings['auxiliary_code_format'] ?? 'BODY_DASH_DV', 'Ejemplos para 654.321-9 y 12.345.678-5. Las últimas tres opciones completan el cuerpo hasta ocho dígitos.');
        self::setting_select('contact_role', 'Cargo para contactos nuevos', ['' => 'Selecciona'] + self::options($catalogs['contact_roles']),
            $settings['contact_role'] ?? '', '', true);
        $default_activity = $settings['default_activity_code'] ?? '';
        $activities = ['' => 'Selecciona un giro'] + self::options($catalogs['activities']);
        if ($default_activity !== '' && !isset($activities[$default_activity])) $activities[$default_activity] = $default_activity . ' (guardado)';
        self::setting_select('default_activity_code', 'Giro por defecto para personas', $activities, $default_activity,
            'Se usa al crear auxiliares sin razón social ni giro. Las empresas deben indicar su propio giro.');
        echo '<div class="uvu-admin-field uvu-admin-full"><label for="max_registration_retries">Reintentos automáticos</label>'
            . '<input type="number" id="max_registration_retries" name="max_registration_retries" min="0" max="10" step="1" required'
            . ' aria-describedby="uvu-retries-help" value="' . esc_attr($settings['max_registration_retries'] ?? 3) . '">'
            . '<p id="uvu-retries-help" class="description">Se cuentan después del primer intento. Con 0, el primer fallo queda en Requiere revisión.</p></div>';
        echo '<div class="uvu-admin-full uvu-admin-checks uvu-admin-single"><label><input type="checkbox" name="enabled" value="1"'
            . checked(UVU_Customers::enabled(), true, false) . '> Habilitar el formulario y sincronizar las nuevas cuentas de cliente</label></div></div></section>';

        echo '<section class="uvu-admin-card"><header class="uvu-admin-card-head"><h2>Actualizar auxiliares existentes</h2>'
            . '<p>Los campos vacíos conservan su valor en Softland.</p></header><div class="uvu-admin-card-body uvu-admin-stack">';
        self::update_options('auxiliary_updates', 'Ficha del auxiliar', self::AUXILIARY_FIELDS, $settings['auxiliary_updates'] ?? []);
        self::update_options('commercial_updates', 'Condiciones de venta', self::COMMERCIAL, $settings['commercial_updates'] ?? []);
        echo '</div></section></div>';

        echo '<section class="uvu-admin-card"><header class="uvu-admin-card-head"><h2>Ficha comercial opcional</h2>'
            . '<p>Selecciona una condición de venta para crear la ficha comercial junto con el auxiliar.</p></header>'
            . '<div class="uvu-admin-card-body uvu-admin-fields">';
        if (is_wp_error($commercial)) {
            echo '<div class="uvu-admin-field uvu-admin-full"><p>' . esc_html($commercial->get_error_message())
                . '</p><p class="description">Puedes guardar el resto de la configuración.</p></div>';
        } else {
            echo '<input type="hidden" name="commercial_present" value="1">';
            foreach (self::COMMERCIAL as $key => $label) {
                $saved = $settings['commercial'][$key] ?? '';
                if (!isset($commercial[$key]) || !is_array($commercial[$key])) {
                    $table = 'softland.' . self::COMMERCIAL_TABLES[$key];
                    $reason = $commercial['unavailable'][$key] ?? 'UNAVAILABLE';
                    $message = $reason === 'PERMISSION_DENIED' ? 'Falta permiso de lectura en ' . $table . '.'
                        : ($reason === 'SCHEMA_MISMATCH' ? 'Falta una tabla o columna esperada en ' . $table . '.'
                            : 'No se pudo consultar ' . $table . '.');
                    echo '<div class="uvu-admin-field"><strong>' . esc_html($label) . '</strong><p>' . esc_html($message) . '</p>';
                    if ($saved !== '') echo '<p class="description">Código guardado: ' . esc_html($saved) . '</p>';
                    echo '</div>';
                    continue;
                }
                $options = ['' => $key === 'condition' ? 'No crear ficha comercial' : 'Sin seleccionar'] + self::options($commercial[$key]);
                if ($saved !== '' && !isset($options[$saved])) $options[$saved] = $saved . ' (guardado)';
                self::setting_select('commercial_' . $key, $label, $options, $saved,
                    count($options) === 1 ? 'La tabla de Softland no devolvió opciones.' : '');
            }
        }
        echo '</div></section></div><div class="uvu-admin-actions uvu-admin-after-grid">';
        submit_button('Guardar configuración', 'primary', 'submit', false);
        echo '</div></form>';
    }

    private static function options(array $items): array {
        $options = [];
        foreach ($items as $item) {
            $code = (string) ($item['code'] ?? '');
            if ($code !== '') $options[$code] = $item['name'] ?: $code;
        }
        return $options;
    }

    private static function update_options(string $name, string $label, array $options, array $selected): void {
        echo '<fieldset class="uvu-admin-checks"><legend>' . esc_html($label) . '</legend>';
        foreach ($options as $key => $option) {
            echo '<label><input type="checkbox" name="' . esc_attr($name) . '[]" value="' . esc_attr($key)
                . '"' . checked(in_array($key, $selected, true), true, false) . '> ' . esc_html($option) . '</label>';
        }
        echo '</fieldset>';
    }

    private static function setting_select(string $key, string $label, array $options, string $value, string $help = '', bool $required = false): void {
        $id = 'uvu-setting-' . $key;
        $full = in_array($key, ['default_activity_code', 'commercial_condition'], true) ? ' uvu-admin-full' : '';
        echo '<div class="uvu-admin-field' . $full . '"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>'
            . '<select name="' . esc_attr($key) . '" id="' . esc_attr($id) . '"' . ($required ? ' required' : '')
            . ($help !== '' ? ' aria-describedby="' . esc_attr($id . '-help') . '"' : '') . '>';
        foreach ($options as $code => $name) {
            echo '<option value="' . esc_attr($code) . '"' . selected($value, (string) $code, false) . '>' . esc_html($name) . '</option>';
        }
        echo '</select>';
        if ($help !== '') echo '<p id="' . esc_attr($id . '-help') . '" class="description">' . esc_html($help) . '</p>';
        echo '</div>';
    }

    private static function locations(): void {
        $catalogs = UVU_Customers::catalogs();
        if (is_wp_error($catalogs)) {
            UVU_Products_View::notice($catalogs->get_error_message(), true);
            return;
        }
        $hidden = UVU_Customers::hidden_locations();
        $communes = [];
        foreach ($catalogs['communes'] as $commune) $communes[(string) $commune['region_code']][] = $commune;
        $requested = UVU_Customers::text($_GET, 'region');
        if ($requested !== '') {
            foreach ($catalogs['regions'] as $region) {
                if ((string) $region['code'] === $requested) {
                    self::edit_region($region, $communes[$requested] ?? [], $hidden);
                    return;
                }
            }
            UVU_Products_View::notice('La región ya no está disponible en el catálogo de Softland.', true);
        }

        echo '<section class="uvu-admin-card"><header class="uvu-admin-card-head"><h2>Regiones del registro</h2>'
            . '<p>Edita una región para elegir las comunas que se muestran en el formulario.</p></header>'
            . '<div class="uvu-admin-scroll"><table class="widefat striped uvu-location-table uvu-admin-table">'
            . '<thead><tr><th scope="col">Código</th><th scope="col">Región</th><th scope="col">Estado</th>'
            . '<th scope="col">Comunas visibles</th><th scope="col">Acción</th></tr></thead><tbody>';
        foreach ($catalogs['regions'] as $region) {
            $code = (string) $region['code'];
            $items = $communes[$code] ?? [];
            $disabled = in_array($code, $hidden['regions'], true);
            $visible = $disabled ? 0 : count(array_filter($items, static function ($item) use ($hidden) {
                return !in_array(UVU_Customers::commune_key($item), $hidden['communes'], true);
            }));
            $state = $disabled ? 'Desactivada' : ($visible > 0 ? 'Activa' : 'Sin comunas visibles');
            echo '<tr><td>' . esc_html($code) . '</td><th scope="row">' . esc_html($region['name']) . '</th><td>';
            UVU_Products_View::badge($state, $disabled ? 'neutral' : ($visible > 0 ? 'success' : 'warning'));
            echo '</td><td>' . esc_html($visible . ' de ' . count($items))
                . '</td><td><a href="' . esc_url(self::url(['tab' => 'locations', 'region' => $code]))
                . '" aria-label="' . esc_attr('Editar ' . $region['name'] . ', código ' . $code) . '">Editar región</a></td></tr>';
        }
        if (!$catalogs['regions']) echo '<tr><td colspan="5">Softland no devolvió regiones.</td></tr>';
        echo '</tbody></table></div></section>';
    }

    private static function edit_region(array $region, array $communes, array $hidden): void {
        $code = (string) $region['code'];
        $disabled = in_array($code, $hidden['regions'], true);
        echo '<a class="uvu-admin-back" href="' . esc_url(self::url(['tab' => 'locations'])) . '">← Volver a regiones</a>';
        self::form('uvu_customer_locations');
        echo '<input type="hidden" name="region" value="' . esc_attr($code) . '">';
        echo '<header class="uvu-admin-hero"><div><h2>' . esc_html($region['name']) . '</h2><p>Código ' . esc_html($code)
            . '</p><p>Si desactivas la región, sus comunas quedan ocultas. Al reactivarla, se recuperan las comunas seleccionadas.</p></div>'
            . '<div class="uvu-admin-checks uvu-admin-single"><label><input type="checkbox" name="region_enabled" value="1"'
            . checked(!$disabled, true, false) . '> Habilitar región en el registro</label></div></header>';
        echo '<section class="uvu-admin-card"><header class="uvu-admin-card-head"><h2>Comunas</h2></header>'
            . '<div class="uvu-admin-scroll"><table class="widefat striped uvu-location-table uvu-admin-table">'
            . '<thead><tr><th scope="col">Código</th><th scope="col">Comuna</th><th scope="col">Habilitada dentro de la región</th></tr></thead><tbody>';
        foreach ($communes as $commune) {
            $key = UVU_Customers::commune_key($commune);
            echo '<tr><td>' . esc_html($commune['code']) . '</td><th scope="row">' . esc_html($commune['name'])
                . '</th><td><label><input type="checkbox" name="enabled_communes[]" value="' . esc_attr($key)
                . '"' . checked(!in_array($key, $hidden['communes'], true), true, false) . '> Habilitar<span class="screen-reader-text"> '
                . esc_html($commune['name'] . ', código ' . $commune['code']) . '</span></label></td></tr>';
        }
        if (!$communes) echo '<tr><td colspan="3">Softland no devolvió comunas para esta región.</td></tr>';
        echo '</tbody></table></div><footer class="uvu-admin-card-foot">';
        submit_button('Guardar región y comunas', 'primary', 'submit', false);
        echo '</footer></section></form>';
    }

    private static function checked_codes(string $field, array $allowed): array {
        $input = isset($_POST[$field]) && is_array($_POST[$field]) ? $_POST[$field] : [];
        return array_values(array_intersect($allowed, array_map('wp_unslash', array_filter($input, 'is_string'))));
    }

    public static function save_locations(): void {
        self::require_access();
        if (!current_user_can('manage_options')) wp_die('Acceso no autorizado.', '', ['response' => 403]);
        check_admin_referer('uvu_customer_locations');
        $code = UVU_Customers::text($_POST, 'region');
        $redirect = ['tab' => 'locations', 'region' => $code];
        $catalogs = UVU_Customers::catalogs();
        if (is_wp_error($catalogs)) self::finish($catalogs, $redirect, '');
        if (!UVU_Customers::catalog_contains($catalogs['regions'], $code)) {
            self::finish(new WP_Error('uvu_unknown_region', 'La región ya no está disponible en Softland.'), ['tab' => 'locations'], '');
        }
        $allowed = array_map([UVU_Customers::class, 'commune_key'], array_filter($catalogs['communes'], static function ($item) use ($code) {
            return (string) $item['region_code'] === $code;
        }));
        $selected = self::checked_codes('enabled_communes', $allowed);
        $previous = UVU_Customers::stored_locations();
        $hidden = (array) $previous + ['regions' => [], 'communes' => []];
        $hidden['regions'] = array_values(array_diff($hidden['regions'], [$code]));
        if (UVU_Customers::text($_POST, 'region_enabled') !== '1') $hidden['regions'][] = $code;
        $hidden['communes'] = array_values(array_merge(array_diff($hidden['communes'], $allowed), array_diff($allowed, $selected)));
        if (UVU_Customers::enabled() && !UVU_Customers::visible_catalogs($catalogs, $hidden)['regions']) {
            self::finish(new WP_Error('uvu_no_locations', 'Deja visible al menos una región con una comuna para mantener el registro habilitado.'), $redirect, '');
        }
        if (!UVU_Customers::save_hidden_locations($hidden, $previous)) {
            self::finish(new WP_Error('uvu_locations_conflict', 'No se guardó la región. Recarga la pantalla y vuelve a aplicar tus cambios.'), $redirect, '');
        }
        self::finish(true, $redirect, 'Región y comunas guardadas.');
    }

    public static function save_settings(): void {
        self::require_access();
        if (!current_user_can('manage_options')) wp_die('Acceso no autorizado.', '', ['response' => 403]);
        check_admin_referer('uvu_customer_settings');
        $redirect = ['tab' => 'settings'];
        $catalogs = UVU_Customers::catalogs();
        if (is_wp_error($catalogs)) self::finish($catalogs, $redirect, '');
        $hidden = UVU_Customers::hidden_locations();
        $enabled = UVU_Customers::text($_POST, 'enabled') === '1';
        if ($enabled && !UVU_Customers::visible_catalogs($catalogs, $hidden)['regions']) {
            self::finish(new WP_Error('uvu_no_locations', 'Deja visible al menos una región con una comuna para habilitar el registro.'), $redirect, '');
        }
        $settings = [];
        foreach (['lookup_mode', 'auxiliary_code_format', 'contact_role', 'default_activity_code'] as $key) $settings[$key] = UVU_Customers::text($_POST, $key);
        if (isset($_POST['max_registration_retries'])) {
            $retries = UVU_Customers::text($_POST, 'max_registration_retries');
            if (!preg_match('/\A(?:[0-9]|10)\z/', $retries)) {
                self::finish(new WP_Error('uvu_retries', 'Configura entre 0 y 10 reintentos automáticos.'), $redirect, '');
            }
            $settings['max_registration_retries'] = (int) $retries;
        }
        $settings['auxiliary_updates'] = self::checked_codes('auxiliary_updates', array_keys(self::AUXILIARY_FIELDS));
        $settings['commercial_updates'] = self::checked_codes('commercial_updates', array_keys(self::COMMERCIAL));
        if (UVU_Customers::text($_POST, 'commercial_present') === '1') {
            if (isset($_POST['commercial_condition']) && UVU_Customers::text($_POST, 'commercial_condition') === '') {
                $settings['commercial'] = null;
            } else {
                foreach (array_keys(self::COMMERCIAL) as $key) {
                    $field = 'commercial_' . $key;
                    if (isset($_POST[$field])) $settings['commercial'][$key] = UVU_Customers::text($_POST, $field);
                }
            }
        }
        $result = UVU_Customers::api('PATCH', 'settings', $settings);
        if (!is_wp_error($result)) UVU_Customers::enable($enabled);
        self::finish($result, $redirect, 'Configuración guardada.');
    }

    public static function save(): void {
        self::require_access();
        check_admin_referer('uvu_customer_manage');
        $user = self::customer(absint(UVU_Customers::text($_POST, 'customer_id')));
        $redirect = ['customer_id' => $user->ID];
        if (isset($_POST['profile']) || isset($_POST['update_auxiliary']) || isset($_POST['retry_sync'])) {
            $profile = UVU_Customers::posted_profile($_POST, $user->user_email);
            $catalogs = UVU_Customers::catalogs();
            if (is_wp_error($catalogs) && ($profile['region_code'] !== '' || $profile['commune_code'] !== '')) {
                self::finish($catalogs, $redirect, '');
            }
            if (is_array($catalogs)) $catalogs = UVU_Customers::visible_catalogs($catalogs, UVU_Customers::hidden_locations());
            $errors = UVU_Customers::validate($profile, $catalogs, false);
            if ($errors) self::finish(new WP_Error('uvu_profile', implode(' ', $errors)), $redirect, '');
            $softland_profile = $profile;
            if ($profile['commune_code'] === '') {
                $saved = UVU_Customers::profile($user);
                if ($profile['region_code'] === '' && (!is_array($catalogs)
                    || !UVU_Customers::catalog_contains($catalogs['regions'], $saved['region_code']))) {
                    $profile['region_code'] = $saved['region_code'];
                }
                if ($profile['region_code'] === $saved['region_code'] && $saved['commune_code'] !== '' && (!is_array($catalogs)
                    || !UVU_Customers::catalog_contains($catalogs['communes'], $saved['commune_code'], $saved['region_code']))) {
                    $profile['commune_code'] = $saved['commune_code'];
                }
            }
            UVU_Customers::save_profile((int) $user->ID, $profile);
            if (isset($_POST['retry_sync'])) {
                $queued = UVU_Customers::queue_customer((int) $user->ID, true);
                self::finish($queued, $redirect, 'Ficha guardada. La sincronización quedó programada.');
            }
            if (isset($_POST['update_auxiliary'])) {
                $result = UVU_Customers::api('POST', 'update-auxiliary', $softland_profile + [
                    'customer_id' => (int) $user->ID, 'operator_id' => get_current_user_id(),
                    'expected_id' => UVU_Customers::text($_POST, 'expected_id'),
                    'name' => trim($profile['first_name'] . ' ' . $profile['last_name']),
                ]);
                if (is_wp_error($result)) self::finish(new WP_Error('uvu_update_auxiliary',
                    'Ficha guardada en WordPress. ' . $result->get_error_message()), $redirect, '');
                $status = $result['commercial_status'] ?? '';
                if ($status === 'AMBIGUOUS' || $status === 'MISSING_CONDITION') {
                    $details = $status === 'AMBIGUOUS' ? 'Hay varias fichas comerciales para este código.'
                        : 'No hay ficha comercial. Habilita una condición de venta para crearla.';
                    $summary = empty($result['fields']) ? 'Ficha guardada en WordPress.' : 'Se actualizaron los campos disponibles del auxiliar.';
                    self::finish(new WP_Error('uvu_commercial_review', $summary . ' ' . $details), $redirect, '');
                }
                self::finish($result, $redirect, 'Ficha guardada y campos habilitados actualizados en Softland.');
            }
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
