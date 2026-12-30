<?php
/**
 * v1.0.2 unsupported-WooCommerce gate test.
 * Forges WC_VERSION to 10.4.3 before WordPress loads so the plugin runs its
 * unsupported-version paths against the real WordPress/WooCommerce test install.
 * Run on a freshly installed test DB:
 *   php -d extension=pdo_sqlite -d extension=sqlite3 sito-v102-unsupported-test.php
 */
ini_set( 'memory_limit', '512M' );
define( 'WC_VERSION', '10.4.3' );
require __DIR__ . '/wp-load.php';
if ( ! class_exists( 'WC_Admin_Meta_Boxes' ) ) {
	require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-meta-boxes.php';
}
wp_set_current_user( 1 );

$GLOBALS['u'] = array( 'pass' => 0, 'fail' => 0, 'fails' => array() );
function u_ok( $cond, $label ) {
	if ( $cond ) { $GLOBALS['u']['pass']++; } else { $GLOBALS['u']['fail']++; $GLOBALS['u']['fails'][] = $label; echo "FAIL: {$label}\n"; }
}
function u_eq( $actual, $expected, $label ) {
	u_ok( $actual === $expected, $label . ' (expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) . ')' );
}
function u_cat( $name ) {
	$term = wp_insert_term( 'U102 ' . $name . ' ' . wp_generate_password( 5, false ), 'product_cat' );
	return (int) $term['term_id'];
}
function u_simple( $name, $cats ) {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_regular_price( '100' );
	$p->set_sale_price( '70' );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function u_ts( $product, $which ) {
	$d = 'from' === $which ? $product->get_date_on_sale_from( 'edit' ) : $product->get_date_on_sale_to( 'edit' );
	return $d ? (int) $d->getTimestamp() : 0;
}

echo "== U1 unsupported WooCommerce version gate ==\n";
u_eq( WC_VERSION, '10.4.3', 'U1 forged test WooCommerce version active' );
u_ok( ! SITO_Lifecycle::wc_supported(), 'U1 wc_supported() false on WooCommerce 10.4.3' );
u_ok( version_compare( WC_VERSION, SITO_Lifecycle::MIN_WC, '<' ), 'U1 test version below declared minimum' );

ob_start();
sito_unsupported_woocommerce_notice();
$notice = ob_get_clean();
u_ok( false !== strpos( $notice, '10.5.0' ) && false !== strpos( $notice, '10.4.3' ), 'U1 admin notice names minimum and installed versions' );
u_ok( false !== strpos( $notice, 'notice-error' ), 'U1 admin notice is an error notice' );

$alpha = u_cat( 'Alpha' );
$gamma = u_cat( 'Gamma' );
$now   = time();
$p1    = u_simple( 'U102 blocked apply', array( $alpha ) );
$res   = SITO_Lifecycle::apply_offer( $p1, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
u_ok( is_wp_error( $res ) && 'sito_wc_version' === $res->get_error_code(), 'U1 apply_offer blocked with WP_Error' );
$w1 = wc_get_product( $p1 );
u_ok( null === $w1->get_date_on_sale_from( 'edit' ) && null === $w1->get_date_on_sale_to( 'edit' ), 'U1 blocked apply leaves native sale dates untouched' );
u_ok( null === SITO_Offer::get_raw( $p1 ) && ! in_array( $gamma, array_map( 'intval', $w1->get_category_ids() ), true ), 'U1 blocked apply leaves no config or promo category' );
$pending = 0;
foreach ( as_get_scheduled_actions( array( 'hook' => SITO_Lifecycle::HOOK_EXPIRE, 'status' => 'pending', 'per_page' => -1 ) ) as $action ) {
	$args = $action->get_args();
	if ( (int) ( $args[0] ?? 0 ) === $p1 ) { $pending++; }
}
u_eq( 0, $pending, 'U1 blocked apply schedules no expiry job' );

// Pre-existing manual/legacy offer state must be left untouched by hooks on unsupported versions.
$p2 = u_simple( 'U102 existing untouched', array( $alpha, $gamma ) );
$s2 = $now - 1800;
$e2 = $now + 3600;
update_post_meta( $p2, SITO_Offer::META_START, $s2 );
update_post_meta( $p2, SITO_Offer::META_END, $e2 );
update_post_meta( $p2, SITO_Offer::META_CATEGORY, $gamma );
update_post_meta( $p2, SITO_Lifecycle::META_ASSIGNED, array( $gamma ) );
update_post_meta( $p2, SITO_Lifecycle::META_SCHEDULE, array( 'from' => $s2, 'to' => $e2 ) );
$pobj = wc_get_product( $p2 );
$pobj->set_date_on_sale_from( SITO_Offer::wc_date( $s2 ) );
$pobj->set_date_on_sale_to( SITO_Offer::wc_date( $e2 ) );
$pobj->save();
$before = array(
	'raw'  => SITO_Offer::get_raw( $p2 ),
	'cats' => array_values( array_map( 'intval', wc_get_product( $p2 )->get_category_ids() ) ),
	'from' => u_ts( wc_get_product( $p2 ), 'from' ),
	'to'   => u_ts( wc_get_product( $p2 ), 'to' ),
);
SITO_Lifecycle::handle_start( $p2 );
SITO_Lifecycle::handle_expire( $p2 );
SITO_Lifecycle::reconcile_product( $p2, 'u_test' );
$after = array(
	'raw'  => SITO_Offer::get_raw( $p2 ),
	'cats' => array_values( array_map( 'intval', wc_get_product( $p2 )->get_category_ids() ) ),
	'from' => u_ts( wc_get_product( $p2 ), 'from' ),
	'to'   => u_ts( wc_get_product( $p2 ), 'to' ),
);
u_eq( $after, $before, 'U1 hooks leave existing offer state untouched on unsupported version' );
u_ok( metadata_exists( 'post', $p2, SITO_Lifecycle::META_SCHEDULE ), 'U1 existing ownership meta untouched' );

$errors_before = WC_Admin_Meta_Boxes::$meta_box_errors;
WC_Admin_Meta_Boxes::$meta_box_errors = array();
$_POST = array(
	'sito_offer_nonce'    => wp_create_nonce( 'sito_save_offer' ),
	'sito_offer_start'    => SITO_Offer::format_local( $now + 3600 ),
	'sito_offer_end'      => SITO_Offer::format_local( $now + 7200 ),
	'sito_offer_category' => (string) $gamma,
);
SITO_Admin::save( $p2 );
$admin_errors = WC_Admin_Meta_Boxes::$meta_box_errors;
WC_Admin_Meta_Boxes::$meta_box_errors = $errors_before;
$found_version_error = false;
foreach ( $admin_errors as $message ) {
	if ( false !== strpos( $message, '10.5.0' ) ) {
		$found_version_error = true;
	}
}
u_ok( $found_version_error, 'U1 admin save blocked with minimum-version error' );
u_eq( (int) get_post_meta( $p2, SITO_Offer::META_START, true ), $s2, 'U1 blocked admin save does not overwrite stored offer' );

delete_option( SITO_Lifecycle::VERSION_OPTION );
SITO_Lifecycle::maybe_upgrade();
u_ok( false === get_option( SITO_Lifecycle::VERSION_OPTION ), 'U1 maybe_upgrade does not run reconciliation/version bump while unsupported' );

echo "\nRESULT pass={$GLOBALS['u']['pass']} fail={$GLOBALS['u']['fail']}\n";
if ( $GLOBALS['u']['fail'] > 0 ) {
	echo "FAILURES:\n" . implode( "\n", $GLOBALS['u']['fails'] ) . "\n";
	exit( 1 );
}
