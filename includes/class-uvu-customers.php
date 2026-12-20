<?php

defined('ABSPATH') || exit;

final class UVU_Customers {
    private const PROFILE = '_uvu_customer_profile';
    private const STATUS = '_uvu_customer_sync_status';
    public const STATE = '_uvu_customer_sync_state';
    private const ENABLED = 'uvu_customer_registration_enabled';
    private const JOB = 'uvu_softland_register_customer';
    private const GROUP = 'uvu-softland';

    public static function register(): void {
        add_action('woocommerce_register_form', [self::class, 'registration_fields']);
        add_filter('woocommerce_registration_errors', [self::class, 'registration_errors'], 10, 3);
        add_action('woocommerce_created_customer', [self::class, 'customer_created']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue_registration']);
        add_action(self::JOB, [self::class, 'sync_customer'], 10, 2);
        add_action('wp_ajax_uvu_customer_prefill', [self::class, 'prefill']);
        add_action('wp_ajax_nopriv_uvu_customer_prefill', [self::class, 'prefill']);
        add_action('admin_menu', [UVU_Customers_Admin::class, 'menu']);
        add_action('admin_post_uvu_customer_manage', [UVU_Customers_Admin::class, 'save']);
        add_action('admin_post_uvu_customer_settings', [UVU_Customers_Admin::class, 'save_settings']);
    }

    public static function enabled(): bool { return (bool) get_option(self::ENABLED, false); }
    public static function enable(bool $enabled): void { update_option(self::ENABLED, $enabled, false); }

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
        if ($code === 403) return new WP_Error('uvu_customer_forbidden', 'La API key requiere los permisos de clientes CUSTOMER_LOOKUP y CUSTOMER_WRITE.', $code);
        $message = in_array($code, [400, 409], true) && is_string($body['message'] ?? null)
            ? $body['message'] : 'No se pudo completar la operación de clientes en Softland.';
        return new WP_Error('uvu_customer_api', $message, $code);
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
        if (!preg_match('/\A(?:[1-9][0-9]{0,7}-?[0-9K]|[1-9][0-9]?(?:\.[0-9]{3}){2}-[0-9K])\z/', $value)) return '';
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
            'business_name' => '', 'activity_code' => '', 'region_code' => '', 'commune_code' => '',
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
        self::fields($profile, $catalogs, true);
        echo '<p><button type="button" class="button" id="uvu-request-prefill">Buscar datos por RUT</button></p>';
        echo '<p id="uvu-prefill-code-row" hidden><label for="uvu-prefill-code">Código enviado al correo</label> '
            . '<input id="uvu-prefill-code" inputmode="numeric" maxlength="6" autocomplete="one-time-code"> '
            . '<button class="button" type="button" id="uvu-confirm-prefill">Verificar y cargar datos</button></p>';
        echo '<p id="uvu-prefill-status" role="status" aria-live="polite"></p>';
        echo '<input type="hidden" name="uvu_verified_token" id="uvu_verified_token" value="'
            . esc_attr(self::text($_POST, 'uvu_verified_token')) . '">';
    }

    public static function fields(array $profile, array $catalogs, bool $required): void {
        echo '<div id="uvu-customer-fields">';
        foreach (['rut' => ['RUT', 12, true], 'first_name' => ['Nombre del contacto', 60, true],
            'last_name' => ['Apellido del contacto', 60, true], 'business_name' => ['Razón social', 120, false]] as $key => $spec) {
            self::input_field($key, $spec[0], $profile[$key], $spec[1], $required && $spec[2]);
        }
        self::select('activity_code', 'Giro', $catalogs['activities'] ?? [], $profile['activity_code'], false);
        self::select('region_code', 'Región', $catalogs['regions'] ?? [], $profile['region_code'], $required);
        self::select('commune_code', 'Comuna', $catalogs['communes'] ?? [], $profile['commune_code'], $required);
        self::input_field('address', 'Dirección', $profile['address'], 200, $required);
        self::input_field('phone', 'Teléfono', $profile['phone'], 40, false);
        echo '</div>';
    }

