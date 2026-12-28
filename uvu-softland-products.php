<?php
/**
 * Plugin Name: UVU Softland para WooCommerce
 * Description: Sincronización de productos, clientes y pedidos de WooCommerce con Softland.
 * Version: 1.0.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Update URI: https://github.com/uvullc/plugin-wc-uvu-softland-v2
 */

defined('ABSPATH') || exit;

define('UVU_SOFTLAND_VERSION', get_file_data(__FILE__, ['version' => 'Version'])['version']);

require_once __DIR__ . '/includes/class-uvu-products-api.php';
require_once __DIR__ . '/includes/class-uvu-products-admin.php';
require_once __DIR__ . '/includes/class-uvu-customers.php';
require_once __DIR__ . '/includes/class-uvu-customers-admin.php';
require_once __DIR__ . '/includes/class-uvu-plugin-updates.php';
require_once __DIR__ . '/includes/class-uvu-sales.php';
require_once __DIR__ . '/includes/class-uvu-checkout-document.php';

UVU_Products_Admin::register();
UVU_Customers::register();
UVU_Sales::register();
UVU_Checkout_Document::register();
UVU_Plugin_Updates::register(__FILE__);
