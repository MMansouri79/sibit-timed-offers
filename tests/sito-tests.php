<?php
/**
 * Local integration tests for Sibit Timed Offers against real WordPress + WooCommerce.
 * Run: php -d extension=pdo_sqlite -d extension=sqlite3 sito-tests.php
 */
ini_set( 'memory_limit', '512M' );
require __DIR__ . '/wp-load.php';
if ( ! class_exists( 'WC_Admin_Meta_Boxes' ) ) {
	require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-meta-boxes.php';
}

wp_set_current_user( 1 );
// This long-running CLI test would otherwise make AS think its 30s request budget is spent.
add_filter( 'action_scheduler_queue_runner_time_limit', function () { return 600; } );
$GLOBALS['sito'] = array( 'pass' => 0, 'fail' => 0, 'fails' => array() );

function t_ok( $cond, $label ) {
	if ( $cond ) {
		$GLOBALS['sito']['pass']++;
	} else {
		$GLOBALS['sito']['fail']++;
		$GLOBALS['sito']['fails'][] = $label;
		echo "FAIL: {$label}\n";
	}
}
function t_eq( $actual, $expected, $label ) {
	t_ok( $actual === $expected, $label . ' (expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) . ')' );
}
function t_price( $actual, $expected, $label ) {
	t_ok( abs( (float) $actual - (float) $expected ) < 0.001, $label . ' (expected ' . $expected . ', got ' . $actual . ')' );
}
function t_cat( $name ) {
	$term = wp_insert_term( 'Sito ' . $name . ' ' . wp_generate_password( 5, false ), 'product_cat' );
	return (int) $term['term_id'];
}
function t_simple( $name, $regular, $sale = '', $cats = array() ) {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_regular_price( (string) $regular );
	$p->set_sale_price( '' === $sale ? '' : (string) $sale );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function t_variable( $name, $cats = array() ) {
	$p = new WC_Product_Variable();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function t_variation( $parent, $regular, $sale = '' ) {
	$v = new WC_Product_Variation();
	$v->set_parent_id( $parent );
	$v->set_status( 'publish' );
	$v->set_regular_price( (string) $regular );
	$v->set_sale_price( '' === $sale ? '' : (string) $sale );
	return (int) $v->save();
}
function t_cats( $id ) {
	$p = wc_get_product( $id );
	return array_values( array_map( 'intval', $p->get_category_ids() ) );
}
function t_has_cat( $id, $cat ) {
	return in_array( (int) $cat, t_cats( $id ), true );
}
function t_date_ts( $product, $which ) {
	$d = 'from' === $which ? $product->get_date_on_sale_from( 'edit' ) : $product->get_date_on_sale_to( 'edit' );
	return $d ? (int) $d->getTimestamp() : 0;
}
function t_fresh( $id ) {
	wc_delete_product_transients( $id );
	$p = wc_get_product( $id );
	if ( $p && $p->is_type( 'variable' ) ) {
		WC_Product_Variable::sync( $id );
		$p = wc_get_product( $id );
	}
	return $p;
}
function t_pending( $hook, $pid ) {
	if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
		return 0;
	}
	$actions = as_get_scheduled_actions( array( 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ) );
	$count   = 0;
	foreach ( $actions as $action ) {
		$args = $action->get_args();
		if ( (int) ( $args[0] ?? 0 ) === (int) $pid ) {
			$count++;
		}
	}
	return $count;
}
function t_next( $hook, $pid ) {
	if ( ! function_exists( 'as_next_scheduled_action' ) ) {
		return false;
	}
	return as_next_scheduled_action( $hook, array( (int) $pid ), SITO_Lifecycle::GROUP );
}
function t_widget( $pid, $edit = false ) {
	$GLOBALS['product'] = wc_get_product( $pid );
	$front              = new ReflectionClass( 'SITO_Frontend' );
	$cache              = $front->getProperty( 'sale_cache' );
	$cache->setAccessible( true );
	$cache->setValue( null, array() );
	return SITO_Frontend::widget_times( $edit );
}
function t_loop( $pid, $hook = 'woocommerce_after_shop_loop_item' ) {
	$prev               = $GLOBALS['product'] ?? null;
	$GLOBALS['product'] = wc_get_product( $pid );
	ob_start();
	do_action( $hook );
	$out                = ob_get_clean();
	$GLOBALS['product'] = $prev;
	return $out;
}
function t_admin_save( $pid, $fields ) {
	$_POST                         = $fields;
	$_POST['sito_offer_nonce']     = wp_create_nonce( 'sito_save_offer' );
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	SITO_Admin::save( $pid );
	return WC_Admin_Meta_Boxes::$meta_box_errors;
}
function t_run_as() {
	if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
		$n = ActionScheduler_QueueRunner::instance()->run( 'SITO local test' );
		echo "   (AS processed $n)\n";
	}
}

// Simulated WP Rocket function to verify the guarded cache-clean calls.
$GLOBALS['rocket_cleaned'] = array();
if ( ! function_exists( 'rocket_clean_post' ) ) {
	function rocket_clean_post( $post_id ) {
		$GLOBALS['rocket_cleaned'][] = (int) $post_id;
	}
}
$invalidate_count = 0;
add_action(
	'sito_offer_invalidated',
	function () use ( &$invalidate_count ) {
		$invalidate_count++;
	},
	10,
	2
);

