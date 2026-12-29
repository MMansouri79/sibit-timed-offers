<?php
/**
 * v1.0.1 regression tests for Sibit Timed Offers (real WordPress + WooCommerce + Action Scheduler).
 * Run on a freshly installed test DB:
 *   php -d extension=pdo_sqlite -d extension=sqlite3 sito-regression-tests.php
 */
ini_set( 'memory_limit', '512M' );
require __DIR__ . '/wp-load.php';
if ( ! class_exists( 'WC_Admin_Meta_Boxes' ) ) {
	require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-meta-boxes.php';
}
wp_set_current_user( 1 );
add_filter( 'action_scheduler_queue_runner_time_limit', function () { return 600; } );

$GLOBALS['sito_r'] = array( 'pass' => 0, 'fail' => 0, 'fails' => array() );
$GLOBALS['r_events'] = array();
$GLOBALS['r_rocket'] = array();
$GLOBALS['r_sched_fail'] = array();
if ( ! function_exists( 'rocket_clean_post' ) ) {
	function rocket_clean_post( $post_id ) { $GLOBALS['r_rocket'][] = (int) $post_id; }
}
add_action( 'sito_offer_invalidated', function ( $id, $reason ) { $GLOBALS['r_events'][] = array( (int) $id, $reason ); }, 10, 2 );
add_action( 'sito_offer_schedule_failed', function ( $id, $errors ) { $GLOBALS['r_sched_fail'][] = array( (int) $id, $errors ); }, 10, 2 );

function r_ok( $cond, $label ) {
	if ( $cond ) { $GLOBALS['sito_r']['pass']++; } else { $GLOBALS['sito_r']['fail']++; $GLOBALS['sito_r']['fails'][] = $label; echo "FAIL: {$label}\n"; }
}
function r_eq( $actual, $expected, $label ) {
	r_ok( $actual === $expected, $label . ' (expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) . ')' );
}
function r_price( $actual, $expected, $label ) {
	r_ok( abs( (float) $actual - (float) $expected ) < 0.001, $label . ' (expected ' . $expected . ', got ' . $actual . ')' );
}
function r_cat( $name ) {
	$term = wp_insert_term( 'Reg ' . $name . ' ' . wp_generate_password( 5, false ), 'product_cat' );
	return (int) $term['term_id'];
}
function r_simple( $name, $regular, $sale = '', $cats = array() ) {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_regular_price( (string) $regular );
	$p->set_sale_price( '' === $sale ? '' : (string) $sale );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function r_variable( $name, $cats = array() ) {
	$p = new WC_Product_Variable();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function r_variation( $parent, $regular, $sale = '' ) {
	$v = new WC_Product_Variation();
	$v->set_parent_id( $parent );
	$v->set_status( 'publish' );
	$v->set_regular_price( (string) $regular );
	$v->set_sale_price( '' === $sale ? '' : (string) $sale );
	return (int) $v->save();
}
function r_native( $id, $from, $to ) {
	$p = wc_get_product( $id );
	$p->set_date_on_sale_from( $from ? SITO_Offer::wc_date( $from ) : null );
	$p->set_date_on_sale_to( $to ? SITO_Offer::wc_date( $to ) : null );
	$p->save();
}
function r_ts( $product, $which ) {
	$d = 'from' === $which ? $product->get_date_on_sale_from( 'edit' ) : $product->get_date_on_sale_to( 'edit' );
	return $d ? (int) $d->getTimestamp() : 0;
}
function r_fresh( $id ) {
	wc_delete_product_transients( $id );
	$p = wc_get_product( $id );
	if ( $p && $p->is_type( 'variable' ) ) {
		WC_Product_Variable::sync( $id );
		$p = wc_get_product( $id );
	}
	return $p;
}
function r_cats( $id ) {
	return array_values( array_map( 'intval', wc_get_product( $id )->get_category_ids() ) );
}
function r_has_cat( $id, $cat ) {
	return in_array( (int) $cat, r_cats( $id ), true );
}
function r_pending( $hook, $pid ) {
	$count = 0;
	foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ) ) as $action ) {
		$args = $action->get_args();
		if ( (int) ( $args[0] ?? 0 ) === (int) $pid ) { $count++; }
	}
	return $count;
}
function r_pending_total( $pid ) {
	return r_pending( SITO_Lifecycle::HOOK_START, $pid ) + r_pending( SITO_Lifecycle::HOOK_EXPIRE, $pid );
}
function r_widget( $pid, $edit = false ) {
	$GLOBALS['product'] = wc_get_product( $pid );
	SITO_Frontend::flush_cache();
	return SITO_Frontend::widget_times( $edit );
}
function r_loop( $pid, $hook = 'woocommerce_after_shop_loop_item' ) {
	$prev = $GLOBALS['product'] ?? null;
	$GLOBALS['product'] = wc_get_product( $pid );
	ob_start();
	do_action( $hook );
	$out = ob_get_clean();
	$GLOBALS['product'] = $prev;
	return $out;
}
function r_card( $pid ) {
	$prev = $GLOBALS['product'] ?? null;
	$GLOBALS['product'] = wc_get_product( $pid );
	ob_start();
	do_action( 'woocommerce_before_shop_loop_item' );
	do_action( 'woocommerce_before_shop_loop_item_title' );
	do_action( 'woocommerce_after_shop_loop_item_title' );
	do_action( 'woocommerce_after_shop_loop_item' );
	$out = ob_get_clean();
	$GLOBALS['product'] = $prev;
	return $out;
}
function r_admin_save( $pid, $fields ) {
	$_POST = $fields;
	$_POST['sito_offer_nonce'] = wp_create_nonce( 'sito_save_offer' );
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	SITO_Admin::save( $pid );
	return WC_Admin_Meta_Boxes::$meta_box_errors;
}
function r_fields( $start_ts, $end_ts, $cat, $clear = false ) {
	$f = array(
		'sito_offer_start'    => SITO_Offer::format_local( $start_ts ),
		'sito_offer_end'      => SITO_Offer::format_local( $end_ts ),
		'sito_offer_category' => (string) $cat,
	);
	if ( $clear ) { $f['sito_offer_clear'] = '1'; }
	return $f;
}
function r_reasons( $id ) {
	$out = array();
	foreach ( $GLOBALS['r_events'] as $event ) {
		if ( $event[0] === (int) $id ) { $out[] = $event[1]; }
	}
	return $out;
}

