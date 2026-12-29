<?php
// One-off local test installer. Run from CLI.
define( 'WP_INSTALLING', true );
$_SERVER['HTTP_HOST']   = 'localhost:8099';
$_SERVER['REQUEST_URI'] = '/';
require __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';

if ( ! is_blog_installed() ) {
	$result = wp_install( 'Sito Test Shop', 'admin', 'admin@example.com', true, '', 'admin123' );
	echo "installed user={$result['user_id']}\n";
} else {
	echo "already installed\n";
}

update_option( 'timezone_string', 'Asia/Tehran' );
update_option( 'permalink_structure', '/%postname%/' );
update_option( 'woocommerce_currency', 'USD' );
update_option( 'woocommerce_calc_taxes', 'no' );

foreach ( array( 'sqlite-database-integration/load.php', 'woocommerce/woocommerce.php', 'sibit-timed-offers/sibit-timed-offers.php' ) as $plugin ) {
	if ( ! is_plugin_active( $plugin ) ) {
		$r = activate_plugin( $plugin );
		echo 'activate ' . $plugin . ': ' . ( is_wp_error( $r ) ? $r->get_error_message() : 'ok' ) . "\n";
	}
}
echo 'timezone=' . wp_timezone_string() . ' now=' . wp_date( 'c' ) . "\n";
echo 'WC=' . ( defined( 'WC_VERSION' ) ? WC_VERSION : 'none' ) . ' AS=' . ( class_exists( 'ActionScheduler' ) ? 'yes' : 'no' ) . "\n";
echo 'SITO=' . ( class_exists( 'SITO_Offer' ) ? 'yes' : 'no' ) . ' admin=' . ( class_exists( 'SITO_Admin' ) ? 'yes' : 'no' ) . "\n";
