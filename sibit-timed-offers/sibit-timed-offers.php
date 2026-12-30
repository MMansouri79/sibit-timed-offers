<?php
/**
 * Plugin Name: Sibit Timed Offers
 * Description: Lightweight scheduled offers for WooCommerce built on native sale prices and sale schedules, with an Elementor countdown widget.
 * Version: 1.0.4
 * Author: Sibit
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 10.5
 * WC tested up to: 11.4.1
 * Text Domain: sibit-timed-offers
 *
 * @package SibitTimedOffers
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SITO_VERSION', '1.0.4' );
define( 'SITO_FILE', __FILE__ );
define( 'SITO_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITO_URL', plugin_dir_url( __FILE__ ) );

require_once SITO_DIR . 'includes/class-sito-jalali.php';
require_once SITO_DIR . 'includes/class-sito-offer.php';
require_once SITO_DIR . 'includes/class-sito-lifecycle.php';

/**
 * Load integrations once all plugins are available.
 */
function sito_bootstrap() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'sito_missing_woocommerce_notice' );
		return;
	}

	require_once SITO_DIR . 'includes/class-sito-admin.php';
	require_once SITO_DIR . 'includes/class-sito-frontend.php';

	SITO_Lifecycle::init();
	SITO_Admin::init();
	SITO_Frontend::init();
	add_action( 'admin_notices', 'sito_unsupported_woocommerce_notice' );

	if ( did_action( 'elementor/loaded' ) ) {
		sito_init_elementor();
	}
}
add_action( 'plugins_loaded', 'sito_bootstrap', 20 );
add_action( 'elementor/loaded', 'sito_init_elementor' );

// The plugin only reads/writes product posts and postmeta; it never accesses orders.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

/**
 * Load the Elementor integration once Elementor is available.
 *
 * The widget class extends Elementor\Widget_Base, which Elementor only loads when
 * its widgets manager starts on `init`. The class file is therefore required later,
 * from SITO_Elementor::register_widgets(), not here.
 */
function sito_init_elementor() {
	if ( class_exists( 'SITO_Elementor' ) || ! class_exists( 'WooCommerce' ) || ! did_action( 'elementor/loaded' ) ) {
		return;
	}
	require_once SITO_DIR . 'includes/class-sito-controls.php';
	require_once SITO_DIR . 'includes/class-sito-elementor.php';
	SITO_Elementor::init();
}

/**
 * Admin notice shown when WooCommerce is not active.
 */
function sito_missing_woocommerce_notice() {
	if ( current_user_can( 'activate_plugins' ) ) {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Sibit Timed Offers requires WooCommerce to be installed and active.', 'sibit-timed-offers' ) . '</p></div>';
	}
}

/**
 * Admin notice shown when the active WooCommerce version is older than supported.
 */
function sito_unsupported_woocommerce_notice() {
	if ( ! class_exists( 'WooCommerce' ) || SITO_Lifecycle::wc_supported() || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>' . esc_html(
		sprintf(
			/* translators: 1: installed WooCommerce version, 2: minimum supported version */
			__( 'Sibit Timed Offers requires WooCommerce %2$s or newer. You are running WooCommerce %1$s. Timed offers are disabled until WooCommerce is updated; existing offers are left untouched.', 'sibit-timed-offers' ),
			defined( 'WC_VERSION' ) ? WC_VERSION : __( 'unknown', 'sibit-timed-offers' ),
			SITO_Lifecycle::MIN_WC
		)
	) . '</p></div>';
}

register_activation_hook(
	__FILE__,
	function () {
		if ( class_exists( 'SITO_Lifecycle' ) ) {
			SITO_Lifecycle::activate();
		}
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		if ( class_exists( 'SITO_Lifecycle' ) ) {
			SITO_Lifecycle::deactivate();
		}
	}
);