$alpha = t_cat( 'Alpha' );
$beta  = t_cat( 'Beta' );
$gamma = t_cat( 'Gamma' );
$delta = t_cat( 'Delta' );

echo "== 1/2 ordinary products ==\n";
$p1 = t_simple( 'Ordinary none', 120, '', array( $alpha ) );
$w1 = t_fresh( $p1 );
t_price( $w1->get_price(), 120, 'ordinary product price' );
t_ok( ! $w1->is_on_sale(), 'ordinary product not on sale' );
t_ok( ! SITO_Offer::get( $p1 ), 'ordinary product has no offer' );
t_ok( false === strpos( t_loop( $p1 ), 'data-sito-countdown' ), 'ordinary product loop has no countdown' );
t_ok( null === t_widget( $p1 ), 'ordinary product widget hidden' );

$p2 = t_simple( 'Ordinary discount', 100, 80, array( $alpha ) );
$w2 = t_fresh( $p2 );
t_price( $w2->get_price(), 80, 'ordinary discounted price' );
t_ok( $w2->is_on_sale(), 'ordinary discount on sale' );
t_ok( null === t_widget( $p2 ), 'ordinary discounted product widget hidden' );
t_ok( false === strpos( t_loop( $p2 ), 'data-sito-countdown' ), 'ordinary discounted loop has no countdown' );

$p2b = t_simple( 'Ordinary native schedule', 100, 85, array( $alpha ) );
$w2b = t_fresh( $p2b );
$w2b->set_date_on_sale_from( SITO_Offer::wc_date( time() - 600 ) );
$w2b->set_date_on_sale_to( SITO_Offer::wc_date( time() + 3600 ) );
$w2b->save();
$w2b = t_fresh( $p2b );
t_ok( $w2b->is_on_sale(), 'native scheduled sale active' );
t_ok( t_date_ts( $w2b, 'from' ) > 0 && t_date_ts( $w2b, 'to' ) > 0, 'native schedule preserved' );
t_ok( null === t_widget( $p2b ), 'native scheduled sale has no countdown' );

echo "== 3 modified / future offer ==\n";
$p3   = t_simple( 'Future offer', 100, 70, array( $alpha ) );
$now  = time();
$s3   = $now + 120;
$e3   = $now + 3600;
$prev = null;
$res  = SITO_Lifecycle::apply_offer( $p3, array( 'start' => $s3, 'end' => $e3, 'category' => $gamma ), $prev );
t_eq( $res['conflicts'], 0, 'future offer no conflicts' );
$w3 = t_fresh( $p3 );
t_eq( t_date_ts( $w3, 'from' ), $s3, 'native sale from = offer start' );
t_eq( t_date_ts( $w3, 'to' ), $e3, 'native sale to = offer end' );
t_price( $w3->get_price(), 100, 'future offer price regular' );
t_ok( ! $w3->is_on_sale(), 'future offer not on sale' );
t_ok( t_has_cat( $p3, $alpha ) && ! t_has_cat( $p3, $gamma ), 'future offer category not assigned' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p3 ), 1, 'future start action pending' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p3 ), 1, 'future expire action pending' );
t_eq( t_next( SITO_Lifecycle::HOOK_START, $p3 ), $s3, 'start action timestamp' );
t_eq( t_next( SITO_Lifecycle::HOOK_EXPIRE, $p3 ), $e3, 'expire action timestamp' );
$times3 = t_widget( $p3, false );
t_eq( $times3['start'], $s3, 'widget future window start' );
$markup3 = SITO_Frontend::get_markup( array( 'start' => $s3, 'end' => $e3 ) );
t_ok( false !== strpos( $markup3, ' hidden' ), 'future countdown markup hidden' );
t_ok( false === strpos( t_loop( $p3 ), 'data-sito-countdown' ), 'future offer loop countdown hidden' );
t_ok( t_widget( $p3, true )['demo'] === true, 'editor preview shows demo for future offer' );

$s3b = $now + 240;
SITO_Lifecycle::apply_offer( $p3, array( 'start' => $s3b, 'end' => $e3 + 60, 'category' => $gamma ), SITO_Offer::get( $p3 ) );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p3 ), 1, 'modified schedule: single start action' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p3 ), 1, 'modified schedule: single expire action' );
t_eq( t_next( SITO_Lifecycle::HOOK_START, $p3 ), $s3b, 'modified start timestamp updated' );
t_ok( ! t_has_cat( $p3, $gamma ), 'modified future offer still unassigned' );

echo "== 4/15 active offer + cart ==\n";
$p4      = t_simple( 'Active offer', 100, 65, array( $alpha ) );
$s4      = time() - 60;
$e4      = time() + 3600;
$delta_i = $invalidate_count;
$tv0     = WC_Cache_Helper::get_transient_version( 'product' );
$GLOBALS['rocket_cleaned'] = array();
SITO_Lifecycle::apply_offer( $p4, array( 'start' => $s4, 'end' => $e4, 'category' => $gamma ), null );
$w4 = t_fresh( $p4 );
t_price( $w4->get_price(), 65, 'active offer sale price' );
t_ok( $w4->is_on_sale(), 'active offer on sale' );
t_ok( t_has_cat( $p4, $alpha ) && t_has_cat( $p4, $gamma ), 'active offer category assigned with original kept' );
t_eq( get_post_meta( $p4, SITO_Lifecycle::META_ASSIGNED, true ), array( $gamma ), 'category ownership recorded' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p4 ), 0, 'active offer: no start action' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p4 ), 1, 'active offer: expire action pending' );
t_ok( $invalidate_count > $delta_i, 'invalidate action fired' );
t_ok( WC_Cache_Helper::get_transient_version( 'product' ) !== $tv0, 'product cache version bumped' );
t_ok( in_array( $p4, $GLOBALS['rocket_cleaned'], true ), 'rocket_clean_post called for product' );
t_ok( in_array( wc_get_page_id( 'shop' ), $GLOBALS['rocket_cleaned'], true ), 'rocket_clean_post called for shop' );

