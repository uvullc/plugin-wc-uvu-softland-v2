<?php

defined('ABSPATH') || exit;

final class UVU_Customers {
    private const PROFILE = '_uvu_customer_profile';
    private const STATUS = '_uvu_customer_sync_status';
    public const STATE = '_uvu_customer_sync_state';
    private const ENABLED = 'uvu_customer_registration_enabled';
    private const HIDDEN_LOCATIONS = 'uvu_customer_hidden_locations';
    private const JOB = 'uvu_softland_register_customer';
    private const OUTBOX = '_uvu_customer_outbox';
    private const SENT = '_uvu_customer_outbox_sent';
    private static $notify = [];

    public static function register(): void {
        add_action('woocommerce_register_form_start', [self::class, 'registration_fields']);
        add_action('woocommerce_register_form_end', [self::class, 'registration_note']);
        add_filter('woocommerce_registration_errors', [self::class, 'registration_errors'], 10, 3);
        add_action('user_register', [self::class, 'customer_role_created']);
        add_action('woocommerce_created_customer', [self::class, 'customer_created']);
        add_action('shutdown', [self::class, 'notify_api']);
        add_action('rest_api_init', [self::class, 'outbox_routes']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_registration']);
        add_action(self::JOB, [self::class, 'sync_customer'], 10, 2);
        add_action('wp_ajax_uvu_customer_prefill', [self::class, 'prefill']);
        add_action('wp_ajax_nopriv_uvu_customer_prefill', [self::class, 'prefill']);
        add_action('admin_menu', [UVU_Customers_Admin::class, 'menu']);
        add_action('admin_post_uvu_customer_manage', [UVU_Customers_Admin::class, 'save']);
        add_action('admin_post_uvu_customer_settings', [UVU_Customers_Admin::class, 'save_settings']);
        add_action('admin_post_uvu_customer_locations', [UVU_Customers_Admin::class, 'save_locations']);
    }

    public static function enabled(): bool { return (bool) get_option(self::ENABLED, false); }
    public static function enable(bool $enabled): void { update_option(self::ENABLED, $enabled, false); }

    public static function hidden_locations(): array {
        return (array) self::stored_locations() + ['regions' => [], 'communes' => []];
    }

    public static function stored_locations() { return get_option(self::HIDDEN_LOCATIONS, false); }

    public static function commune_key(array $item): string {
        return rawurlencode((string) $item['region_code']) . '/' . rawurlencode((string) $item['code']);
    }

    public static function save_hidden_locations(array $settings, $previous): bool {
        if ($settings === $previous) return true;
        global $wpdb;
        $serialized = maybe_serialize($settings);
        // Compare the stored value so overlapping saves cannot overwrite another region's edits.
        $changed = $previous === false
            ? $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')",
                self::HIDDEN_LOCATIONS, $serialized))
            : $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=%s",
                $serialized, self::HIDDEN_LOCATIONS, maybe_serialize($previous)));
        wp_cache_delete(self::HIDDEN_LOCATIONS, 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('alloptions', 'options');
        return $changed === 1;
    }

    public static function visible_catalogs(array $catalogs, array $hidden): array {
        $regions = array_map('strval', array_column($catalogs['regions'] ?? [], 'code'));
        $catalogs['communes'] = array_values(array_filter($catalogs['communes'] ?? [], static function ($item) use ($hidden, $regions) {
            return in_array((string) $item['region_code'], $regions, true)
                && !in_array((string) $item['region_code'], $hidden['regions'], true)
                && !in_array(self::commune_key($item), $hidden['communes'], true);
        }));
        $available = array_map('strval', array_column($catalogs['communes'], 'region_code'));
        $catalogs['regions'] = array_values(array_filter($catalogs['regions'] ?? [], static function ($item) use ($available) {
            return in_array((string) $item['code'], $available, true);
        }));
        return $catalogs;
    }

    public static function api(string $method, string $path, ?array $payload = null, int $timeout = 36) {
        $connection = UVU_Products_Api::connection();
        if (empty($connection['key']) || empty($connection['url'])) {
            return new WP_Error('uvu_customer_connection', 'Configura la conexión con API 1.');
        }
        $args = ['method' => $method, 'timeout' => $timeout, 'redirection' => 0, 'limit_response_size' => 1048576,
            'headers' => ['X-API-Key' => $connection['key'], 'Accept' => 'application/json']];
        if ($payload !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($payload);
        }
        $response = wp_safe_remote_request($connection['url'] . '/api/v1/plugin/customers/' . $path, $args);
        if (is_wp_error($response)) return new WP_Error('uvu_customer_unavailable', 'No se pudo contactar a la API de clientes.');
        $code = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $body = json_decode($raw, true);
        if (in_array($code, [200, 202], true) && is_array($body)) return $body;
        if ($code === 200 && $method === 'GET' && $path === 'settings' && in_array(trim($raw), ['', 'null'], true)) return null;
        if ($path === 'commercial-catalogs') return self::commercial_error($code, is_array($body) ? $body : []);
        if ($path === 'update-auxiliary' && ($body['reason'] ?? '') === 'CUSTOMER_UPDATE_AUDIT') {
            return new WP_Error('uvu_update_audit', 'Softland confirmó la operación, pero no se pudo guardar su auditoría.', $code);
        }
        if ($code === 403) return new WP_Error('uvu_customer_forbidden', 'La API key requiere los permisos de clientes CUSTOMER_LOOKUP y CUSTOMER_WRITE.', $code);
        $message = in_array($code, [400, 409], true) && is_string($body['message'] ?? null)
            ? $body['message'] : 'No se pudo completar la operación de clientes en Softland.';
        return new WP_Error('uvu_customer_api', $message, $code);
    }

    private static function commercial_error(int $code, array $body): WP_Error {
        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : '';
        $messages = [
            'CUSTOMER_TICKET_UNAVAILABLE' => 'API 1 no pudo emitir el permiso interno para consultar Softland.',
            'CUSTOMER_TICKET_DENIED' => 'API 1 rechazó la consulta para la tienda y su conexión Softland.',
            'API2_UNREACHABLE' => 'API 1 no pudo conectarse a API 2.',
            'API2_TIMEOUT' => 'API 2 no respondió dentro del plazo.',
            'API2_HTTP_ERROR' => 'API 2 rechazó la consulta.',
            'API2_INVALID_RESPONSE' => 'API 2 devolvió una respuesta inesperada.',
            'LOGIN_FAILED' => 'SQL Server rechazó el inicio de sesión de la conexión Softland.',
            'TLS_FAILED' => 'Falló la validación TLS de la conexión con SQL Server.',
            'TIMEOUT' => 'La consulta a SQL Server superó el plazo.',
            'BUSY' => 'API 2 está ocupada. Intenta nuevamente.',
            'KEY_UNAVAILABLE' => 'API 2 no pudo abrir las credenciales de esta conexión Softland.',
            'PROBE_FAILED' => 'Falló la consulta a la base Softland.',
        ];
        $statuses = [
            401 => 'API 1 rechazó la API key de la tienda.',
            403 => 'La API key de la tienda necesita el permiso CUSTOMER_LOOKUP.',
            404 => 'La URL configurada no expone la ruta de listas comerciales. Revisa la versión desplegada de API 1.',
            409 => 'API 1 no pudo resolver la conexión Softland de la tienda.',
            429 => 'API 1 está limitando las consultas. Intenta nuevamente.',
        ];
        $message = $messages[$reason] ?? $statuses[$code] ?? 'No se pudo consultar la ficha comercial.';
        $correlation = $body['correlation_id'] ?? null;
        if (is_string($correlation) && wp_is_uuid($correlation)) $message .= ' Correlación: ' . $correlation . '.';
        $upstream = $body['upstream_status'] ?? null;
        if ($reason === 'API2_HTTP_ERROR' && is_int($upstream)) $message .= ' HTTP de API 2: ' . $upstream . '.';
        $number = $body['sql_number'] ?? null;
        if (is_int($number) && $number > 0) $message .= ' Código SQL Server: ' . $number . '.';
        return new WP_Error('uvu_commercial_catalogs', $message . ' HTTP de API 1: ' . $code . '.', $code);
    }

    public static function catalogs() {
        $connection = UVU_Products_Api::connection();
        $cache = 'uvu_customer_catalogs_' . substr(hash('sha256', ($connection['url'] ?? '') . '|' . ($connection['key'] ?? '')), 0, 22);
        $result = get_transient($cache);
        if (is_array($result)) return $result;
        $result = self::api('GET', 'catalogs');
        if (!is_wp_error($result)) {
            if (!is_array($result) || !isset($result['activities'], $result['regions'], $result['communes'], $result['contact_roles'])) {
                return new WP_Error('uvu_customer_catalogs', 'La API no devolvió los catálogos de clientes.');
            }
            set_transient($cache, $result, 5 * MINUTE_IN_SECONDS);
            set_transient($cache . '_last', $result, 7 * DAY_IN_SECONDS);
        } elseif (!$result->get_error_data() || (int) $result->get_error_data() >= 500) {
            $last = get_transient($cache . '_last');
            if (is_array($last)) return $last;
        }
        return $result;
    }

    public static function text(array $input, string $key): string {
        return isset($input[$key]) && is_string($input[$key]) ? sanitize_text_field(wp_unslash($input[$key])) : '';
    }

    public static function format_rut(string $value): string {
        $value = strtoupper(trim($value));
        if (!preg_match('/\A(?:[1-9][0-9]{0,7}-?[0-9K]|(?:[1-9][0-9]{0,2}\.[0-9]{3}|[1-9][0-9]?(?:\.[0-9]{3}){2})-[0-9K])\z/', $value)) return '';
        $compact = str_replace(['.', '-'], '', $value);
        $body = substr($compact, 0, -1);
        $dv = substr($compact, -1);
        $sum = 0;
        foreach (str_split(strrev($body)) as $i => $digit) $sum += (int) $digit * (2 + $i % 6);
        $remainder = 11 - $sum % 11;
        $expected = $remainder === 11 ? '0' : ($remainder === 10 ? 'K' : (string) $remainder);
        return $dv === $expected ? preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $body) . '-' . $dv : '';
    }

    public static function posted_profile(array $input, string $email): array {
        $profile = ['email' => strtolower(sanitize_email($email))];
        foreach (['rut', 'first_name', 'last_name', 'business_name', 'activity_code', 'region_code', 'commune_code', 'address', 'phone'] as $field) {
            $profile[$field] = self::text($input, 'uvu_' . $field);
        }
        $rut = self::format_rut($profile['rut']);
        if ($rut !== '') $profile['rut'] = $rut;
        if ($profile['business_name'] === '') $profile['activity_code'] = '';
        return $profile;
    }

    public static function validate(array $profile, $catalogs, bool $complete): array {
        $errors = [];
        if (self::format_rut($profile['rut']) === '') $errors[] = 'Ingresa un RUT válido.';
        if (!$profile['first_name'] || !$profile['last_name'] || !is_email($profile['email'])) $errors[] = 'Completa el nombre, apellido y correo del contacto.';
        if ($complete && (!$profile['region_code'] || !$profile['commune_code'] || !$profile['address'])) $errors[] = 'Completa región, comuna y dirección.';
        if ($complete && $profile['business_name'] && !$profile['activity_code']) $errors[] = 'Selecciona el giro de la razón social.';
        $name = trim($profile['first_name'] . ' ' . $profile['last_name']);
        $length = function ($value) { return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value); };
        if ($length($name) > 120 || $length($profile['business_name']) > 120 || $length($profile['address']) > 200
            || $length($profile['email']) > 150 || $length($profile['phone']) > 40) $errors[] = 'Uno de los campos supera el largo permitido.';
        if (is_array($catalogs)) {
            if ($profile['region_code'] && !self::catalog_contains($catalogs['regions'], $profile['region_code'])) {
                $errors[] = 'Selecciona una región disponible.';
            }
            if ($profile['commune_code'] && !self::catalog_contains($catalogs['communes'], $profile['commune_code'], $profile['region_code'])) {
                $errors[] = 'La comuna debe pertenecer a la región seleccionada.';
            }
            if ($profile['activity_code'] && !self::catalog_contains($catalogs['activities'], $profile['activity_code'])) {
                $errors[] = 'Selecciona un giro válido de Softland.';
            }
        }
        return $errors;
    }

    public static function catalog_contains(array $catalog, string $code, ?string $region = null): bool {
        foreach ($catalog as $item) {
            if ((string) $item['code'] === $code && ($region === null || (string) $item['region_code'] === $region)) return true;
        }
        return false;
    }

    public static function profile(WP_User $user): array {
        $stored = (array) get_user_meta($user->ID, self::PROFILE, true);
        return ['email' => $user->user_email] + $stored + [
            'first_name' => (string) ($user->first_name ?: get_user_meta($user->ID, 'billing_first_name', true)),
            'last_name' => (string) ($user->last_name ?: get_user_meta($user->ID, 'billing_last_name', true)),
            'rut' => (string) get_user_meta($user->ID, 'billing_rut', true),
            'business_name' => (string) get_user_meta($user->ID, 'billing_company', true),
            'activity_code' => (string) get_user_meta($user->ID, 'billing_activity_code', true),
            'region_code' => (string) get_user_meta($user->ID, 'billing_region_code', true),
            'commune_code' => (string) get_user_meta($user->ID, 'billing_commune_code', true),
            'address' => trim(get_user_meta($user->ID, 'billing_address_1', true) . ' ' . get_user_meta($user->ID, 'billing_address_2', true)),
            'phone' => (string) get_user_meta($user->ID, 'billing_phone', true),
        ];
    }

    public static function save_profile(int $id, array $profile): void {
        unset($profile['email']);
        update_user_meta($id, self::PROFILE, $profile);
        update_user_meta($id, '_uvu_customer_rut', self::format_rut($profile['rut']));
    }

    public static function registration_fields(): void {
        if (!self::enabled()) return;
        $catalogs = self::catalogs();
        if (is_wp_error($catalogs)) $catalogs = [];
        $profile = self::posted_profile($_POST, self::text($_POST, 'email'));
        wp_nonce_field('uvu_customer_registration', 'uvu_customer_registration_nonce');
        self::fields($profile, self::visible_catalogs($catalogs, self::hidden_locations()), true);
    }

    public static function registration_note(): void {
        if (self::enabled()) echo '<p class="uvu-required-note"><span aria-hidden="true" class="uvu-required">*</span> Indica un campo obligatorio.</p>';
    }

    public static function fields(array $profile, array $catalogs, bool $required, bool $detail = false): void {
        echo '<div id="uvu-customer-fields">';
        $profile['rut'] = self::format_rut($profile['rut']) ?: $profile['rut'];
        $contact_fields = ['rut' => ['RUT', 12, true]];
        if ($detail) $contact_fields['phone'] = ['Teléfono', 40, false];
        $contact_fields += ['first_name' => ['Nombre del contacto', 60, true],
            'last_name' => ['Apellido del contacto', 60, true], 'business_name' => ['Razón social', 120, false]];
        foreach ($contact_fields as $key => $spec) {
            self::input_field($key, $spec[0], $profile[$key], $spec[1], $required && $spec[2], $detail);
        }
        self::select('activity_code', 'Giro', $catalogs['activities'] ?? [], $profile['activity_code'],
            $required && $profile['business_name'] !== '', ($required || $detail) && $profile['business_name'] === '');
        self::select('region_code', 'Región', $catalogs['regions'] ?? [], $profile['region_code'], $required);
        self::select('commune_code', 'Comuna', $catalogs['communes'] ?? [], $profile['commune_code'], $required);
        self::input_field('address', 'Dirección', $profile['address'], 200, $required, $detail);
        if (!$detail) self::input_field('phone', 'Teléfono', $profile['phone'], 40, false);
        echo '</div>';
    }

    private static function input_field(string $field, string $label, string $value, int $max, bool $required, bool $detail = false): void {
        $id = 'uvu_' . $field;
        $field_class = $detail && in_array($field, ['business_name', 'address'], true) ? ' uvu-field-full' : '';
        $optional = $detail && in_array($field, ['phone', 'business_name'], true);
        echo '<p class="form-row form-row-wide' . $field_class . '"><label for="' . esc_attr($id) . '">' . esc_html($label)
            . ($required ? ' <span class="uvu-required" aria-hidden="true">*</span>' : '')
            . ($optional ? ' <span class="uvu-field-optional">opcional</span>' : '') . '</label>'
            . '<input class="input-text" id="' . esc_attr($id) . '" name="' . esc_attr($id) . '" maxlength="' . $max
            . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '') . '>';
        if ($field === 'rut') echo '<small id="uvu-prefill-status" role="status" aria-live="polite"></small>';
        echo '</p>';
    }

    private static function select(string $field, string $label, array $options, string $value, bool $required, bool $hide = false): void {
        $id = 'uvu_' . $field;
        $activity = $field === 'activity_code';
        echo '<div class="form-row form-row-wide"' . ($activity ? ' data-uvu-activity' : '') . ($hide ? ' hidden' : '') . '>'
            . '<label for="' . esc_attr($id) . '">' . esc_html($label)
            . ($required || $activity ? ' <span class="uvu-required" aria-hidden="true">*</span>' : '') . '</label>';
        echo '<select id="' . esc_attr($id)
            . '" name="' . esc_attr($id) . '"' . ($required ? ' required' : '') . '><option value="">Selecciona</option>';
        foreach ($options as $item) {
            echo '<option value="' . esc_attr($item['code']) . '"' . selected($value, (string) $item['code'], false)
                . (isset($item['region_code']) ? ' data-region="' . esc_attr($item['region_code']) . '"' : '') . '>' . esc_html($item['name']) . '</option>';
        }
        echo '</select></div>';
    }

    public static function enqueue_registration(): void {
        if (self::enabled() && function_exists('is_account_page') && is_account_page() && !is_user_logged_in()) self::enqueue();
    }

    public static function enqueue(): void {
        $base = plugin_dir_url(dirname(__DIR__) . '/uvu-softland-products.php');
        wp_enqueue_style('uvu-customer-registration', $base . 'assets/customers.css', [], '0.2.10');
        wp_enqueue_script('uvu-customer-registration', $base . 'assets/customers.js', [], '0.2.5', true);
        wp_localize_script('uvu-customer-registration', 'uvuCustomers', ['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('uvu_customer_prefill')]);
    }

    public static function registration_errors(WP_Error $errors, string $username, string $email): WP_Error {
        if (!self::enabled() || !isset($_POST['register'])) return $errors;
        if (!wp_verify_nonce(self::text($_POST, 'uvu_customer_registration_nonce'), 'uvu_customer_registration')) {
            $errors->add('uvu_customer_nonce', 'Recarga el formulario de registro.');
            return $errors;
        }
        $profile = self::posted_profile($_POST, $email);
        $catalogs = self::catalogs();
        if (is_wp_error($catalogs)) {
            $errors->add('uvu_customer_catalogs', 'No pudimos validar las regiones y comunas. Intenta nuevamente.');
            return $errors;
        }
        foreach (self::validate($profile, self::visible_catalogs($catalogs, self::hidden_locations()), true) as $index => $error) $errors->add('uvu_customer_' . $index, $error);
        return $errors;
    }

    public static function customer_role_created(int $id): void {
        if (!self::enabled()) return;
        $user = get_userdata($id);
        if ($user && in_array('customer', $user->roles, true)) self::queue_customer($id);
    }

    public static function customer_created(int $id): void {
        if (!self::enabled()) return;
        $user = get_userdata($id);
        if (!$user) return;
        if (isset($_POST['register']) && wp_verify_nonce(self::text($_POST, 'uvu_customer_registration_nonce'), 'uvu_customer_registration')) {
            $profile = self::posted_profile($_POST, $user->user_email);
            self::save_profile($id, $profile);
            update_user_meta($id, 'first_name', $profile['first_name']);
            update_user_meta($id, 'last_name', $profile['last_name']);
            update_user_meta($id, 'billing_phone', $profile['phone']);
            update_user_meta($id, 'billing_address_1', $profile['address']);
        }
        self::queue_customer($id);
    }

    public static function queue_customer(int $id, bool $retry = false) {
        if (!self::enabled()) return new WP_Error('uvu_customer_disabled', 'Habilita el registro de clientes Softland en Configuración.');
        $previous = get_user_meta($id, self::OUTBOX, true);
        if ($retry || (!$previous && !get_user_meta($id, self::SENT, true))) {
            $event = ['event_id' => wp_generate_uuid4(), 'event_sequence' => (int) (microtime(true) * 1000000)];
            if ($previous) update_user_meta($id, self::OUTBOX, $event, $previous);
            else add_user_meta($id, self::OUTBOX, $event, true);
            self::record_status($id, 'PENDING');
        }
        self::$notify[$id] = true;
        return true;
    }

    public static function sync_customer(int $id, int $attempt): void {
        // Las acciones que quedaron de la versión anterior se entregan a la cola central.
        self::queue_customer($id);
    }

    public static function notify_api(): void {
        foreach (array_slice(array_keys(self::$notify), 0, 3) as $id) {
            $entry = self::outbox_entry($id);
            if (!$entry) continue;
            $result = self::api('POST', 'registration-queue', $entry, 2);
            if (!is_wp_error($result) && !empty($result['accepted']) && (int) ($result['customer_id'] ?? 0) === $id) {
                self::acknowledge($id, $entry['event_id'], (string) ($result['event_id'] ?? ''));
                self::refresh_status($id, $result);
            }
        }
    }

    private static function outbox_entry(int $id): ?array {
        $event = get_user_meta($id, self::OUTBOX, true);
        $user = get_userdata($id);
        if (!is_array($event) || !$user) return null;
        $profile = self::profile($user);
        $profile['name'] = $profile['first_name'] && $profile['last_name']
            ? trim($profile['first_name'] . ' ' . $profile['last_name']) : '';
        $hidden = self::hidden_locations();
        $region = $profile['region_code'];
        $commune = $profile['commune_code'];
        if (in_array($region, $hidden['regions'], true)
            || in_array(self::commune_key(['region_code' => $region, 'code' => $commune]), $hidden['communes'], true)) {
            $profile['region_code'] = $profile['commune_code'] = '';
        } elseif (get_user_meta($id, 'billing_country', true) === 'CL' && (!$region || !$commune)) {
            $state = (string) get_user_meta($id, 'billing_state', true);
            $states = function_exists('WC') && WC()->countries ? WC()->countries->get_states('CL') : [];
            $profile['billing_location'] = [
                'state' => $state, 'region' => $states[$state] ?? '',
                'city' => (string) get_user_meta($id, 'billing_city', true),
                'hidden_regions' => $hidden['regions'], 'hidden_communes' => $hidden['communes'],
            ];
        }
        unset($profile['verified_identity']);
        return $event + ['customer_id' => $id, 'profile' => $profile];
    }

    public static function outbox_routes(): void {
        $permission = static function () { return is_ssl() && current_user_can('manage_woocommerce') && current_user_can('list_users'); };
        register_rest_route('wc/v3', '/uvu-softland/customer-outbox', [
            ['methods' => 'GET', 'callback' => [self::class, 'read_outbox'], 'permission_callback' => $permission],
            ['methods' => 'POST', 'callback' => [self::class, 'confirm_outbox'], 'permission_callback' => $permission],
        ]);
    }

    private static function user_ids(array $meta, int $limit): array {
        return array_map('intval', get_users(['fields' => 'ID', 'number' => $limit, 'orderby' => 'ID',
            'order' => 'ASC', 'meta_query' => $meta]));
    }

    public static function read_outbox(): WP_REST_Response {
        $entries = [];
        $status_ids = [];
        if (self::enabled()) {
            $pending = ['key' => self::STATE, 'value' => ['PENDING', 'RETRY_PENDING', 'RUNNING'], 'compare' => 'IN'];
            $ids = self::user_ids([['key' => self::OUTBOX, 'compare' => 'EXISTS']], 10);
            $legacy = 10 - count($ids);
            if ($legacy) {
                foreach (self::user_ids([$pending, ['key' => self::SENT, 'compare' => 'NOT EXISTS'],
                    ['key' => self::OUTBOX, 'compare' => 'NOT EXISTS']], $legacy) as $id) {
                    self::queue_customer($id);
                    unset(self::$notify[$id]);
                    $ids[] = $id;
                }
            }
            foreach ($ids as $id) {
                $entry = self::outbox_entry($id);
                if ($entry) $entries[] = $entry;
            }
            $status_ids = self::user_ids([$pending, ['key' => self::SENT, 'compare' => 'EXISTS']], 50);
        }
        return new WP_REST_Response(['entries' => $entries, 'status_ids' => $status_ids], 200, ['Cache-Control' => 'no-store']);
    }

    public static function confirm_outbox(WP_REST_Request $request): WP_REST_Response {
        $data = (array) $request->get_json_params();
        foreach (array_slice((array) ($data['confirmed'] ?? []), 0, 10) as $entry) {
            if (isset($entry['customer_id'], $entry['event_id']) && is_string($entry['event_id'])) {
                self::acknowledge((int) $entry['customer_id'], $entry['event_id'], (string) ($entry['accepted_event_id'] ?? ''));
            }
        }
        foreach (array_slice((array) ($data['statuses'] ?? []), 0, 50) as $status) {
            if (isset($status['customer_id'])) self::refresh_status((int) $status['customer_id'], $status);
        }
        return new WP_REST_Response(['ok' => true], 200, ['Cache-Control' => 'no-store']);
    }

    private static function acknowledge(int $id, string $event_id, string $accepted_event_id): void {
        $event = get_user_meta($id, self::OUTBOX, true);
        if (($event['event_id'] ?? '') !== $event_id) return;
        update_user_meta($id, self::SENT, $accepted_event_id ?: $event_id);
        delete_user_meta($id, self::OUTBOX, $event);
    }

    public static function refresh_status(int $id, array $status): void {
        $state = $status['state'] ?? '';
        if (!in_array($state, ['PENDING', 'RUNNING', 'RETRY_PENDING', 'ACTIVE', 'REVIEW_REQUIRED'], true)) return;
        if (get_user_meta($id, self::OUTBOX, true)) return;
        if (get_user_meta($id, self::SENT, true) !== ($status['event_id'] ?? null)) return;
        $current = self::status($id);
        if (($status['updated_at'] ?? 0) < ($current['updated_at'] ?? 0) && ($current['state'] ?? '') !== 'PENDING') return;
        self::record_status($id, $state, (string) ($status['message'] ?? ''), (int) ($status['updated_at'] ?? 0), (int) ($status['attempts'] ?? 0));
    }
    public static function submit(WP_User $user, array $profile, array $overrides = []) {
        $profile['verified_email'] = ($profile['verified_identity'] ?? null) === [$profile['email'], $profile['rut']];
        unset($profile['verified_identity']);
        $result = self::api('POST', 'register', $overrides + $profile + ['customer_id' => (int) $user->ID,
            'name' => trim($profile['first_name'] . ' ' . $profile['last_name'])]);
        $state = is_wp_error($result) ? 'REVIEW_REQUIRED' : ($result['status'] ?? 'PENDING');
        $message = '';
        if (is_wp_error($result)) $message = $result->get_error_message();
        elseif ($state === 'REVIEW_REQUIRED') $message = 'El auxiliar está identificado. Revisa la vinculación del contacto en Softland.';
        self::record_status((int) $user->ID, $state, $message);
        return $result;
    }

    private static function record_status(int $id, string $state, string $message = '', int $at = 0, int $attempts = 0): void {
        update_user_meta($id, self::STATUS, ['state' => $state, 'message' => $message, 'updated_at' => $at ?: time(), 'attempts' => $attempts]);
        update_user_meta($id, self::STATE, $state);
    }

    public static function status(int $id): array { return (array) get_user_meta($id, self::STATUS, true); }

    public static function prefill(): void {
        check_ajax_referer('uvu_customer_prefill', 'nonce');
        if (!self::enabled()) wp_send_json_error(['message' => 'La consulta por RUT no está habilitada.'], 404);
        $rut = self::format_rut(self::text($_POST, 'rut'));
        if (!$rut) wp_send_json_error(['message' => 'Ingresa un RUT válido.'], 400);

        $bucket = 'uvu_rut_lookup_' . substr(hash_hmac('sha256', self::text($_SERVER, 'REMOTE_ADDR'), wp_salt('nonce')), 0, 32);
        $count = (int) get_transient($bucket);
        if ($count >= 12) wp_send_json_error(['message' => 'Espera un momento o completa el formulario manualmente.'], 429);
        set_transient($bucket, $count + 1, MINUTE_IN_SECONDS);

        $result = self::api('POST', 'lookup', ['rut' => $rut, 'public_prefill' => true]);
        if (is_wp_error($result)) wp_send_json_error(['message' => 'Softland no está disponible. Puedes completar los datos manualmente.'], 503);
        $profile = [];
        if (isset($result['profile']) && is_array($result['profile'])) {
            $catalogs = self::catalogs();
            if (is_array($catalogs)) {
                $visible = self::visible_catalogs($catalogs, self::hidden_locations());
                $region = (string) ($result['profile']['region_code'] ?? '');
                $commune = (string) ($result['profile']['commune_code'] ?? '');
                $activity = (string) ($result['profile']['activity_code'] ?? '');
                if (self::catalog_contains($visible['regions'], $region)) {
                    $profile['region_code'] = $region;
                    if (self::catalog_contains($visible['communes'], $commune, $region)) $profile['commune_code'] = $commune;
                }
                if (self::catalog_contains($visible['activities'], $activity)) $profile['activity_code'] = $activity;
            }
        }
        wp_send_json_success(['profile' => $profile ?: null]);
    }
}
