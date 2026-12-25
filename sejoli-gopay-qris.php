<?php
/**
 * Plugin Name: Sejoli - Gopay QRIS Payment
 * Plugin URI:  https://solusiwp.web.id/item/sejoli-gopay-qris-payment
 * Description: Payment gateway Sejoli menggunakan Gopay QRIS dengan support webhook signature verification.
 * Version:     1.0.2
 * Requires PHP: 7.2.1
 * Author:      SolusiWP
 * Author URI:  https://solusiwp.web.id
 * License:     GPL2
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: sejoli-gopay-qris-payment
 * Domain Path: /languages
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
    die;
}

define( 'SEJOLI_GOPAY_QRIS_VERSION', '1.0.2' );
define( 'SEJOLI_GOPAY_QRIS_DIR',     plugin_dir_path( __FILE__ ) );
define( 'SEJOLI_GOPAY_QRIS_URL',     plugin_dir_url( __FILE__ ) );

/**
 * Register Gopay QRIS payment gateway with Sejoli
 * Hooked via filter sejoli/payment/available-libraries
 */
add_filter( 'sejoli/payment/available-libraries', function( array $libraries ) {

    require_once SEJOLI_GOPAY_QRIS_DIR . 'class-sejoli-gopay-qris.php';

    $libraries['gopay-qris'] = new \SejoliGopayQris();

    return $libraries;
});
