<?php

defined('ABSPATH') || exit;

final class UVU_Products_Api {
    private const OPTION = 'uvu_softland_products_connection';
    private const SYNC_PATH = '/api/v1/plugin/product-syncs';

    public static function connection(): array {
        $saved = get_option(self::OPTION, []);
        return is_array($saved) ? $saved : [];
    }

    public static function connect(string $url, string $key) {
        $previous = self::connection();
        $url = rtrim($url, '/');
        $parts = wp_parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || !wp_http_validate_url($url)) {
            return new WP_Error('uvu_connection_url', 'Ingresa una URL HTTPS válida de API 1.');
        }
        if ($key === '' && ($previous['url'] ?? '') === $url) {
            $key = $previous['key'] ?? '';
        }
        if (!preg_match('/\Auvu_[A-Za-z0-9_-]{43}\z/', $key)) {
            return new WP_Error('uvu_connection_key', 'Ingresa la API key de la tienda.');
        }

        $connection = ['url' => $url, 'key' => $key];
        $check = self::request('GET', '?limit=1', null, $connection);
        if (is_wp_error($check)) {
            return $check;
        }
        if (!isset($check['items']) || !is_array($check['items'])) {
            return new WP_Error('uvu_invalid_api', 'La URL no devolvió el historial de la API de UVU.');
        }
        update_option(self::OPTION, $connection, false);
        return true;
    }

    public static function catalog_settings(?array $patch = null) {
        return self::request($patch === null ? 'GET' : 'PATCH', '/settings', $patch);
    }

    public static function update_fields(?array $patch = null) {
        return self::request($patch === null ? 'GET' : 'PATCH', '/update-fields', $patch);
    }

    public static function start_sync(string $mode) {
        $paths = ['CATALOG' => '', 'STOCK' => '/stock', 'PRICES' => '/prices'];
        if (!isset($paths[$mode])) {
            return new WP_Error('uvu_sync_mode', 'Selecciona un tipo de sincronización válido.');
        }
        $result = self::request('POST', $paths[$mode]);
        if (is_wp_error($result)) {
            return $result;
        }
        if (!isset($result['sync_id']) || !is_string($result['sync_id']) || !wp_is_uuid($result['sync_id'])) {
            return new WP_Error('uvu_invalid_sync', 'API 1 no devolvió un identificador válido. Revisa el Historial antes de reintentar.');
        }
        return $result['sync_id'];
    }

    public static function history(int $offset, string $sync_id = '') {
        if ($sync_id !== '' && !wp_is_uuid($sync_id)) {
            return new WP_Error('uvu_sync_id', 'El identificador de sincronización es inválido.');
        }
        $path = $sync_id === '' ? '' : '/' . rawurlencode($sync_id);
        return self::request('GET', $path . '?limit=25&offset=' . $offset);
    }

    private static function request(string $method, string $path, ?array $body = null, ?array $connection = null) {
        $connection = $connection ?? self::connection();
        if (empty($connection['url']) || empty($connection['key'])) {
            return new WP_Error('uvu_missing_connection', 'Configura primero la conexión con API 1.');
        }
        $args = [
            'method' => $method,
            'timeout' => 12,
            'redirection' => 0,
            'limit_response_size' => 1048576,
            'headers' => ['X-API-Key' => $connection['key'], 'Accept' => 'application/json'],
        ];
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        $starting = $method === 'POST';
        $response = wp_safe_remote_request($connection['url'] . self::SYNC_PATH . $path, $args);
        if (is_wp_error($response)) {
            return new WP_Error('uvu_api_unreachable', $starting
                ? 'No se pudo confirmar el inicio. Revisa el Historial antes de reintentar.'
                : 'WordPress no pudo conectarse a API 1.');
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if ($status !== ($starting ? 202 : 200)) {
            $messages = [
                400 => 'API 1 rechazó los valores. Revisa los códigos de bodega, las listas y los decimales.',
                401 => 'API 1 rechazó la API key. Revísala en la pestaña Conexión.',
                403 => 'La API key debe tener el permiso PRODUCT_SYNC.',
                404 => 'El recurso no está disponible para esta tienda. Comprueba la versión de API 1.',
                409 => 'Revisa la conexión Softland de la tienda y vuelve a cargar la configuración.',
                429 => 'API 1 está limitando las solicitudes. Vuelve a intentarlo en unos momentos.',
            ];
            if ($starting) {
                $message = $decoded['message'] ?? null;
                if ($status === 409 && is_string($message) && $message !== '' && strlen($message) <= 300) {
                    return new WP_Error('uvu_sync_conflict', $message);
                }
                $messages[409] = 'No se pudo iniciar la sincronización. Revisa la configuración y el Historial.';
                return new WP_Error('uvu_sync_start', $messages[$status]
                    ?? 'No se pudo confirmar el inicio. Revisa el Historial antes de reintentar.');
            }
            return new WP_Error('uvu_api_error', $messages[$status] ?? 'API 1 no pudo completar la operación.');
        }
        return is_array($decoded) ? $decoded : new WP_Error('uvu_invalid_api', $starting
            ? 'API 1 devolvió una respuesta inesperada. Revisa el Historial antes de reintentar.'
            : 'API 1 devolvió una respuesta inválida.');
    }
}