$times4 = t_widget( $p4, false );
t_ok( ! $times4['demo'], 'active widget uses real window' );
$m4 = SITO_Frontend::get_markup( array( 'start' => $times4['start'], 'end' => $times4['end'] ) );
t_ok( false === strpos( $m4, ' hidden' ), 'active countdown markup visible' );
t_ok( false !== strpos( $m4, 'data-sito-countdown' ), 'active markup has countdown wrapper' );
$loop4 = t_loop( $p4 );
t_ok( 1 === substr_count( $loop4, 'data-sito-countdown' ), 'active loop renders one countdown' );

SITO_Lifecycle::handle_start( $p4 );
SITO_Lifecycle::handle_start( $p4 );
t_eq( count( t_cats( $p4 ) ), 2, 'duplicate start handler does not duplicate category' );
t_eq( get_post_meta( $p4, SITO_Lifecycle::META_ASSIGNED, true ), array( $gamma ), 'duplicate start keeps ownership' );

// Cart price during active offer.
if ( function_exists( 'wc_load_cart' ) ) {
	wc_load_cart();
	WC()->cart->empty_cart();
	$key = WC()->cart->add_to_cart( $p4, 1 );
	$item = $key ? WC()->cart->get_cart_item( $key ) : null;
	t_ok( (bool) $item, 'cart accepts active offer product' );
	if ( $item ) {
		t_price( $item['data']->get_price(), 65, 'cart item price during active offer' );
		t_price( WC()->cart->get_cart_contents_total(), 65, 'cart subtotal during active offer' );
	}
}

// Early expire handler for future offer must not remove anything.
$p4e = t_simple( 'Early expire call', 100, 70, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p4e, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
SITO_Lifecycle::handle_expire( $p4e );
t_ok( t_has_cat( $p4e, $gamma ), 'early expire handler does not remove category' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p4e ), 1, 'early expire handler reschedules expire' );
$p4f = t_simple( 'Early start call', 100, 70, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p4f, array( 'start' => time() + 3600, 'end' => time() + 7200, 'category' => $gamma ), null );
SITO_Lifecycle::handle_start( $p4f );
t_ok( ! t_has_cat( $p4f, $gamma ), 'early start handler does not assign category' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p4f ), 1, 'early start handler keeps start scheduled' );

echo "== 5 expired offer ==\n";
$p5 = t_simple( 'Expired offer', 100, 65, array( $alpha ) );
t_ok( is_wp_error( SITO_Lifecycle::apply_offer( $p5, array( 'start' => time() - 7200, 'end' => time() - 60, 'category' => $gamma ), null ) ), 'expired schedule is rejected when applying' );
SITO_Lifecycle::apply_offer( $p5, array( 'start' => time() - 60, 'end' => time() + 2, 'category' => $gamma ), null );
sleep( 3 );
SITO_Lifecycle::handle_expire( $p5 );
t_ok( null === SITO_Offer::get_raw( $p5 ), 'expired offer configuration cleaned up' );
$w5 = t_fresh( $p5 );
t_price( $w5->get_price(), 100, 'expired offer regular price' );
t_ok( ! $w5->is_on_sale(), 'expired offer not on sale' );
t_ok( t_has_cat( $p5, $alpha ) && ! t_has_cat( $p5, $gamma ), 'expired offer category not assigned or removed' );
t_eq( get_post_meta( $p5, SITO_Lifecycle::META_ASSIGNED, true ), '', 'expired offer no ownership meta' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p5 ), 0, 'expired offer no pending actions' );
t_ok( null === t_widget( $p5 ), 'expired offer widget hidden on frontend' );
t_ok( false === strpos( t_loop( $p5 ), 'data-sito-countdown' ), 'expired offer loop hidden' );

echo "== 6 manual cancel / clear ==\n";
$p6 = t_simple( 'Cancel active', 100, 60, array( $alpha, $beta ) );
SITO_Lifecycle::apply_offer( $p6, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
t_ok( t_has_cat( $p6, $gamma ), 'precondition: cancel active has gamma' );
SITO_Lifecycle::apply_offer( $p6, null, SITO_Offer::get( $p6 ) );
$w6 = t_fresh( $p6 );
t_price( $w6->get_price(), 60, 'cancelled offer falls back to ordinary sale price' );
t_ok( $w6->is_on_sale(), 'cancelled offer: ordinary discount still on sale' );
t_ok( t_has_cat( $p6, $alpha ) && t_has_cat( $p6, $beta ) && ! t_has_cat( $p6, $gamma ), 'cancel preserves original categories only' );
t_eq( get_post_meta( $p6, SITO_Offer::META_START, true ), '', 'cancel removes offer meta' );
t_eq( get_post_meta( $p6, SITO_Lifecycle::META_ASSIGNED, true ), '', 'cancel removes ownership meta' );
t_ok( null === $w6->get_date_on_sale_from( 'edit' ) && null === $w6->get_date_on_sale_to( 'edit' ), 'cancel clears plugin sale schedule' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p6 ), 0, 'cancel unschedules actions' );
t_ok( null === t_widget( $p6 ), 'cancelled offer has no countdown' );

