<?php
/**
 * Plugin Name: GPT Sales Tax Calculation
 * Description: Replaces WooCommerce automated tax with GPT-based sales tax calculation for US, Canada, and Mexico.
 * Version: 0.1.0
 * Author: Motiveggies
 * Requires Plugins: woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'GPT_STC_VERSION', '0.1.0' );
define( 'GPT_STC_PLUGIN_FILE', __FILE__ );
define( 'GPT_STC_PLUGIN_PATH', plugin_dir_path( __FILE__ ) );
define( 'GPT_STC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once GPT_STC_PLUGIN_PATH . 'includes/class-gptstc-settings.php';
require_once GPT_STC_PLUGIN_PATH . 'includes/class-gptstc-api-client.php';
require_once GPT_STC_PLUGIN_PATH . 'includes/class-gptstc-admin-notices.php';
require_once GPT_STC_PLUGIN_PATH . 'includes/class-gptstc-tax-provider.php';

/**
 * Primary plugin bootstrap.
 */
class GPT_STC_Plugin {
	/**
	 * Init hooks.
	 */
	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'woocommerce_missing_notice' ) );
			return;
		}

		GPT_STC_Admin_Notices::init();
		GPT_STC_Settings::init();
		GPT_STC_Tax_Provider::init();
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
			esc_html__( 'GPT Sales Tax Calculation requires WooCommerce to be active.', 'gpt-sales-tax-calculation' )
		);
	}
}

add_action( 'plugins_loaded', array( 'GPT_STC_Plugin', 'init' ) );
