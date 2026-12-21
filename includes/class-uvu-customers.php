<?php

defined('ABSPATH') || exit;

final class UVU_Customers {
    private const PROFILE = '_uvu_customer_profile';
    private const STATUS = '_uvu_customer_sync_status';
    public const STATE = '_uvu_customer_sync_state';
    private const ENABLED = 'uvu_customer_registration_enabled';
    private const HIDDEN_LOCATIONS = 'uvu_customer_hidden_locations';
    private const JOB = 'uvu_softland_register_customer';
    private const GROUP = 'uvu-softland';

    public static function register(): void {
        add_action('woocommerce_register_form_start', [self::class, 'registration_fields']);
        add_action('woocommerce_register_form_end', [self::class, 'registration_note']);
        add_filter('woocommerce_registration_errors', [self::class, 'registration_errors'], 10, 3);
        add_action('user_register', [self::class, 'customer_role_created']);
        add_action('woocommerce_created_customer', [self::class, 'customer_created']);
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

    public static function api(string $method, string $path, ?array $payload = null) {
        $connection = UVU_Products_Api::connection();
        if (empty($connection['key']) || empty($connection['url'])) {
            return new WP_Error('uvu_customer_connection', 'Configura la conexión con API 1.');
        }
        $args = ['method' => $method, 'timeout' => 36, 'redirection' => 0, 'limit_response_size' => 1048576,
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
        if ($code === 200 && is_array($body)) return $body;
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

    public static function fields(array $profile, array $catalogs, bool $required): void {
        echo '<div id="uvu-customer-fields">';
        $profile['rut'] = self::format_rut($profile['rut']) ?: $profile['rut'];
        foreach (['rut' => ['RUT', 12, true], 'first_name' => ['Nombre del contacto', 60, true],
            'last_name' => ['Apellido del contacto', 60, true], 'business_name' => ['Razón social', 120, false]] as $key => $spec) {
            self::input_field($key, $spec[0], $profile[$key], $spec[1], $required && $spec[2]);
        }
        self::select('activity_code', 'Giro', $catalogs['activities'] ?? [], $profile['activity_code'],
            $required && $profile['business_name'] !== '', $required && $profile['business_name'] === '');
        self::select('region_code', 'Región', $catalogs['regions'] ?? [], $profile['region_code'], $required);
        self::select('commune_code', 'Comuna', $catalogs['communes'] ?? [], $profile['commune_code'], $required);
        self::input_field('address', 'Dirección', $profile['address'], 200, $required);
        self::input_field('phone', 'Teléfono', $profile['phone'], 40, false);
        echo '</div>';
    }

    private static function input_field(string $field, string $label, string $value, int $max, bool $required): void {
        $id = 'uvu_' . $field;
        echo '<p class="form-row form-row-wide"><label for="' . esc_attr($id) . '">' . esc_html($label)
            . ($required ? ' <span class="uvu-required" aria-hidden="true">*</span>' : '') . '</label>'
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
        wp_enqueue_style('uvu-customer-registration', $base . 'assets/customers.css', [], '0.2.5');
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

    public static function queue_customer(int $id) {
        if (!self::enabled()) return new WP_Error('uvu_customer_disabled', 'Habilita el registro de clientes Softland en Configuración.');
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            if (self::scheduled($id, $attempt)) return true;
        }
        if (!self::schedule($id, 0, 15)) {
            $message = 'No se pudo programar el alta en Softland. Revisa el Programador de acciones y vuelve a intentar.';
            self::record_status($id, 'REVIEW_REQUIRED', $message);
            return new WP_Error('uvu_customer_schedule', $message);
        }
        self::record_status($id, 'PENDING');
        return true;
    }

    private static function schedule(int $id, int $attempt, int $delay): bool {
        $args = [$id, $attempt];
        $when = time() + $delay;
        if (self::scheduled($id, $attempt)) return true;
        if (function_exists('as_schedule_single_action') && did_action('action_scheduler_init')) {
            return (bool) as_schedule_single_action($when, self::JOB, $args, self::GROUP)
                || self::scheduled($id, $attempt);
        }
        return (bool) wp_schedule_single_event($when, self::JOB, $args) || self::scheduled($id, $attempt);
    }

    private static function scheduled(int $id, int $attempt): bool {
        $args = [$id,$attempt];
        return (bool) wp_next_scheduled(self::JOB,$args)
            || (function_exists('as_has_scheduled_action') && did_action('action_scheduler_init')
                && as_has_scheduled_action(self::JOB,$args,self::GROUP));
    }

    public static function sync_customer(int $id, int $attempt): void {
        $user = get_userdata($id);
        if (!self::enabled() || !$user) return;
        $profile = self::profile($user);
        $stored = $profile;
        $rut = self::format_rut($profile['rut']);
        if ($rut === '' || $profile['first_name'] === '' || $profile['last_name'] === '' || $profile['address'] === '') {
            self::record_status($id, 'REVIEW_REQUIRED', 'Completa el RUT, nombre, apellido y dirección antes de reintentar el alta en Softland.');
            return;
        }
        $catalogs = self::catalogs();
        if (is_wp_error($catalogs)) {
            self::finish_failed_sync($id, $attempt, $catalogs);
            return;
        }
        $catalogs = self::visible_catalogs($catalogs, self::hidden_locations());
        if (!$profile['region_code'] || !$profile['commune_code']) {
            $profile = self::billing_location($user, $profile, $catalogs);
        }
        $profile['rut'] = $rut;
        $errors = self::validate($profile, $catalogs, true);
        if ($errors) {
            self::record_status($id, 'REVIEW_REQUIRED', implode(' ', $errors));
            return;
        }
        if ($profile !== $stored && self::profile($user) === $stored) self::save_profile($id, $profile);
        $result = self::submit($user, $profile);
        if (!is_wp_error($result)) return;
        self::finish_failed_sync($id, $attempt, $result);
    }

    private static function billing_location(WP_User $user, array $profile, array $catalogs): array {
        $country = (string) get_user_meta($user->ID, 'billing_country', true);
        if ($country !== 'CL') return $profile;
        if (!$profile['region_code']) {
            $state = (string) get_user_meta($user->ID, 'billing_state', true);
            if (self::catalog_contains($catalogs['regions'], $state)) $profile['region_code'] = $state;
            elseif ($state !== '' && function_exists('WC') && WC()->countries) {
                $regions = WC()->countries->get_states('CL');
                $profile['region_code'] = self::unique_catalog_code($catalogs['regions'], $regions[$state] ?? '');
            }
        }
        if ($profile['region_code'] && !$profile['commune_code']) {
            $candidates = array_filter($catalogs['communes'], static function ($item) use ($profile) {
                return (string) $item['region_code'] === $profile['region_code'];
            });
            $profile['commune_code'] = self::unique_catalog_code($candidates, (string) get_user_meta($user->ID, 'billing_city', true));
        }
        return $profile;
    }

    private static function unique_catalog_code(array $catalog, string $name): string {
        $normalized = strtolower(remove_accents(trim($name)));
        if ($normalized === '') return '';
        $matches = array_values(array_filter($catalog, static function ($item) use ($normalized) {
            return strtolower(remove_accents(trim((string) $item['name']))) === $normalized;
        }));
        return count($matches) === 1 ? (string) $matches[0]['code'] : '';
    }

    private static function finish_failed_sync(int $id, int $attempt, WP_Error $result): void {
        $status = (int) $result->get_error_data();
        if ($attempt < 3 && (!$status || $status === 429 || $status >= 500) && self::schedule($id, $attempt + 1, 120 * (2 ** $attempt))) {
            self::record_status($id, 'RETRY_PENDING', $result->get_error_message());
            return;
        }
        self::record_status($id, 'REVIEW_REQUIRED', $result->get_error_message());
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

    private static function record_status(int $id, string $state, string $message = ''): void {
        update_user_meta($id, self::STATUS, ['state' => $state, 'message' => $message, 'updated_at' => time()]);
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