$p6b = t_simple( 'Cancel future', 100, 60, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p6b, array( 'start' => time() + 300, 'end' => time() + 3600, 'category' => $gamma ), null );
SITO_Lifecycle::apply_offer( $p6b, null, SITO_Offer::get( $p6b ) );
$w6b = t_fresh( $p6b );
t_ok( null === $w6b->get_date_on_sale_from( 'edit' ), 'clear future offer clears sale schedule' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p6b ) + t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p6b ), 0, 'clear future offer unschedules all actions' );
t_price( $w6b->get_price(), 60, 'clearing future offer returns to ordinary discount' );

echo "== 7 active -> future modification ==\n";
$p7 = t_simple( 'Reschedule active', 100, 60, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p7, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
t_ok( t_has_cat( $p7, $gamma ), 'precondition: reschedule active has gamma' );
$s7 = time() + 300;
$e7 = time() + 3900;
SITO_Lifecycle::apply_offer( $p7, array( 'start' => $s7, 'end' => $e7, 'category' => $gamma ), SITO_Offer::get( $p7 ) );
$w7 = t_fresh( $p7 );
t_ok( ! t_has_cat( $p7, $gamma ) && t_has_cat( $p7, $alpha ), 'moving active offer to future removes auto category' );
t_price( $w7->get_price(), 100, 'moved offer price back to regular' );
t_eq( t_date_ts( $w7, 'from' ), $s7, 'moved offer native start updated' );
t_eq( t_date_ts( $w7, 'to' ), $e7, 'moved offer native end updated' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p7 ), 1, 'moved offer start scheduled once' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p7 ), 1, 'moved offer expire scheduled once' );

echo "== 8 category change while active ==\n";
$p8 = t_simple( 'Change category', 100, 60, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p8, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
SITO_Lifecycle::apply_offer( $p8, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $beta ), SITO_Offer::get( $p8 ) );
t_ok( t_has_cat( $p8, $alpha ) && t_has_cat( $p8, $beta ) && ! t_has_cat( $p8, $gamma ), 'category change swaps auto category only' );
t_eq( get_post_meta( $p8, SITO_Lifecycle::META_ASSIGNED, true ), array( $beta ), 'category ownership updated' );

echo "== 9 pre-existing offer category ==\n";
$p9 = t_simple( 'Already in category', 100, 70, array( $alpha, $gamma ) );
SITO_Lifecycle::apply_offer( $p9, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
t_eq( get_post_meta( $p9, SITO_Lifecycle::META_ASSIGNED, true ), '', 'pre-existing category is not owned' );
t_eq( count( t_cats( $p9 ) ), 2, 'pre-existing category not duplicated' );
SITO_Lifecycle::remove_category( $p9 );
t_ok( t_has_cat( $p9, $gamma ) && t_has_cat( $p9, $alpha ), 'pre-existing category survives removal' );

echo "== 10/12 variable product ==\n";
$pv  = t_variable( 'Variable offer', array( $alpha ) );
$v1  = t_variation( $pv, 100, 80 );
$v2  = t_variation( $pv, 100, '' );
$v3  = t_variation( $pv, 100, 50 );
$wv3 = wc_get_product( $v3 );
$own_from = time() + 1000;
$own_to   = time() + 5000;
$wv3->set_date_on_sale_from( SITO_Offer::wc_date( $own_from ) );
$wv3->set_date_on_sale_to( SITO_Offer::wc_date( $own_to ) );
$wv3->save();
$sv = time() - 30;
$ev = time() + 3600;
$rv = SITO_Lifecycle::apply_offer( $pv, array( 'start' => $sv, 'end' => $ev, 'category' => $gamma ), null );
t_eq( $rv['conflicts'], 1, 'variable conflicting variation count' );

$wv1 = t_fresh( $v1 );
$wv2 = t_fresh( $v2 );
$wv3 = t_fresh( $v3 );
t_eq( t_date_ts( $wv1, 'from' ), $sv, 'V1 native schedule from offer' );
t_eq( t_date_ts( $wv1, 'to' ), $ev, 'V1 native schedule to offer' );
t_price( $wv1->get_price(), 80, 'V1 active sale price' );
t_ok( $wv1->is_on_sale(), 'V1 on sale during offer' );
t_eq( (int) get_post_meta( $v1, SITO_Lifecycle::META_APPLIED, true ), $pv, 'V1 ownership recorded' );
t_ok( null === $wv2->get_date_on_sale_from( 'edit' ) && null === $wv2->get_date_on_sale_to( 'edit' ), 'V2 without sale untouched (no dates)' );
t_price( $wv2->get_price(), 100, 'V2 without sale price unchanged' );
t_eq( (int) get_post_meta( $v2, SITO_Lifecycle::META_APPLIED, true ), 0, 'V2 not owned' );
t_eq( t_date_ts( $wv3, 'from' ), $own_from, 'V3 unrelated schedule from preserved' );
t_eq( t_date_ts( $wv3, 'to' ), $own_to, 'V3 unrelated schedule to preserved' );
t_price( $wv3->get_price(), 100, 'V3 unrelated future schedule still respected' );
t_eq( (int) get_post_meta( $v3, SITO_Lifecycle::META_APPLIED, true ), 0, 'V3 not owned' );
t_ok( t_has_cat( $pv, $alpha ) && t_has_cat( $pv, $gamma ), 'variable parent got offer category' );
t_ok( ! t_has_cat( $v1, $gamma ), 'variation did not get category' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $pv ), 1, 'variable expire action pending' );
$loopv = t_loop( $pv );
t_ok( 1 === substr_count( $loopv, 'data-sito-countdown' ), 'variable parent card renders one countdown' );
$wpv = t_fresh( $pv );
t_price( $wpv->get_price(), 80, 'variable parent active price' );

