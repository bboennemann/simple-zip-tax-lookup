<?php
/**
 * Plugin Name: Zip-Tax Sales Tax for WooCommerce
 * Description: Replaces WooCommerce automated tax with Zip-Tax lookup for U.S. addresses.
 * Version: 0.1.0
 * Author: Motiveggies
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ZIPTAX_VERSION', '0.1.0' );
define( 'ZIPTAX_PLUGIN_FILE', __FILE__ );
define( 'ZIPTAX_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'ZIPTAX_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once ZIPTAX_PLUGIN_PATH . 'includes/class-ziptax-settings.php';
require_once ZIPTAX_PLUGIN_PATH . 'includes/class-ziptax-api-client.php';
require_once ZIPTAX_PLUGIN_PATH . 'includes/class-ziptax-admin-notices.php';
require_once ZIPTAX_PLUGIN_PATH . 'includes/class-ziptax-tax-provider.php';

/**
 * Primary plugin bootstrap.
 */
class ZipTax_Plugin {
	/**
	 * Init hooks.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'woocommerce_missing_notice' ) );
			return;
		}

		ZipTax_Admin_Notices::init();
		ZipTax_Settings::init();
		ZipTax_Tax_Provider::init();
	}

	/**
	 * Render notice when WooCommerce is not active.
	 */
	public static function woocommerce_missing_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Zip-Tax Sales Tax requires WooCommerce to be active.', 'ziptax-sales-tax' )
		);
	}
}

add_action( 'plugins_loaded', array( 'ZipTax_Plugin', 'init' ) );