    private static function input_field(string $field, string $label, string $value, int $max, bool $required): void {
        $id = 'uvu_' . $field;
        echo '<p class="form-row form-row-wide"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>'
            . '<input class="input-text" id="' . esc_attr($id) . '" name="' . esc_attr($id) . '" maxlength="' . $max
            . '" value="' . esc_attr($value) . '"' . ($required ? ' required' : '') . '></p>';
    }

    private static function select(string $field, string $label, array $options, string $value, bool $required): void {
        $id = 'uvu_' . $field;
        echo '<p class="form-row form-row-wide"' . ($field === 'activity_code' ? ' data-uvu-activity' : '') . '>'
            . '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label><select id="' . esc_attr($id)
            . '" name="' . esc_attr($id) . '"' . ($required ? ' required' : '') . '><option value="">Selecciona</option>';
        foreach ($options as $item) {
            echo '<option value="' . esc_attr($item['code']) . '"' . selected($value, (string) $item['code'], false)
                . (isset($item['region_code']) ? ' data-region="' . esc_attr($item['region_code']) . '"' : '') . '>' . esc_html($item['name']) . '</option>';
        }
        echo '</select></p>';
    }

    public static function enqueue_registration(): void {
        if (self::enabled() && function_exists('is_account_page') && is_account_page() && !is_user_logged_in()) self::enqueue();
    }

    public static function enqueue(): void {
        wp_enqueue_script('uvu-customer-registration', plugin_dir_url(dirname(__DIR__) . '/uvu-softland-products.php') . 'assets/customers.js', [], '0.2.0', true);
        wp_localize_script('uvu-customer-registration', 'uvuCustomers', ['url' => admin_url('admin-ajax.php'), 'nonce' => wp_create_nonce('uvu_customer_prefill')]);
    }

    public static function registration_errors(WP_Error $errors, string $username, string $email): WP_Error {
        if (!self::enabled() || !isset($_POST['register'])) return $errors;
        if (!wp_verify_nonce(self::text($_POST, 'uvu_customer_registration_nonce'), 'uvu_customer_registration')) {
            $errors->add('uvu_customer_nonce', 'Recarga el formulario de registro.');
            return $errors;
        }
        $profile = self::posted_profile($_POST, $email);
        foreach (self::validate($profile, self::catalogs(), true) as $index => $error) $errors->add('uvu_customer_' . $index, $error);
        return $errors;
    }

    public static function customer_created(int $id): void {
        if (!self::enabled() || !isset($_POST['register'])
            || !wp_verify_nonce(self::text($_POST, 'uvu_customer_registration_nonce'), 'uvu_customer_registration')) return;
        $user = get_userdata($id);
        if (!$user) return;
        $profile = self::posted_profile($_POST, $user->user_email);
        $token = self::text($_POST, 'uvu_verified_token');
        if (preg_match('/\A[a-f0-9]{48}\z/', $token)) {
            $proof_key = 'uvu_email_proof_' . $token;
            $proof = get_transient($proof_key);
            if ($proof === [$profile['email'], $profile['rut']]) {
                $profile['verified_identity'] = $proof;
                delete_transient($proof_key);
            }
        }
        self::save_profile($id, $profile);
        update_user_meta($id, 'first_name', $profile['first_name']);
        update_user_meta($id, 'last_name', $profile['last_name']);
        update_user_meta($id, 'billing_phone', $profile['phone']);
        update_user_meta($id, 'billing_address_1', $profile['address']);
        update_user_meta($id, self::STATUS, ['state' => 'PENDING']);
        update_user_meta($id, self::STATE, 'PENDING');
        if (function_exists('as_enqueue_async_action')) as_enqueue_async_action(self::JOB, [$id, 0], self::GROUP, true);
        else wp_schedule_single_event(time(), self::JOB, [$id, 0]);
    }

    public static function sync_customer(int $id, int $attempt): void {
        $user = get_userdata($id);
        if (!self::enabled() || !$user) return;
        $result = self::submit($user, self::profile($user));
        if (!is_wp_error($result)) return;
        $status = (int) $result->get_error_data();
        if ($attempt < 3 && (!$status || $status === 429 || $status >= 500)) {
            $next = time() + 120 * (2 ** $attempt);
            if (function_exists('as_schedule_single_action')) as_schedule_single_action($next, self::JOB, [$id, $attempt + 1], self::GROUP, true);
            else wp_schedule_single_event($next, self::JOB, [$id, $attempt + 1]);
        }
    }