// Variable expiry with real time and then clearing.
$pv2 = t_variable( 'Variable expiry', array( $alpha ) );
$x1  = t_variation( $pv2, 100, 80 );
$x2  = t_variation( $pv2, 100, '' );
$x3  = t_variation( $pv2, 100, 50 );
$wx3 = wc_get_product( $x3 );
$wx3->set_date_on_sale_from( SITO_Offer::wc_date( time() + 2000 ) );
$wx3->set_date_on_sale_to( SITO_Offer::wc_date( time() + 6000 ) );
$wx3->save();
t_fresh( $pv2 );
SITO_Lifecycle::apply_offer( $pv2, array( 'start' => time() - 30, 'end' => time() + 2, 'category' => $gamma ), null );
t_ok( t_has_cat( $pv2, $gamma ), 'variable expiry precondition active' );
sleep( 3 );
// Real Action Scheduler run: our expire handler plus WooCommerce's own scheduled sale end handler.
t_run_as();
$wx1 = t_fresh( $x1 );
$wx2 = t_fresh( $x2 );
$wx3 = t_fresh( $x3 );
t_ok( ! t_has_cat( $pv2, $gamma ) && t_has_cat( $pv2, $alpha ), 'variable expiry removes auto category' );
t_price( $wx1->get_price(), 100, 'V1 price restored after expiry' );
t_ok( ! $wx1->is_on_sale(), 'V1 no longer on sale after expiry' );
t_price( $wx2->get_price(), 100, 'V2 unchanged after expiry' );
t_price( $wx3->get_price(), 100, 'V3 own future schedule untouched' );
$wpv2 = t_fresh( $pv2 );
t_price( $wpv2->get_price(), 100, 'variable parent price restored after expiry' );
t_ok( null === SITO_Offer::get_raw( $pv2 ), 'variable expiry cleans offer configuration' );
t_eq( (int) get_post_meta( $x1, SITO_Lifecycle::META_APPLIED, true ), 0, 'variable expiry removes V1 ownership' );
$wx1 = t_fresh( $x1 );
$wx3 = t_fresh( $x3 );
t_ok( null !== $wx1->get_date_on_sale_from( 'edit' ), 'variable expiry keeps ended native dates (keeps sale inactive)' );
t_ok( null !== $wx3->get_date_on_sale_from( 'edit' ), 'variable expiry keeps unrelated V3 schedule' );
// Reconfigure a new offer for the same product (ended native dates do not block), then cancel it.
$pv2b = SITO_Lifecycle::apply_offer( $pv2, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
t_ok( ! is_wp_error( $pv2b ) && 1 === (int) $pv2b['conflicts'], 'expired variable can be reconfigured; conflicting V3 still skipped' );
$wx1 = t_fresh( $x1 );
$wx3 = t_fresh( $x3 );
t_ok( null !== $wx1->get_date_on_sale_from( 'edit' ), 'reconfigured variable writes owned V1 dates' );
SITO_Lifecycle::apply_offer( $pv2, null, SITO_Offer::get( $pv2 ) );
$wx1 = t_fresh( $x1 );
$wx3 = t_fresh( $x3 );
t_ok( null === $wx1->get_date_on_sale_from( 'edit' ), 'clearing active variable offer clears owned V1 dates' );
t_eq( (int) get_post_meta( $x1, SITO_Lifecycle::META_APPLIED, true ), 0, 'clearing removes V1 ownership' );
t_ok( null !== $wx3->get_date_on_sale_from( 'edit' ), 'clearing keeps unrelated V3 schedule' );

// Rejecting cleanups when the same variation becomes invalid.
$pv3 = t_variable( 'Variable invalid later', array( $alpha ) );
$y1  = t_variation( $pv3, 100, 80 );
t_fresh( $pv3 );
SITO_Lifecycle::apply_offer( $pv3, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
$wy1 = wc_get_product( $y1 );
$wy1->set_sale_price( '' );
$wy1->save();
t_fresh( $pv3 );
SITO_Lifecycle::apply_offer( $pv3, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), SITO_Offer::get( $pv3 ) );
$wy1 = t_fresh( $y1 );
t_ok( null === $wy1->get_date_on_sale_from( 'edit' ), 'previously owned variation that lost sale price gets schedule cleared' );
t_eq( (int) get_post_meta( $y1, SITO_Lifecycle::META_APPLIED, true ), 0, 'ownership removed when variation loses sale price' );

echo "== 11 admin validation / dynamic categories ==\n";
$pa = t_simple( 'Admin product', 90, 70, array( $alpha ) );
$errs = t_admin_save( $pa, array( 'sito_offer_start' => '2026-12-29T12:00', 'sito_offer_end' => '', 'sito_offer_category' => '' ) );
t_ok( count( $errs ) > 0, 'auth: partial fields rejected' );
t_eq( get_post_meta( $pa, SITO_Offer::META_START, true ), '', 'auth: partial fields not saved' );
$errs = t_admin_save( $pa, array( 'sito_offer_start' => '2026-12-29T12:00', 'sito_offer_end' => '2026-12-29T11:00', 'sito_offer_category' => $gamma ) );
t_ok( count( $errs ) > 0, 'auth: reversed schedule rejected' );
$errs = t_admin_save( $pa, array( 'sito_offer_start' => '2026-13-40T99:99', 'sito_offer_end' => '2026-12-30T11:00', 'sito_offer_category' => $gamma ) );
t_ok( count( $errs ) > 0, 'auth: invalid date rejected' );
$errs = t_admin_save( $pa, array( 'sito_offer_start' => '2026-12-29T10:00', 'sito_offer_end' => '2026-12-29T11:00', 'sito_offer_category' => 999999 ) );
t_ok( count( $errs ) > 0, 'auth: invalid category rejected' );
$pb   = t_simple( 'Admin no sale', 90, '', array( $alpha ) );
$errs = t_admin_save( $pb, array( 'sito_offer_start' => '2026-12-29T10:00', 'sito_offer_end' => '2026-12-30T11:00', 'sito_offer_category' => $gamma ) );
t_ok( count( $errs ) > 0, 'auth: missing sale price rejected' );
t_eq( get_post_meta( $pb, SITO_Offer::META_START, true ), '', 'auth: rejected offer not saved' );
$pc   = t_simple( 'Admin sale too high', 90, 95, array( $alpha ) );
$errs = t_admin_save( $pc, array( 'sito_offer_start' => '2026-12-29T10:00', 'sito_offer_end' => '2026-12-30T11:00', 'sito_offer_category' => $gamma ) );
t_ok( count( $errs ) > 0, 'auth: sale price not lower than regular rejected' );

// Local site time (Asia/Tehran) in the past/future relative to test clock.
$local_start = wp_date( 'Y-m-d\TH:i', time() - 120 );
$local_end   = wp_date( 'Y-m-d\TH:i', time() + 3600 );
$errs = t_admin_save( $pa, array( 'sito_offer_start' => $local_start, 'sito_offer_end' => $local_end, 'sito_offer_category' => $gamma ) );
t_eq( $errs, array(), 'auth: valid save has no errors' );
$offer_a = SITO_Offer::get( $pa );
t_ok( $offer_a && abs( $offer_a['start'] - ( time() - 120 ) ) <= 60 && abs( $offer_a['end'] - ( time() + 3600 ) ) <= 60, 'auth: local site timezone converted to correct UTC' );
t_ok( t_has_cat( $pa, $gamma ), 'auth: valid save assigns offer category' );
$wa = t_fresh( $pa );
t_price( $wa->get_price(), 70, 'auth: valid save activates native sale price' );

$errs = t_admin_save( $pa, array( 'sito_offer_start' => $local_start, 'sito_offer_end' => $local_end, 'sito_offer_category' => $gamma, 'sito_offer_clear' => '1' ) );
t_eq( $errs, array(), 'auth: clear has no errors' );
t_ok( null === SITO_Offer::get( $pa ) && ! t_has_cat( $pa, $gamma ), 'auth: clear checkbox clears offer and category' );

$errs = t_admin_save( $pa, array( 'sito_offer_start' => '', 'sito_offer_end' => '', 'sito_offer_category' => '' ) );
t_ok( null === SITO_Offer::get( $pa ), 'auth: empty fields clear offer' );

// Invalid nonce must not save.
$_POST = array( 'sito_offer_nonce' => 'bad', 'sito_offer_start' => $local_start, 'sito_offer_end' => $local_end, 'sito_offer_category' => $gamma );
SITO_Admin::save( $pa );
t_ok( null === SITO_Offer::get( $pa ), 'auth: bad nonce does nothing' );

// render_fields output.
$GLOBALS['post'] = get_post( $pa );
ob_start();
SITO_Admin::render_fields();
$form = ob_get_clean();
t_ok( false !== strpos( $form, '<details' ) && false !== strpos( $form, '<summary' ), 'admin: collapsed details/summary section' );
t_ok( false !== strpos( $form, 'Timed Offer Settings' ), 'admin: section title' );
t_ok( false !== strpos( $form, 'data-sito-picker' ) && false === strpos( $form, 'type="datetime-local"' ), 'admin: Jalali picker replaces datetime-local inputs' );
$GLOBALS['post'] = get_post( $pa );
t_eq( 2, substr_count( $form, 'data-sito-picker ' ), 'admin: exactly start and expiration Jalali date fields' );
$newcat = wp_insert_term( 'Dynamic Category ' . wp_generate_password( 4, false ), 'product_cat' );
ob_start();
SITO_Admin::render_fields();
$form2 = ob_get_clean();
t_ok( false !== strpos( $form2, 'Dynamic Category ' ), 'admin: newly created category appears dynamically' );
t_ok( false !== strpos( $form2, 'name="sito_offer_nonce"' ), 'admin: nonce field present' );
t_ok( false !== strpos( $form2, 'sito_offer_clear' ), 'admin: clear control present' );

echo "== 13/18 real Action Scheduler queue: start, expiry, late run ==\n";
$p12 = t_simple( 'AS queue offer', 100, 50, array( $alpha ) );
$s12 = time() + 2;
$e12 = time() + 6;
SITO_Lifecycle::apply_offer( $p12, array( 'start' => $s12, 'end' => $e12, 'category' => $gamma ), null );
t_fresh( $p12 );
t_ok( ! t_has_cat( $p12, $gamma ), 'AS queue: no category before start' );
t_price( wc_get_product( $p12 )->get_price(), 100, 'AS queue: regular price before start' );
t_run_as();
t_ok( ! t_has_cat( $p12, $gamma ), 'AS queue: still unassigned if run before start time' );
sleep( 3 );
t_run_as();
t_fresh( $p12 );
t_ok( t_has_cat( $p12, $gamma ), 'AS queue: category assigned at start' );
$w12 = t_fresh( $p12 );
t_price( $w12->get_price(), 50, 'AS queue: sale price active at start' );
t_ok( $w12->is_on_sale(), 'AS queue: on sale at start' );
$loop12 = t_loop( $p12 );
t_ok( false !== strpos( $loop12, 'data-sito-countdown' ) && false === strpos( $loop12, ' hidden' ), 'AS queue: countdown visible while active' );
sleep( 4 );
t_run_as();
t_fresh( $p12 );
$w12 = t_fresh( $p12 );
t_ok( ! t_has_cat( $p12, $gamma ) && t_has_cat( $p12, $alpha ), 'AS queue: category removed at expiry' );
t_price( $w12->get_price(), 100, 'AS queue: regular price restored at expiry' );
t_ok( ! $w12->is_on_sale(), 'AS queue: sale expired' );
t_ok( null === t_widget( $p12 ), 'AS queue: countdown hidden at expiry' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p12 ) + t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p12 ), 0, 'AS queue: all actions processed' );

