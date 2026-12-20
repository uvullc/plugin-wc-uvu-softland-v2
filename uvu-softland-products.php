<?php
/**
 * Plugin Name: UVU Softland para WooCommerce
 * Description: Configuración de productos y consulta del historial de sincronización de UVU.
 * Version: 0.1.1
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/includes/class-uvu-products-api.php';
require_once __DIR__ . '/includes/class-uvu-products-admin.php';

UVU_Products_Admin::register();
