<?php

define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);

class WP_Error {}

function add_filter($name, $callback, $priority, $arguments) { $GLOBALS['filters'][$name] = $callback; }
function plugin_basename($file) { return 'uvu-softland-products/' . basename($file); }
function get_site_transient($name) { return $GLOBALS['cache'][$name] ?? false; }
function set_site_transient($name, $value, $ttl) { $GLOBALS['cache'][$name] = $value; }
function wp_safe_remote_get($url, $options) {
    $GLOBALS['requests'][] = $url;
    return $GLOBALS['response'];
}
function is_wp_error($response) { return $response instanceof WP_Error; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return json_encode($response['body']); }
function get_file_data($path, $fields) { return ['name' => 'UVU Softland para WooCommerce', 'description' => 'Integración Softland.']; }
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function esc_url($value) { return esc_html($value); }

function verify(bool $success, string $message): void {
    if (!$success) throw new RuntimeException($message);
}

require dirname(__DIR__) . '/includes/class-uvu-plugin-updates.php';
UVU_Plugin_Updates::register('uvu-softland-products.php');

$cache = $requests = [];
$repository = 'https://github.com/uvullc/plugin-wc-uvu-softland-v2';
$file = 'uvu-softland-products/uvu-softland-products.php';
$download = $repository . '/releases/download/v0.2.12/uvu-integracion-softland-woocommerce-0.2.12.zip';
$metadata = ['UpdateURI' => $repository, 'Version' => '0.2.11'];
$release = ['tag_name' => 'v0.2.12', 'draft' => false, 'prerelease' => false, 'assets' => [[
    'name' => basename($download), 'state' => 'uploaded', 'browser_download_url' => $download, 'size' => 3000,
]]];
$response = ['code' => 200, 'body' => $release];
$check = $filters['update_plugins_github.com'];
verify($check(false, $metadata, 'otro/plugin.php') === false && !$requests, 'Ignora otros plugins de GitHub.');
verify($check(false, ['UpdateURI' => 'https://github.com/otro/plugin'], $file) === false && !$requests, 'Requiere el repositorio oficial.');
$update = $check(false, $metadata, $file);
verify($update['version'] === '0.2.12' && $update['package'] === $download, 'Ofrece el ZIP instalable con el nombre de distribución.');
verify($requests === ['https://api.github.com/repos/uvullc/plugin-wc-uvu-softland-v2/releases/latest'], 'Consulta pública acotada a GitHub.');
$information = $filters['plugins_api'](false, 'plugin_information', (object) ['slug' => 'uvu-softland-products']);
verify($information->download_link === $download && count($requests) === 1, 'Reutiliza la comprobación en el detalle de WordPress.');

$other_url = $release;
$other_url['assets'][0]['browser_download_url'] = 'https://example.com/' . basename($download);
$old_name = $release;
$old_name['assets'][0]['name'] = 'uvu-softland-products-0.2.12.zip';
foreach ([$other_url, $old_name, array_replace($release, ['draft' => true]), array_replace($release, ['prerelease' => true]),
    array_replace($release, ['assets' => []]), array_replace($release, ['tag_name' => 'v0.2.12-beta.1'])] as $invalid) {
    $cache = [];
    $response = ['code' => 200, 'body' => $invalid];
    verify($check(false, $metadata, $file) === false, 'Omite borradores, versiones de prueba o archivos de otras fuentes.');
}
$cache = [];
$response = new WP_Error();
verify($check(false, $metadata, $file) === false, 'La pantalla sigue disponible si GitHub falla.');

echo "Actualizador y selección del ZIP verificados.\n";