// Late execution: both start and expiry jobs run after expiry.
$p13 = t_simple( 'Late AS offer', 100, 40, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p13, array( 'start' => time() + 1, 'end' => time() + 2, 'category' => $gamma ), null );
sleep( 3 );
t_run_as();
t_fresh( $p13 );
t_ok( ! t_has_cat( $p13, $gamma ) && t_has_cat( $p13, $alpha ), 'late AS: late start never assigns category' );
t_eq( get_post_meta( $p13, SITO_Lifecycle::META_ASSIGNED, true ), '', 'late AS: no stale ownership' );
t_price( t_fresh( $p13 )->get_price(), 100, 'late AS: price not on sale after late jobs' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p13 ) + t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p13 ), 0, 'late AS: no leftover actions' );

echo "== 19 deactivate / reactivate ==\n";
$p14 = t_simple( 'Deactivate active', 100, 70, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p14, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
$p15 = t_simple( 'Deactivate future', 100, 70, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p15, array( 'start' => time() + 3600, 'end' => time() + 7200, 'category' => $gamma ), null );
$native_before = array( t_date_ts( t_fresh( $p2b ), 'from' ), t_date_ts( t_fresh( $p2b ), 'to' ) );
SITO_Lifecycle::deactivate();
t_ok( ! t_has_cat( $p14, $gamma ) && t_has_cat( $p14, $alpha ), 'deactivate removes auto-assigned category' );
t_ok( null !== SITO_Offer::get( $p14 ) && null !== SITO_Offer::get( $p15 ), 'deactivate keeps offer configuration' );
t_ok( null !== t_fresh( $p14 )->get_date_on_sale_from( 'edit' ), 'deactivate keeps native sale schedule' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p14 ) + t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p14 ) + t_pending( SITO_Lifecycle::HOOK_START, $p15 ) + t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p15 ), 0, 'deactivate cancels all pending actions' );
t_eq( array( t_date_ts( t_fresh( $p2b ), 'from' ), t_date_ts( t_fresh( $p2b ), 'to' ) ), $native_before, 'deactivate leaves non-plugin product untouched' );
SITO_Lifecycle::activate();
t_ok( t_has_cat( $p14, $gamma ), 'reactivate restores category for still-active offer' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p14 ), 1, 'reactivate reschedules expire for active offer' );
t_ok( ! t_has_cat( $p15, $gamma ), 'reactivate does not assign future offer category' );
t_eq( t_pending( SITO_Lifecycle::HOOK_START, $p15 ), 1, 'reactivate reschedules start for future offer' );
t_eq( t_pending( SITO_Lifecycle::HOOK_EXPIRE, $p15 ), 1, 'reactivate reschedules expire for future offer' );

