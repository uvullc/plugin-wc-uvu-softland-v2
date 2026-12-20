<?php
/**
 * Plugin Name: UVU Softland para WooCommerce
 * Description: Sincronización de productos y vinculación de clientes WooCommerce con Softland.
 * Version: 0.2.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/includes/class-uvu-products-api.php';
require_once __DIR__ . '/includes/class-uvu-products-admin.php';
require_once __DIR__ . '/includes/class-uvu-customers.php';
require_once __DIR__ . '/includes/class-uvu-customers-admin.php';

UVU_Products_Admin::register();
UVU_Customers::register();
