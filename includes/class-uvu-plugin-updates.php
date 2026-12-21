<?php

defined('ABSPATH') || exit;

final class UVU_Plugin_Updates {
    private const REPOSITORY = 'uvullc/plugin-wc-uvu-softland-v2';
    private const UPDATE_URI = 'https://github.com/' . self::REPOSITORY;
    private const SLUG = 'uvu-softland-products';
    private const ARCHIVE_PREFIX = 'uvu-integracion-softland-woocommerce-';
    private const CACHE_KEY = 'uvu_softland_github_release';

    public static function register(string $main_file): void {
        $plugin = plugin_basename($main_file);
        add_filter('update_plugins_github.com', static function ($update, array $data, string $file) use ($plugin) {
            if ($file !== $plugin || ($data['UpdateURI'] ?? '') !== self::UPDATE_URI) return $update;
            return self::latest() ?? $update;
        }, 10, 3);

        add_filter('plugins_api', static function ($result, string $action, $args) use ($main_file) {
            if ($action !== 'plugin_information' || ($args->slug ?? '') !== self::SLUG || $result !== false) return $result;
            $release = self::latest();
            if (!$release) return $result;
            $headers = get_file_data($main_file, ['name' => 'Plugin Name', 'description' => 'Description']);
            return (object) [
                'name' => $headers['name'],
                'slug' => self::SLUG,
                'version' => $release['version'],
                'homepage' => self::UPDATE_URI,
                'download_link' => $release['package'],
                'sections' => [
                    'description' => esc_html($headers['description']),
                    'changelog' => '<p><a href="' . esc_url($release['url']) . '">Ver notas de la versión en GitHub</a></p>',
                ],
            ];
        }, 10, 3);
    }

    private static function latest(): ?array {
        $cached = get_site_transient(self::CACHE_KEY);
        if (is_array($cached)) return $cached ?: null;

        $response = wp_safe_remote_get('https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest', [
            'timeout' => 5,
            'redirection' => 0,
            'limit_response_size' => 262144,
            'user-agent' => 'UVU-Softland-WooCommerce',
            'headers' => ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2026-03-10'],
        ]);
        $release = null;
        if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($data)) $release = self::release_package($data);
        }
        set_site_transient(self::CACHE_KEY, $release ?? [], ($release ? 15 : 5) * MINUTE_IN_SECONDS);
        return $release;
    }

    private static function release_package(array $data): ?array {
        $tag = $data['tag_name'] ?? null;
        if (($data['draft'] ?? null) !== false || ($data['prerelease'] ?? null) !== false || !is_string($tag)
            || !preg_match('/\Av(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\z/', $tag)
            || !is_array($data['assets'] ?? null)) return null;

        $version = substr($tag, 1);
        $filename = self::ARCHIVE_PREFIX . $version . '.zip';
        $package = self::UPDATE_URI . '/releases/download/' . $tag . '/' . $filename;
        foreach ($data['assets'] as $asset) {
            if (($asset['name'] ?? null) === $filename && ($asset['state'] ?? null) === 'uploaded'
                && ($asset['browser_download_url'] ?? null) === $package && ($asset['size'] ?? 0) > 0) {
                return [
                    'id' => self::UPDATE_URI,
                    'slug' => self::SLUG,
                    'version' => $version,
                    'url' => self::UPDATE_URI . '/releases/tag/' . $tag,
                    'package' => $package,
                ];
            }
        }
        return null;
    }
}