echo "== 16 archive widget context logic (without Elementor runtime) ==\n";
require_once SITO_DIR . 'includes/class-sito-elementor.php';
class Sito_Fake_Archive_Widget {
	public $settings;
	public function __construct( $settings ) { $this->settings = $settings; }
	public function get_name() { return 'woocommerce-archive-products'; }
	public function get_settings_for_display() { return $this->settings; }
}
$archive = new Sito_Fake_Archive_Widget( array( 'sito_archive_enabled' => 'yes', 'sito_archive_position' => 'after_cart', 'sito_archive_bg' => '#112233', 'sito_archive_color' => 'rgba(1,2,3,0.5)', 'sito_archive_padding' => array( 'top' => '2', 'right' => '4', 'bottom' => '2', 'left' => '4', 'unit' => 'px' ), 'sito_archive_radius' => array( 'top' => '3', 'right' => '3', 'bottom' => '3', 'left' => '3', 'unit' => 'px' ) ) );
SITO_Elementor::before_widget_render( $archive );
$ctx = SITO_Elementor::archive_context();
t_ok( is_array( $ctx ) && true === $ctx['enabled'] && 'after_cart' === $ctx['position'], 'archive context captured' );
t_ok( false !== strpos( $ctx['style'], 'background-color:#112233' ) && false !== strpos( $ctx['style'], 'padding:2px 4px 2px 4px' ), 'archive inline style built safely' );
$arch_out = t_loop( $p4, 'woocommerce_after_shop_loop_item' );
t_ok( false !== strpos( $arch_out, 'sito-countdown--loop' ) && false !== strpos( $arch_out, 'background-color:#112233' ), 'archive hook renders styled countdown at chosen position' );
t_ok( false === strpos( t_loop( $p4, 'woocommerce_before_shop_loop_item_title' ), 'data-sito-countdown' ), 'archive hook silent on other positions' );
SITO_Elementor::after_widget_render( $archive );
t_ok( null === SITO_Elementor::archive_context(), 'archive context popped' );