$alpha  = r_cat( 'Alpha' );
$beta   = r_cat( 'Beta' );
$gamma  = r_cat( 'Gamma' );
$now    = time();

echo "== R1 ordinary sale products unaffected ==\n";
$r1 = r_simple( 'R ordinary', 100, 80, array( $alpha ) );
$w  = r_fresh( $r1 );
r_price( $w->get_price(), 80, 'ordinary sale price' );
r_ok( $w->is_on_sale(), 'ordinary sale on sale' );
r_ok( null === SITO_Offer::get_raw( $r1 ) && ! metadata_exists( 'post', $r1, SITO_Lifecycle::META_SCHEDULE ), 'ordinary sale has no offer/ownership meta' );
r_ok( false === strpos( r_card( $r1 ), 'data-sito-countdown' ), 'ordinary sale card has no countdown' );
r_ok( null === r_widget( $r1 ), 'ordinary sale widget hidden' );

echo "== R2 independent simple sale schedule preserved ==\n";
$r2 = r_simple( 'R independent schedule', 100, 80, array( $alpha ) );
$f2 = $now + 5000; $t2 = $now + 9000;
r_native( $r2, $f2, $t2 );
$res = SITO_Lifecycle::apply_offer( $r2, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
r_ok( is_wp_error( $res ), 'apply_offer rejects conflicting simple schedule' );
$w = r_fresh( $r2 );
r_eq( r_ts( $w, 'from' ), $f2, 'independent from date preserved' );
r_eq( r_ts( $w, 'to' ), $t2, 'independent to date preserved' );
r_ok( null === SITO_Offer::get_raw( $r2 ) && ! metadata_exists( 'post', $r2, SITO_Lifecycle::META_SCHEDULE ), 'no offer/ownership meta written on conflict' );
r_ok( ! r_has_cat( $r2, $gamma ) && r_pending_total( $r2 ) === 0, 'no category or jobs on conflict' );
$errs = r_admin_save( $r2, r_fields( $now - 30, $now + 3600, $gamma ) );
r_ok( count( $errs ) > 0, 'admin save surfaces simple schedule conflict' );
$w = r_fresh( $r2 );
r_eq( array( r_ts( $w, 'from' ), r_ts( $w, 'to' ) ), array( $f2, $t2 ), 'admin rejected conflict leaves native schedule intact' );
r_ok( null === SITO_Offer::get_raw( $r2 ), 'admin rejected conflict saves no offer meta' );
SITO_Lifecycle::apply_offer( $r2, null, null );
$w = r_fresh( $r2 );
r_eq( array( r_ts( $w, 'from' ), r_ts( $w, 'to' ) ), array( $f2, $t2 ), 'clearing without ownership never removes independent dates' );

echo "== R3 expired offer cannot overwrite new ordinary discount; v1.0.0 stale meta ==\n";
$r3 = r_simple( 'R expired stale', 100, 55, array( $alpha ) );
$r3s = SITO_Offer::parse_local( SITO_Offer::format_local( $now - 7200 ) );
$r3e = SITO_Offer::parse_local( SITO_Offer::format_local( $now - 60 ) );
update_post_meta( $r3, SITO_Offer::META_START, $r3s );
update_post_meta( $r3, SITO_Offer::META_END, $r3e );
update_post_meta( $r3, SITO_Offer::META_CATEGORY, $gamma );
$errs = r_admin_save( $r3, r_fields( $r3s, $r3e, $gamma ) );
r_ok( 0 === count( $errs ), 'v1.0.0 expired metadata unchanged save produces no error' );
r_ok( null === SITO_Offer::get_raw( $r3 ) && ! metadata_exists( 'post', $r3, SITO_Offer::META_START ), 'expired config meta cleaned on ordinary save' );
$w = r_fresh( $r3 );
r_price( $w->get_price(), 55, 'new ordinary discount price preserved after expired cleanup' );
r_ok( $w->is_on_sale() && null === $w->get_date_on_sale_from( 'edit' ), 'new ordinary discount stays non-scheduled and active' );
r_ok( ! r_has_cat( $r3, $gamma ), 'expired offer category not assigned' );

// Real expired plugin-owned schedule: the old sale price must not become an ordinary discount.
$r3b = r_simple( 'R expired owned', 100, 65, array( $alpha ) );
// An expired plugin-owned offer still carrying its ownership meta and past native dates.
$r3bs = SITO_Offer::parse_local( SITO_Offer::format_local( $now - 600 ) );
$r3be = SITO_Offer::parse_local( SITO_Offer::format_local( $now - 60 ) );
r_native( $r3b, $r3bs, $r3be );
update_post_meta( $r3b, SITO_Offer::META_START, $r3bs );
update_post_meta( $r3b, SITO_Offer::META_END, $r3be );
update_post_meta( $r3b, SITO_Offer::META_CATEGORY, $gamma );
update_post_meta( $r3b, SITO_Lifecycle::META_SCHEDULE, array( 'from' => $r3bs, 'to' => $r3be ) );
$errs = r_admin_save( $r3b, r_fields( $r3bs, $r3be, $gamma ) );
r_ok( 0 === count( $errs ), 'expired owned form save produces no error' );
r_ok( null === SITO_Offer::get_raw( $r3b ) && ! metadata_exists( 'post', $r3b, SITO_Lifecycle::META_SCHEDULE ), 'expired owned metadata cleaned' );
$w = r_fresh( $r3b );
r_price( $w->get_price(), 100, 'expired owned sale stays inactive (not turned into ordinary discount)' );
r_ok( ! $w->is_on_sale() && ! r_has_cat( $r3b, $gamma ), 'expired owned product not on sale and category removed' );

// Real admin save order: WooCommerce saves the product (reconciliation cleans the
// expired offer) before the plugin's admin save callback runs with the legacy form.
$r3d = r_simple( 'R v100 expired admin order', 100, 58, array( $alpha ) );
$r3ds = SITO_Offer::parse_local( SITO_Offer::format_local( $now - 900 ) );
$r3de = SITO_Offer::parse_local( SITO_Offer::format_local( $now - 120 ) );
r_native( $r3d, $r3ds, $r3de );
update_post_meta( $r3d, SITO_Offer::META_START, $r3ds );
update_post_meta( $r3d, SITO_Offer::META_END, $r3de );
update_post_meta( $r3d, SITO_Offer::META_CATEGORY, $gamma );
$wd = wc_get_product( $r3d ); $wd->save(); // Fires woocommerce_update_product reconciliation.
r_ok( null === SITO_Offer::get_raw( $r3d ), 'reconciliation cleans expired v1.0.0 offer before admin callback' );
$errs = r_admin_save( $r3d, r_fields( $r3ds, $r3de, $gamma ) );
r_ok( 0 === count( $errs ), 'unchanged expired legacy admin form produces no error after product save cleanup' );
$wd = r_fresh( $r3d );
r_price( $wd->get_price(), 100, 'expired v1.0.0 admin save leaves past-scheduled sale inactive' );
r_ok( null === SITO_Offer::get_raw( $r3d ) && ! metadata_exists( 'post', $r3d, SITO_Lifecycle::META_SCHEDULE ), 'expired v1.0.0 admin save leaves no config or ownership meta' );

// REST/CRUD save path after expiry with a brand new ordinary discount.
$r3c = r_simple( 'R expired then crud discount', 100, 60, array( $alpha ) );
$t3c = time();
$res3c = SITO_Lifecycle::apply_offer( $r3c, array( 'start' => $t3c - 30, 'end' => $t3c + 2, 'category' => $gamma ), null );
r_ok( ! is_wp_error( $res3c ) && r_has_cat( $r3c, $gamma ), 'precondition: short-lived offer active' );
sleep( 3 );
$wc = wc_get_product( $r3c );
$wc->set_sale_price( '45' );
$wc->set_date_on_sale_from( null );
$wc->set_date_on_sale_to( null );
$wc->save(); // fires woocommerce_update_product -> reconciliation cleans the expired offer.
$w = r_fresh( $r3c );
r_ok( null === SITO_Offer::get_raw( $r3c ), 'expired config cleaned by ordinary product save hook' );
r_price( $w->get_price(), 45, 'ordinary discount created after expiry preserved on CRUD save' );
r_ok( $w->is_on_sale() && ! r_has_cat( $r3c, $gamma ), 'ordinary discount active and no stale offer category' );

echo "== R4 plugin-owned schedules vs manually modified schedules ==\n";
$r4 = r_simple( 'R manual schedule', 100, 70, array( $alpha ) );
$s4 = $now - 30; $e4 = $now + 3600;
SITO_Lifecycle::apply_offer( $r4, array( 'start' => $s4, 'end' => $e4, 'category' => $gamma ), null );
r_ok( r_has_cat( $r4, $gamma ) && metadata_exists( 'post', $r4, SITO_Lifecycle::META_SCHEDULE ), 'precondition: owned active offer' );
$mf = $now + 5000; $mt = $now + 9000;
r_native( $r4, $mf, $mt ); // Fires reconciliation hook.
r_ok( ! metadata_exists( 'post', $r4, SITO_Lifecycle::META_SCHEDULE ), 'stale ownership meta dropped after manual native change' );
$w = r_fresh( $r4 );
r_eq( array( r_ts( $w, 'from' ), r_ts( $w, 'to' ) ), array( $mf, $mt ), 'manual native schedule preserved' );
r_ok( ! r_has_cat( $r4, $gamma ), 'manual schedule change removes plugin-owned category' );
r_ok( null === r_widget( $r4 ), 'manual schedule change hides countdown' );
SITO_Lifecycle::apply_offer( $r4, null, null );
$w = r_fresh( $r4 );
r_eq( array( r_ts( $w, 'from' ), r_ts( $w, 'to' ) ), array( $mf, $mt ), 'cancel after manual change does not clear manual schedule' );
SITO_Lifecycle::apply_offer( $r4, null, null );

// Variation manual change.
$r4v = r_variable( 'R manual variation', array( $alpha ) );
$v4  = r_variation( $r4v, 100, 70 );
SITO_Lifecycle::apply_offer( $r4v, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
r_ok( r_has_cat( $r4v, $gamma ), 'precondition: variable active category' );
r_native( $v4, $mf, $mt );
$wv = r_fresh( $v4 );
r_eq( array( r_ts( $wv, 'from' ), r_ts( $wv, 'to' ) ), array( $mf, $mt ), 'manual variation schedule preserved' );
r_ok( ! metadata_exists( 'post', $v4, SITO_Lifecycle::META_APPLIED ) && ! metadata_exists( 'post', $v4, SITO_Lifecycle::META_SCHEDULE ), 'stale variation ownership removed' );
r_ok( ! r_has_cat( $r4v, $gamma ), 'no participating variation removes parent offer category' );
r_ok( null === r_widget( $r4v ), 'no participating variation hides parent countdown' );
SITO_Lifecycle::apply_offer( $r4v, null, null );
$wv = r_fresh( $v4 );
r_eq( r_ts( $wv, 'from' ), $mf, 'cancel keeps manually changed variation schedule' );

// Clearing a plugin-owned variation schedule is also a manual override and must not be rewritten.
$r4c = r_variable( 'R cleared variation schedule', array( $alpha ) );
$v4c = r_variation( $r4c, 100, 70 );
SITO_Lifecycle::apply_offer( $r4c, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
r_ok( r_has_cat( $r4c, $gamma ) && metadata_exists( 'post', $v4c, SITO_Lifecycle::META_SCHEDULE ), 'precondition: variation owned by active offer' );
r_native( $v4c, 0, 0 ); // Fires reconciliation hook.
$wv = r_fresh( $v4c );
r_ok( null === $wv->get_date_on_sale_from( 'edit' ) && null === $wv->get_date_on_sale_to( 'edit' ), 'manually cleared variation dates stay cleared' );
r_eq( (int) get_post_meta( $v4c, SITO_Lifecycle::META_RELEASED, true ), $r4c, 'cleared variation marked independent' );
r_ok( ! r_has_cat( $r4c, $gamma ) && null === r_widget( $r4c ), 'cleared variation excludes parent offer from category and countdown' );
$wp = wc_get_product( $r4c ); $wp->set_name( 'R cleared variation resave' ); $wp->save();
$wv = r_fresh( $v4c );
r_ok( null === $wv->get_date_on_sale_from( 'edit' ), 'later parent save does not reapply offer schedule to cleared variation' );
// Resaving the offer explicitly re-includes an eligible variation without a conflicting schedule.
SITO_Lifecycle::apply_offer( $r4c, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
$wv = r_fresh( $v4c );
r_eq( r_ts( $wv, 'to' ), $now + 3600, 'explicit offer resave re-includes eligible variation' );
SITO_Lifecycle::apply_offer( $r4c, null, null );

echo "== R5 standard archive card renders exactly one timer ==\n";
$r5 = r_simple( 'R card once', 100, 70, array( $alpha ) );
SITO_Lifecycle::apply_offer( $r5, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
$card = r_card( $r5 );
r_eq( 1, substr_count( $card, 'data-sito-countdown' ), 'all three loop hooks in one card render one countdown' );
r_ok( false === strpos( r_loop( $r5, 'woocommerce_before_shop_loop_item_title' ), 'data-sito-countdown' ), 'default before-title hook silent outside Archive context' );
r_ok( false === strpos( r_loop( $r5, 'woocommerce_after_shop_loop_item_title' ), 'data-sito-countdown' ), 'default after-title hook silent outside Archive context' );

echo "== R6 same product in multiple independent grids ==\n";
$two = r_card( $r5 ) . r_card( $r5 );
r_eq( 2, substr_count( $two, 'data-sito-countdown' ), 'same product renders in two independent cards/grids' );
$GLOBALS['product'] = wc_get_product( $r5 );
ob_start(); do_action( 'woocommerce_before_shop_loop_item' );
$g1 = SITO_Frontend::mark_widget_rendered( $r5 );
do_action( 'woocommerce_after_shop_loop_item' );
do_action( 'woocommerce_before_shop_loop_item' );
$g2 = SITO_Frontend::mark_widget_rendered( $r5 );
do_action( 'woocommerce_after_shop_loop_item' );
ob_end_clean();
r_ok( true === $g1 && true === $g2, 'widget renders in both cards for the same product' );
r_ok( true === SITO_Frontend::mark_widget_rendered( $r5 ), 'widget outside a card context (Loop Grid) is not suppressed' );
// Native hook still deduped against widget within each card.
$GLOBALS['product'] = wc_get_product( $r5 );
ob_start(); do_action( 'woocommerce_before_shop_loop_item' ); SITO_Frontend::mark_widget_rendered( $r5 );
$loop_inside = r_loop( $r5 );
do_action( 'woocommerce_after_shop_loop_item' );
ob_end_clean();
r_ok( false === strpos( $loop_inside, 'data-sito-countdown' ), 'native loop hook suppressed when widget rendered in same card' );

echo "== R7 variable offer with zero eligible variations rejected ==\n";
$r7 = r_variable( 'R zero eligible', array( $alpha ) );
$x71 = r_variation( $r7, 100, 70 );
$x72 = r_variation( $r7, 100, 60 );
r_native( $x71, $now + 5000, $now + 9000 );
r_native( $x72, $now + 4000, $now + 8000 );
$res = SITO_Lifecycle::apply_offer( $r7, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
r_ok( is_wp_error( $res ), 'apply_offer rejects variable with only conflicting schedules' );
r_ok( null === SITO_Offer::get_raw( $r7 ) && ! r_has_cat( $r7, $gamma ) && r_pending_total( $r7 ) === 0, 'no offer, category or jobs saved for zero eligible' );
$errs = r_admin_save( $r7, r_fields( $now - 30, $now + 3600, $gamma ) );
r_ok( count( $errs ) > 0 && null === SITO_Offer::get_raw( $r7 ), 'admin rejects zero eligible variable offer' );
$wx1 = r_fresh( $x71 );
r_eq( r_ts( $wx1, 'from' ), $now + 5000, 'conflicting variation unchanged after rejection' );

echo "== R8 mixed eligible and conflicting variations ==\n";
$r8 = r_variable( 'R mixed', array( $alpha ) );
$v81 = r_variation( $r8, 100, 80 );
$v82 = r_variation( $r8, 100, 60 );
r_native( $v82, $now + 5000, $now + 9000 );
$res = SITO_Lifecycle::apply_offer( $r8, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
r_ok( ! is_wp_error( $res ) && 1 === (int) $res['conflicts'], 'mixed variable offer saved with one conflict' );
$wv1 = r_fresh( $v81 ); $wv2 = r_fresh( $v82 );
r_eq( r_ts( $wv1, 'to' ), $now + 3600, 'eligible variation gets offer schedule' );
r_eq( array( r_ts( $wv2, 'from' ), r_ts( $wv2, 'to' ) ), array( $now + 5000, $now + 9000 ), 'conflicting variation schedule preserved' );
r_ok( r_has_cat( $r8, $gamma ), 'mixed variable parent gets offer category' );
r_ok( null !== r_widget( $r8 ) && false !== strpos( r_card( $r8 ), 'data-sito-countdown' ), 'mixed variable parent shows countdown' );
// Remove the sale price from the only participating variation.
$wv1 = wc_get_product( $v81 );
$wv1->set_sale_price( '' );
$wv1->save(); // reconciliation hook.
$wv1 = r_fresh( $v81 ); $wv2 = r_fresh( $v82 );
r_ok( null === $wv1->get_date_on_sale_from( 'edit' ) && ! metadata_exists( 'post', $v81, SITO_Lifecycle::META_APPLIED ), 'lost sale price releases owned variation schedule' );
r_eq( r_ts( $wv2, 'from' ), $now + 5000, 'independent variation untouched when other variation becomes invalid' );
r_ok( ! r_has_cat( $r8, $gamma ) && null === r_widget( $r8 ) && false === strpos( r_card( $r8 ), 'data-sito-countdown' ), 'no genuinely participating variation hides countdown and category' );
// An independent conflicting variation is not captured even after its own schedule has ended.
$pf = time() - 100; $pt = time() - 50;
r_native( $v82, $pf, $pt );
$wv2 = r_fresh( $v82 );
r_eq( array( r_ts( $wv2, 'from' ), r_ts( $wv2, 'to' ) ), array( $pf, $pt ), 'independent variation dates not replaced by offer after its schedule ended' );
r_eq( (int) get_post_meta( $v82, SITO_Lifecycle::META_RELEASED, true ), $r8, 'independent variation stays excluded' );
SITO_Lifecycle::apply_offer( $r8, null, null );

echo "== R9 removing sale price before activation prevents category assignment ==\n";
$r9 = r_simple( 'R price removed before start', 100, 50, array( $alpha ) );
$t9 = time();
$res9 = SITO_Lifecycle::apply_offer( $r9, array( 'start' => $t9 + 1, 'end' => $t9 + 5, 'category' => $gamma ), null );
r_ok( ! is_wp_error( $res9 ) && null !== SITO_Offer::get( $r9 ), 'precondition: future offer configured' );
$w = wc_get_product( $r9 );
$w->set_sale_price( '' );
$w->save();
sleep( 2 );
SITO_Lifecycle::handle_start( $r9 );
r_ok( ! r_has_cat( $r9, $gamma ), 'start handler does not assign category after sale price removed' );
r_ok( null === r_widget( $r9 ) && false === strpos( r_card( $r9 ), 'data-sito-countdown' ), 'countdown hidden when sale price removed before start' );
SITO_Lifecycle::apply_offer( $r9, null, null );

echo "== R10 removing/modifying sale price during active offer reconciles ==\n";
$r10 = r_simple( 'R active price change', 100, 50, array( $alpha ) );
SITO_Lifecycle::apply_offer( $r10, array( 'start' => $now - 30, 'end' => $now + 3600, 'category' => $gamma ), null );
r_ok( r_has_cat( $r10, $gamma ), 'precondition: active category assigned' );
$w = wc_get_product( $r10 );
$w->set_sale_price( '' );
$w->save();
r_ok( ! r_has_cat( $r10, $gamma ) && null === r_widget( $r10 ) && false === strpos( r_card( $r10 ), 'data-sito-countdown' ), 'removing sale price during active offer removes category and hides countdown' );
r_price( r_fresh( $r10 )->get_price(), 100, 'price regular after sale price removed' );
$w = wc_get_product( $r10 );
$w->set_sale_price( '60' );
$w->save();
r_ok( r_has_cat( $r10, $gamma ) && null !== r_widget( $r10 ), 'adding valid sale price back restores active offer state' );
r_price( r_fresh( $r10 )->get_price(), 60, 'new sale price applies during active offer' );
$w = wc_get_product( $r10 );
$w->set_sale_price( '75' );
$w->save();
$w = r_fresh( $r10 );
r_price( $w->get_price(), 75, 'modified sale price applies during active offer' );
r_ok( r_has_cat( $r10, $gamma ), 'modified valid sale price keeps offer category' );

echo "== R11 deleted promotional category handled safely ==\n";
$tmpcat = r_cat( 'Deleted promo' );
$r11 = r_simple( 'R deleted category', 100, 60, array( $alpha ) );
$t11 = time();
$res11 = SITO_Lifecycle::apply_offer( $r11, array( 'start' => $t11 - 30, 'end' => $t11 + 2, 'category' => $tmpcat ), null );
r_ok( ! is_wp_error( $res11 ) && r_has_cat( $r11, $tmpcat ), 'precondition: temp category assigned' );
wp_delete_term( $tmpcat, 'product_cat' );
sleep( 3 );
SITO_Lifecycle::handle_expire( $r11 );
r_ok( null === SITO_Offer::get_raw( $r11 ) && ! metadata_exists( 'post', $r11, SITO_Lifecycle::META_SCHEDULE ), 'expiry after category deletion cleans offer metadata safely' );
r_price( r_fresh( $r11 )->get_price(), 100, 'expiry after category deletion restores regular price' );
r_ok( r_pending_total( $r11 ) === 0, 'expiry after category deletion leaves no pending jobs' );
$tmpcat2 = r_cat( 'Deleted promo future' );
$r11b = r_simple( 'R deleted category future', 100, 60, array( $alpha ) );
$t11b = time();
$res11b = SITO_Lifecycle::apply_offer( $r11b, array( 'start' => $t11b + 1, 'end' => $t11b + 6, 'category' => $tmpcat2 ), null );
r_ok( ! is_wp_error( $res11b ) && null !== SITO_Offer::get_raw( $r11b ), 'precondition: future offer with temp category configured' );
wp_delete_term( $tmpcat2, 'product_cat' );
sleep( 2 );
SITO_Lifecycle::handle_start( $r11b );
r_ok( ! r_has_cat( $r11b, $tmpcat2 ) && ! metadata_exists( 'post', $r11b, SITO_Lifecycle::META_ASSIGNED ), 'start with deleted category assigns nothing' );
SITO_Lifecycle::apply_offer( $r11b, null, null );

echo "== R12 cache invalidation on every transition + scheduling failure ==\n";
$r12 = r_simple( 'R invalidation', 100, 50, array( $alpha, $gamma ) ); // gamma pre-existing.
$t12 = time();
$res12 = SITO_Lifecycle::apply_offer( $r12, array( 'start' => $t12 + 1, 'end' => $t12 + 6, 'category' => $gamma ), null );
r_ok( ! is_wp_error( $res12 ), 'precondition: invalidation offer saved' );
r_ok( in_array( 'saved', r_reasons( $r12 ), true ), 'saved transition invalidates (category pre-existing, no taxonomy change)' );
sleep( 2 );
$GLOBALS['r_rocket'] = array();
$tv = WC_Cache_Helper::get_transient_version( 'product' );
SITO_Lifecycle::handle_start( $r12 );
r_ok( in_array( 'activated', r_reasons( $r12 ), true ), 'activation invalidates even when category was already assigned' );
r_ok( WC_Cache_Helper::get_transient_version( 'product' ) !== $tv, 'activation bumps product cache version' );
r_ok( in_array( $r12, $GLOBALS['r_rocket'], true ) && in_array( wc_get_page_id( 'shop' ), $GLOBALS['r_rocket'], true ), 'activation purges product + shop (WP Rocket guarded)' );
SITO_Lifecycle::handle_expire( $r12 ); // still before end -> reschedules, no invalidate expected.
r_ok( null !== SITO_Offer::get_raw( $r12 ), 'early expire does not invalidate/remove future offer' );
SITO_Lifecycle::apply_offer( $r12, null, null );
r_ok( in_array( 'cancelled', r_reasons( $r12 ), true ), 'cancel transition invalidates' );
$r12b = r_simple( 'R invalidation expire', 100, 50, array( $alpha ) );
SITO_Lifecycle::apply_offer( $r12b, array( 'start' => time() - 30, 'end' => time() + 2, 'category' => $gamma ), null );
sleep( 3 );
$GLOBALS['r_rocket'] = array();
SITO_Lifecycle::handle_expire( $r12b );
r_ok( in_array( 'expired', r_reasons( $r12b ), true ), 'expiry transition invalidates' );
r_ok( in_array( $r12b, $GLOBALS['r_rocket'], true ), 'expiry purges product cache' );
// Scheduling failure is explicit.
$r12s = r_simple( 'R schedule failure', 100, 50, array( $alpha ) );
$GLOBALS['r_sched_fail'] = array();
add_filter( 'pre_as_schedule_single_action', '__return_zero' );
$res = SITO_Lifecycle::apply_offer( $r12s, array( 'start' => time() + 500, 'end' => time() + 3600, 'category' => $gamma ), null );
remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
r_ok( ! is_wp_error( $res ) && ! empty( $res['schedule_error'] ), 'apply_offer reports scheduling failure explicitly' );
r_ok( count( $GLOBALS['r_sched_fail'] ) > 0, 'sito_offer_schedule_failed hook fired' );
$sched_failed_admin = false;
add_filter( 'pre_as_schedule_single_action', '__return_zero' );
$errs = r_admin_save( $r12s, r_fields( time() + 500, time() + 3600, $gamma ) );
remove_filter( 'pre_as_schedule_single_action', '__return_zero' );
foreach ( $errs as $e ) { if ( false !== strpos( $e, 'Action Scheduler' ) ) { $sched_failed_admin = true; } }
r_ok( $sched_failed_admin, 'admin save surfaces Action Scheduler failure' );
SITO_Lifecycle::apply_offer( $r12s, null, null );

echo "== R13 delayed scheduled operations and cart prices across boundaries ==\n";
$r13 = r_simple( 'R delayed', 100, 40, array( $alpha ) );
SITO_Lifecycle::apply_offer( $r13, array( 'start' => time() + 1, 'end' => time() + 3, 'category' => $gamma ), null );
sleep( 4 );
SITO_Lifecycle::handle_start( $r13 );
SITO_Lifecycle::handle_expire( $r13 );
r_ok( ! r_has_cat( $r13, $gamma ) && null === SITO_Offer::get_raw( $r13 ), 'late start + late expire never assign category and clean up' );
r_price( r_fresh( $r13 )->get_price(), 100, 'delayed jobs leave regular price' );
r_ok( r_pending_total( $r13 ) === 0 && null === r_widget( $r13 ), 'delayed jobs leave no pending work and no countdown' );
if ( function_exists( 'wc_load_cart' ) ) {
	wc_load_cart();
	$r13c = r_simple( 'R cart boundary', 100, 45, array( $alpha ) );
	SITO_Lifecycle::apply_offer( $r13c, array( 'start' => time() - 30, 'end' => time() + 2, 'category' => $gamma ), null );
	WC()->cart->empty_cart();
	$key = WC()->cart->add_to_cart( $r13c, 1 );
	$item = $key ? WC()->cart->get_cart_item( $key ) : null;
	r_price( $item ? $item['data']->get_price() : 0, 45, 'cart item price during offer' );
	r_price( WC()->cart->get_cart_contents_total(), 45, 'cart subtotal during offer' );
	sleep( 3 );
	SITO_Lifecycle::handle_expire( $r13c );
	WC()->cart->empty_cart();
	$key2 = WC()->cart->add_to_cart( $r13c, 1 );
	$item2 = $key2 ? WC()->cart->get_cart_item( $key2 ) : null;
	r_price( $item2 ? $item2['data']->get_price() : 0, 100, 'cart item price after expiry' );
	r_price( WC()->cart->get_cart_contents_total(), 100, 'cart subtotal after expiry' );
}

echo "== R14 archive control definitions + scoped responsive selectors ==\n";
if ( ! class_exists( '\\Elementor\\Controls_Manager' ) ) {
	eval( 'namespace Elementor; class Controls_Manager { const SELECT="select"; const TEXT="text"; const SWITCHER="switcher"; const SLIDER="slider"; const CHOOSE="choose"; const DIMENSIONS="dimensions"; const COLOR="color"; const TAB_STYLE="style"; const TAB_CONTENT="content"; } class Group_Control_Background { public static function get_type(){ return "background"; } } class Group_Control_Border { public static function get_type(){ return "border"; } } class Group_Control_Box_Shadow { public static function get_type(){ return "box-shadow"; } } class Group_Control_Text_Shadow { public static function get_type(){ return "text-shadow"; } } class Group_Control_Typography { public static function get_type(){ return "typography"; } }' );
}
class R_Controls_Stack {
	public $controls = array();
	public $groups = array();
	public $sections = array();
	public $section = null;
	public function start_controls_section( $id, $args ) { $this->sections[ $id ] = $args; $this->section = $id; }
	public function end_controls_section() { $this->section = null; }
	public function add_control( $id, $args ) { $this->controls[ $id ] = array_merge( $args, array( 'responsive' => false, 'section' => $this->section ) ); }
	public function add_responsive_control( $id, $args ) { $this->controls[ $id ] = array_merge( $args, array( 'responsive' => true, 'section' => $this->section ) ); }
	public function add_group_control( $type, $args ) { $this->groups[ $args['name'] ] = array_merge( $args, array( 'type' => $type, 'responsive' => false, 'section' => $this->section ) ); }
}
r_ok( file_exists( SITO_DIR . 'includes/class-sito-controls.php' ), 'shared controls file exists' );
require_once SITO_DIR . 'includes/class-sito-controls.php';
$stack = new R_Controls_Stack();
SITO_Countdown_Controls::register_style_controls( $stack, 'sito_archive_', array( 'sito_archive_enabled' => 'yes' ) );
foreach ( array( 'sito_archive_section_style_container', 'sito_archive_section_style_boxes', 'sito_archive_section_style_numbers', 'sito_archive_section_style_labels', 'sito_archive_section_style_separators' ) as $sid ) {
	r_ok( isset( $stack->sections[ $sid ] ) && 'style' === $stack->sections[ $sid ]['tab'] && isset( $stack->sections[ $sid ]['condition']['sito_archive_enabled'] ), 'archive style section scoped+conditional: ' . $sid );
}
$required = array(
	'sito_archive_container_width', 'sito_archive_container_height', 'sito_archive_container_alignment', 'sito_archive_container_padding', 'sito_archive_container_margin', 'sito_archive_container_radius',
	'sito_archive_box_width', 'sito_archive_box_height', 'sito_archive_box_padding', 'sito_archive_boxes_gap', 'sito_archive_box_radius',
	'sito_archive_number_color', 'sito_archive_label_color', 'sito_archive_label_padding', 'sito_archive_label_alignment', 'sito_archive_label_spacing',
	'sito_archive_separator_color', 'sito_archive_separator_size', 'sito_archive_separator_alignment', 'sito_archive_separator_spacing',
);
foreach ( $required as $cid ) {
	r_ok( isset( $stack->controls[ $cid ] ), 'archive style control registered: ' . $cid );
}
$required_groups = array( 'sito_archive_container_background', 'sito_archive_container_border', 'sito_archive_container_box_shadow', 'sito_archive_box_background', 'sito_archive_box_border', 'sito_archive_box_box_shadow', 'sito_archive_number_typography', 'sito_archive_number_text_shadow', 'sito_archive_label_typography', 'sito_archive_label_text_shadow', 'sito_archive_separator_typography' );
foreach ( $required_groups as $gid ) {
	r_ok( isset( $stack->groups[ $gid ] ) && 0 === strpos( $stack->groups[ $gid ]['selector'], '{{WRAPPER}} .sito-countdown' ), 'archive group control scoped: ' . $gid );
}
$scope_ok = true;
foreach ( $stack->controls as $cid => $args ) {
	if ( empty( $args['selectors'] ) ) { continue; }
	foreach ( array_keys( $args['selectors'] ) as $sel ) {
		if ( 0 !== strpos( $sel, '{{WRAPPER}} .sito-countdown' ) ) { $scope_ok = false; echo "UNSCOPED: $cid => $sel\n"; }
	}
}
r_ok( $scope_ok, 'all archive style selectors scoped to {{WRAPPER}} .sito-countdown' );
foreach ( array( 'sito_archive_container_padding', 'sito_archive_container_radius', 'sito_archive_box_padding', 'sito_archive_box_radius', 'sito_archive_label_padding', 'sito_archive_label_alignment', 'sito_archive_separator_size' ) as $cid ) {
	r_ok( ! empty( $stack->controls[ $cid ]['responsive'] ) && false !== strpos( $stack->controls[ $cid ]['selectors']['{{WRAPPER}} .sito-countdown__box'] ?? $stack->controls[ $cid ]['selectors']['{{WRAPPER}} .sito-countdown'] ?? $stack->controls[ $cid ]['selectors']['{{WRAPPER}} .sito-countdown__label'] ?? $stack->controls[ $cid ]['selectors']['{{WRAPPER}} .sito-countdown__sep'] ?? '', '{{' ), 'archive responsive control has real selector: ' . $cid );
}
$cstack = new R_Controls_Stack();
SITO_Countdown_Controls::content_controls( $cstack, 'sito_archive_' );
foreach ( array( 'sito_archive_label_preset', 'sito_archive_label_days', 'sito_archive_show_labels', 'sito_archive_label_position', 'sito_archive_show_days', 'sito_archive_show_hours', 'sito_archive_show_minutes', 'sito_archive_show_seconds', 'sito_archive_layout', 'sito_archive_alignment', 'sito_archive_separator_show', 'sito_archive_separator_char', 'sito_archive_direction' ) as $cid ) {
	r_ok( isset( $cstack->controls[ $cid ] ), 'archive content control registered: ' . $cid );
}
$pargs = SITO_Countdown_Controls::content_args( array( 'sito_archive_label_preset' => 'persian', 'sito_archive_show_days' => '', 'sito_archive_show_seconds' => 'yes', 'sito_archive_label_position' => 'above', 'sito_archive_separator_show' => '', 'sito_archive_direction' => 'rtl' ), 'sito_archive_' );
r_ok( 'روز' === $pargs['labels']['days'] && false === $pargs['show_days'] && true === $pargs['show_seconds'] && 'above' === $pargs['label_position'] && false === $pargs['show_separator'] && 'rtl' === $pargs['dir'], 'archive content args map Persian labels, unit toggles, position, separator, RTL' );
$cargs = SITO_Countdown_Controls::content_args( array( 'sito_archive_label_preset' => 'custom', 'sito_archive_label_days' => 'D', 'sito_archive_label_hours' => 'H', 'sito_archive_label_minutes' => 'M', 'sito_archive_label_seconds' => 'S', 'sito_archive_direction' => 'auto' ), 'sito_archive_' );
r_ok( 'D' === $cargs['labels']['days'] && '' === $cargs['dir'], 'archive custom labels and auto direction args' );

echo "== R15 deactivation/reactivation safe states ==\n";
$r15a = r_simple( 'R deact active', 100, 70, array( $alpha ) );
$r15b = r_simple( 'R deact future', 100, 70, array( $alpha ) );
$r15c = r_simple( 'R deact ordinary', 100, 80, array( $alpha ) );
r_native( $r15c, $now + 3000, $now + 6000 );
SITO_Lifecycle::apply_offer( $r15a, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
SITO_Lifecycle::apply_offer( $r15b, array( 'start' => time() + 3600, 'end' => time() + 7200, 'category' => $gamma ), null );
$native_c = array( r_ts( r_fresh( $r15c ), 'from' ), r_ts( r_fresh( $r15c ), 'to' ) );
SITO_Lifecycle::deactivate();
r_ok( ! r_has_cat( $r15a, $gamma ) && in_array( 'category_removed', r_reasons( $r15a ), true ), 'deactivate removes owned category and invalidates' );
r_ok( null !== SITO_Offer::get_raw( $r15a ) && null !== r_fresh( $r15a )->get_date_on_sale_from( 'edit' ), 'deactivate keeps config and native schedule' );
r_eq( r_pending_total( $r15a ) + r_pending_total( $r15b ), 0, 'deactivate cancels pending jobs' );
r_eq( array( r_ts( r_fresh( $r15c ), 'from' ), r_ts( r_fresh( $r15c ), 'to' ) ), $native_c, 'deactivate leaves ordinary product untouched' );
SITO_Lifecycle::activate();
r_ok( r_has_cat( $r15a, $gamma ) && ! r_has_cat( $r15b, $gamma ), 'reactivation restores active category, not future' );
r_ok( r_pending( SITO_Lifecycle::HOOK_EXPIRE, $r15a ) === 1 && r_pending( SITO_Lifecycle::HOOK_START, $r15b ) === 1 && r_pending( SITO_Lifecycle::HOOK_EXPIRE, $r15b ) === 1, 'reactivation reschedules active expire + future start/expire' );
r_eq( array( r_ts( r_fresh( $r15c ), 'from' ), r_ts( r_fresh( $r15c ), 'to' ) ), $native_c, 'reactivation leaves ordinary product untouched' );

echo "== R16 upgrade from v1.0.0 state ==\n";
// Active simple v1.0.0 offer: config + native dates matching offer, no ownership meta.
$r16 = r_simple( 'R v100 simple active', 100, 70, array( $alpha, $gamma ) );
$s16 = time() - 60; $e16 = time() + 3600;
update_post_meta( $r16, SITO_Offer::META_START, $s16 );
update_post_meta( $r16, SITO_Offer::META_END, $e16 );
update_post_meta( $r16, SITO_Offer::META_CATEGORY, $gamma );
update_post_meta( $r16, SITO_Lifecycle::META_ASSIGNED, array( $gamma ) );
r_native( $r16, $s16, $e16 );
// Active variable v1.0.0 offer: variation dates match offer, META_APPLIED set, no META_SCHEDULE.
$r16v = r_variable( 'R v100 variable active', array( $alpha ) );
$v16  = r_variation( $r16v, 100, 75 );
update_post_meta( $r16v, SITO_Offer::META_START, $s16 );
update_post_meta( $r16v, SITO_Offer::META_END, $e16 );
update_post_meta( $r16v, SITO_Offer::META_CATEGORY, $gamma );
r_native( $v16, $s16, $e16 );
update_post_meta( $v16, SITO_Lifecycle::META_APPLIED, $r16v );
update_post_meta( $r16v, SITO_Lifecycle::META_ASSIGNED, array( $gamma ) );
$wv16 = wc_get_product( $r16v ); $wv16->set_category_ids( array( $alpha, $gamma ) ); $wv16->save();
// Expired v1.0.0 simple offer with native dates left in the past.
$r16e = r_simple( 'R v100 expired', 100, 65, array( $alpha ) );
update_post_meta( $r16e, SITO_Offer::META_START, time() - 7200 );
update_post_meta( $r16e, SITO_Offer::META_END, time() - 60 );
update_post_meta( $r16e, SITO_Offer::META_CATEGORY, $gamma );
r_native( $r16e, time() - 7200, time() - 60 );
// Expired v1.0.0 metadata on a product that now has a new ordinary discount.
$r16d = r_simple( 'R v100 expired new discount', 100, 55, array( $alpha ) );
update_post_meta( $r16d, SITO_Offer::META_START, time() - 7200 );
update_post_meta( $r16d, SITO_Offer::META_END, time() - 60 );
update_post_meta( $r16d, SITO_Offer::META_CATEGORY, $gamma );

update_option( SITO_Lifecycle::VERSION_OPTION, '1.0.0' );
SITO_Lifecycle::maybe_upgrade();
r_eq( SITO_VERSION, get_option( SITO_Lifecycle::VERSION_OPTION ), 'upgrade updates stored version' );
r_ok( metadata_exists( 'post', $r16, SITO_Lifecycle::META_SCHEDULE ), 'v1.0.0 simple schedule ownership adopted' );
r_eq( SITO_Offer::get( $r16 )['end'] ?? 0, $e16, 'v1.0.0 simple offer config preserved' );
r_ok( r_has_cat( $r16, $gamma ) && r_pending( SITO_Lifecycle::HOOK_EXPIRE, $r16 ) === 1, 'v1.0.0 active simple offer kept category and rescheduled expire' );
r_price( r_fresh( $r16 )->get_price(), 70, 'v1.0.0 active simple price intact after upgrade' );
r_ok( metadata_exists( 'post', $v16, SITO_Lifecycle::META_SCHEDULE ) && (int) get_post_meta( $v16, SITO_Lifecycle::META_APPLIED, true ) === $r16v, 'v1.0.0 variation ownership adopted' );
r_ok( r_has_cat( $r16v, $gamma ) && null !== r_widget( $r16v ), 'v1.0.0 active variable offer preserved with countdown' );
r_price( r_fresh( $v16 )->get_price(), 75, 'v1.0.0 active variation price intact' );
r_ok( null === SITO_Offer::get_raw( $r16e ) && ! metadata_exists( 'post', $r16e, SITO_Lifecycle::META_SCHEDULE ), 'v1.0.0 expired metadata cleaned by upgrade' );
$w = r_fresh( $r16e );
r_price( $w->get_price(), 100, 'v1.0.0 expired price stays regular (not converted to ordinary discount)' );
r_ok( ! r_has_cat( $r16e, $gamma ) && null !== $w->get_date_on_sale_from( 'edit' ), 'v1.0.0 expired category absent, ended native dates preserved' );
r_ok( null === SITO_Offer::get_raw( $r16d ), 'v1.0.0 expired config cleaned while new discount exists' );
$wd = r_fresh( $r16d );
r_price( $wd->get_price(), 55, 'new ordinary discount after v1.0.0 expiry preserved by upgrade' );
r_ok( $wd->is_on_sale() && null === $wd->get_date_on_sale_from( 'edit' ), 'new ordinary discount remains active and unscheduled' );
// Administrator can configure a new timed offer for the same previously expired product.
$errs = r_admin_save( $r16d, r_fields( time() - 30, time() + 3600, $gamma ) );
r_ok( 0 === count( $errs ) && null !== SITO_Offer::get( $r16d ), 'new timed offer configurable after upgrade cleanup' );
$wd = r_fresh( $r16d );
r_ok( r_has_cat( $r16d, $gamma ) && $wd->is_on_sale(), 'new offer after expired cleanup activates normally' );

echo "\nRESULT pass={$GLOBALS['sito_r']['pass']} fail={$GLOBALS['sito_r']['fail']}\n";
if ( $GLOBALS['sito_r']['fails'] ) {
	echo "FAILURES:\n - " . implode( "\n - ", $GLOBALS['sito_r']['fails'] ) . "\n";
}
exit( $GLOBALS['sito_r']['fail'] > 0 ? 1 : 0 );