    public static function submit(WP_User $user, array $profile, array $overrides = []) {
        $profile['verified_email'] = ($profile['verified_identity'] ?? null) === [$profile['email'], $profile['rut']];
        unset($profile['verified_identity']);
        $result = self::api('POST', 'register', $overrides + $profile + ['customer_id' => (int) $user->ID,
            'name' => trim($profile['first_name'] . ' ' . $profile['last_name'])]);
        update_user_meta($user->ID, self::STATUS, is_wp_error($result)
            ? ['state' => 'REVIEW_REQUIRED', 'message' => $result->get_error_message()]
            : ['state' => $result['status'] ?? 'PENDING']);
        update_user_meta($user->ID, self::STATE, is_wp_error($result) ? 'REVIEW_REQUIRED' : ($result['status'] ?? 'PENDING'));
        return $result;
    }

    public static function status(int $id): array { return (array) get_user_meta($id, self::STATUS, true); }

    public static function prefill(): void {
        check_ajax_referer('uvu_customer_prefill', 'nonce');
        if (!self::enabled()) wp_send_json_error(['message' => 'La consulta por RUT no está habilitada.'], 404);
        $email = strtolower(sanitize_email(self::text($_POST, 'email')));
        $rut = self::format_rut(self::text($_POST, 'rut'));
        if (!$rut || !is_email($email)) wp_send_json_error(['message' => 'Completa el RUT y correo para consultar.'], 400);
        $seed = hash_hmac('sha256', $email . '|' . $rut, wp_salt('nonce'));
        $key = 'uvu_rut_' . substr($seed, 0, 30);
        $pin = self::text($_POST, 'code');
        if (!$pin) {
            $mail_limit = 'uvu_rut_mail_' . substr(hash_hmac('sha256', $email, wp_salt('nonce')), 0, 30);
            $ip_limit = 'uvu_rut_ip_' . substr(hash_hmac('sha256', self::text($_SERVER, 'REMOTE_ADDR'), wp_salt('nonce')), 0, 30);
            $count = (int) get_transient($ip_limit);
            if (get_transient($mail_limit) || $count >= 8) wp_send_json_error(['message' => 'Espera antes de pedir otro código.'], 429);
            set_transient($mail_limit, true, MINUTE_IN_SECONDS);
            set_transient($ip_limit, $count + 1, 10 * MINUTE_IN_SECONDS);
            $code = (string) random_int(100000, 999999);
            set_transient($key, ['hash' => hash_hmac('sha256', $code, wp_salt('nonce')), 'tries' => 0], 10 * MINUTE_IN_SECONDS);
            if (!wp_mail($email, 'Código de consulta de RUT', 'Tu código para consultar los datos de registro es ' . $code . '.')) {
                delete_transient($key);
                wp_send_json_error(['message' => 'No se pudo enviar el código. Puedes completar tus datos manualmente.'], 503);
            }
            wp_send_json_success(['sent' => true]);
        }
        $verification = get_transient($key);
        if (!is_array($verification) || $verification['tries'] >= 5) wp_send_json_error(['message' => 'Solicita un código nuevo.'], 400);
        if (!hash_equals($verification['hash'], hash_hmac('sha256', $pin, wp_salt('nonce')))) {
            $verification['tries']++;
            set_transient($key, $verification, 5 * MINUTE_IN_SECONDS);
            wp_send_json_error(['message' => 'El código es incorrecto.'], 400);
        }
        delete_transient($key);
        $token = bin2hex(random_bytes(24));
        set_transient('uvu_email_proof_' . $token, [$email, $rut], 15 * MINUTE_IN_SECONDS);
        $result = self::api('POST', 'lookup', ['rut' => $rut, 'verified_email' => $email]);
        if (is_wp_error($result)) wp_send_json_error(['message' => 'La consulta está indisponible. Puedes completar tus datos manualmente.', 'token' => $token], 503);
        $result['token'] = $token;
        wp_send_json_success($result);
    }
}