SITO_Elementor::before_widget_render( new Sito_Fake_Archive_Widget( array( 'sito_archive_enabled' => '', 'sito_archive_position' => 'after_cart' ) ) );
t_ok( false === strpos( t_loop( $p4, 'woocommerce_after_shop_loop_item' ), 'data-sito-countdown' ), 'archive enabled=no hides countdown' );
SITO_Elementor::after_widget_render( $archive );

$p16 = t_simple( 'Dedupe widget', 100, 60, array( $alpha ) );
SITO_Lifecycle::apply_offer( $p16, array( 'start' => time() - 30, 'end' => time() + 3600, 'category' => $gamma ), null );
$GLOBALS['product'] = wc_get_product( $p16 );
do_action( 'woocommerce_before_shop_loop_item' );
t_ok( true === SITO_Frontend::mark_widget_rendered( $p16 ), 'widget claims countdown slot in a fresh card' );
t_ok( false === SITO_Frontend::mark_widget_rendered( $p16 ), 'second widget in the same card is suppressed' );
t_ok( false === strpos( t_loop( $p16 ), 'data-sito-countdown' ), 'loop hook skips product already rendered by widget in the same card' );
$GLOBALS['product'] = wc_get_product( $p4 );
do_action( 'woocommerce_before_shop_loop_item' );
t_ok( false !== strpos( t_loop( $p4 ), 'data-sito-countdown' ), 'loop hook still renders other products' );

echo "== escaping / labels / RTL / multiple countdowns ==\n";
$m = SITO_Frontend::get_markup( array( 'start' => time() - 10, 'end' => time() + 90061, 'labels' => array( 'days' => '<script>alert(1)</script>', 'hours' => 'H', 'minutes' => 'M', 'seconds' => 'S' ), 'separator' => '<b>|</b>', 'dir' => 'rtl', 'style' => 'color:red" onmouseover="x' ) );
t_ok( false === strpos( $m, '<script>' ) && false !== strpos( $m, '&lt;script&gt;' ), 'labels escaped' );
t_ok( false === strpos( $m, '<b>|</b>' ) && false !== strpos( $m, '&lt;b&gt;' ), 'separator escaped' );
t_ok( false === strpos( $m, 'onmouseover="x' ) && false !== strpos( $m, '&quot;' ), 'style attribute escaped' );
t_ok( false !== strpos( $m, 'dir="rtl"' ), 'RTL direction rendered' );
$mp = SITO_Frontend::get_markup( array( 'start' => time() - 10, 'end' => time() + 90061, 'labels' => array( 'days' => 'روز', 'hours' => 'ساعت', 'minutes' => 'دقیقه', 'seconds' => 'ثانیه' ), 'label_position' => 'beside' ) );
t_ok( false !== strpos( $mp, 'روز' ) && false !== strpos( $mp, 'ثانیه' ) && false !== strpos( $mp, 'sito-countdown__box--label-beside' ), 'Persian labels and beside position rendered' );
$m_units = SITO_Frontend::get_markup( array( 'start' => time() - 10, 'end' => time() + 90061, 'show_days' => false, 'show_labels' => false, 'show_separator' => false ) );
t_ok( false === strpos( $m_units, 'data-sito-unit="days"' ) && false === strpos( $m_units, 'sito-countdown__label' ) && false === strpos( $m_units, 'sito-countdown__sep' ), 'hidden units, labels and separators omitted' );
$m_above = SITO_Frontend::get_markup( array( 'start' => time() - 10, 'end' => time() + 90061, 'label_position' => 'above' ) );
t_ok( false !== strpos( $m_above, 'sito-countdown__box--label-above' ), 'label above position class' );
$multi = $m4 . $mp;
t_ok( 2 === substr_count( $multi, 'data-sito-countdown' ), 'two independent countdowns in one page markup' );
$m_sec = SITO_Frontend::get_markup( array( 'start' => time() - 10, 'end' => time() + 3661 ) );
t_ok( false !== strpos( $m_sec, 'data-sito-unit="hours"' ), 'hours unit rendered' );

echo "\nRESULT pass={$GLOBALS['sito']['pass']} fail={$GLOBALS['sito']['fail']}\n";
if ( $GLOBALS['sito']['fails'] ) {
	echo "FAILURES:\n - " . implode( "\n - ", $GLOBALS['sito']['fails'] ) . "\n";
}
exit( $GLOBALS['sito']['fail'] > 0 ? 1 : 0 );
