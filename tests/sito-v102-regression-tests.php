<?php
/**
 * v1.0.2 focused regression tests for Sibit Timed Offers (real WordPress + WooCommerce + Action Scheduler).
 * Run on a freshly installed test DB:
 *   php -d extension=pdo_sqlite -d extension=sqlite3 sito-v102-regression-tests.php
 */
ini_set( 'memory_limit', '512M' );
require __DIR__ . '/wp-load.php';
if ( ! class_exists( 'WC_Admin_Meta_Boxes' ) ) {
	require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-meta-boxes.php';
}
wp_set_current_user( 1 );
add_filter( 'action_scheduler_queue_runner_time_limit', function () { return 600; } );

$GLOBALS['v102'] = array( 'pass' => 0, 'fail' => 0, 'fails' => array() );
$GLOBALS['v_events'] = array();
$GLOBALS['v_sched_fail'] = array();
$GLOBALS['v_sched_calls'] = array();
$GLOBALS['v_meta_writes'] = array();
$GLOBALS['v_rocket'] = array();
$GLOBALS['v_rocket_terms'] = array();

if ( ! function_exists( 'rocket_clean_post' ) ) {
	function rocket_clean_post( $post_id ) { $GLOBALS['v_rocket'][] = (int) $post_id; }
}
if ( ! function_exists( 'rocket_clean_term' ) ) {
	function rocket_clean_term( $term_id, $taxonomy = '' ) { $GLOBALS['v_rocket_terms'][] = array( (int) $term_id, $taxonomy ); }
}

add_action( 'sito_offer_invalidated', function ( $id, $reason ) { $GLOBALS['v_events'][] = array( (int) $id, $reason ); }, 10, 2 );
add_action( 'sito_offer_schedule_failed', function ( $id, $errors ) { $GLOBALS['v_sched_fail'][] = array( (int) $id, $errors ); }, 10, 2 );
add_filter(
	'pre_as_schedule_single_action',
	function ( $pre, $timestamp, $hook, $args, $group, $priority, $unique ) {
		if ( in_array( $hook, array( SITO_Lifecycle::HOOK_START, SITO_Lifecycle::HOOK_EXPIRE ), true ) && is_array( $args ) ) {
			$GLOBALS['v_sched_calls'][] = array( $hook, (int) $timestamp, (int) ( $args[0] ?? 0 ) );
		}
		return $pre;
	},
	10,
	7
);
foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $v_hook ) {
	add_action(
		$v_hook,
		function ( $meta_id, $object_id, $meta_key ) {
			if ( is_string( $meta_key ) && 0 === strpos( $meta_key, '_sito_offer' ) ) {
				$GLOBALS['v_meta_writes'][] = array( current_filter(), (int) $object_id, $meta_key );
			}
		},
		10,
		3
	);
}

function v_ok( $cond, $label ) {
	if ( $cond ) { $GLOBALS['v102']['pass']++; } else { $GLOBALS['v102']['fail']++; $GLOBALS['v102']['fails'][] = $label; echo "FAIL: {$label}\n"; }
}
function v_eq( $actual, $expected, $label ) {
	v_ok( $actual === $expected, $label . ' (expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) . ')' );
}
function v_price( $actual, $expected, $label ) {
	v_ok( abs( (float) $actual - (float) $expected ) < 0.001, $label . ' (expected ' . $expected . ', got ' . $actual . ')' );
}
function v_cat( $name ) {
	$term = wp_insert_term( 'V102 ' . $name . ' ' . wp_generate_password( 5, false ), 'product_cat' );
	return (int) $term['term_id'];
}
function v_simple( $name, $regular, $sale = '', $cats = array() ) {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_regular_price( (string) $regular );
	$p->set_sale_price( '' === $sale ? '' : (string) $sale );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function v_variable( $name, $cats = array() ) {
	$p = new WC_Product_Variable();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function v_variation( $parent, $regular, $sale = '' ) {
	$v = new WC_Product_Variation();
	$v->set_parent_id( $parent );
	$v->set_status( 'publish' );
	$v->set_regular_price( (string) $regular );
	$v->set_sale_price( '' === $sale ? '' : (string) $sale );
	return (int) $v->save();
}
function v_ts( $product, $which ) {
	$d = 'from' === $which ? $product->get_date_on_sale_from( 'edit' ) : $product->get_date_on_sale_to( 'edit' );
	return $d ? (int) $d->getTimestamp() : 0;
}
function v_fresh( $id ) {
	wc_delete_product_transients( $id );
	$p = wc_get_product( $id );
	if ( $p && $p->is_type( 'variable' ) ) {
		WC_Product_Variable::sync( $id );
		$p = wc_get_product( $id );
	}
	return $p;
}
function v_cats( $id ) {
	return array_values( array_map( 'intval', wc_get_product( $id )->get_category_ids() ) );
}
function v_has_cat( $id, $cat ) {
	return in_array( (int) $cat, v_cats( $id ), true );
}
function v_pending( $hook, $pid ) {
	$out = array();
	foreach ( as_get_scheduled_actions( array( 'hook' => $hook, 'status' => 'pending', 'per_page' => -1 ) ) as $action ) {
		$args = $action->get_args();
		if ( (int) ( $args[0] ?? 0 ) === (int) $pid ) {
			$out[] = (int) $action->get_schedule()->get_date()->format( 'U' );
		}
	}
	sort( $out );
	return $out;
}
function v_pending_total( $pid ) {
	return count( v_pending( SITO_Lifecycle::HOOK_START, $pid ) ) + count( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $pid ) );
}
function v_pending_ts( $hook, $pid ) {
	return v_pending( $hook, $pid );
}
function v_widget( $pid ) {
	$GLOBALS['product'] = wc_get_product( $pid );
	SITO_Frontend::flush_cache();
	return SITO_Frontend::widget_times( false );
}
function v_local( $date, $time ) {
	return (int) SITO_Offer::parse_local( $date . 'T' . $time );
}
function v_local_minute( $offset ) {
	return (int) SITO_Offer::parse_local( wp_date( 'Y-m-d\TH:i', time() + $offset, wp_timezone() ) );
}
function v_offer_fields( $start, $end, $cat, $clear = false ) {
	$f = array(
		'sito_offer_start'    => SITO_Offer::format_local( $start ),
		'sito_offer_end'      => SITO_Offer::format_local( $end ),
		'sito_offer_category' => (string) $cat,
		'sito_offer_nonce'    => wp_create_nonce( 'sito_save_offer' ),
	);
	if ( $clear ) { $f['sito_offer_clear'] = '1'; }
	return $f;
}
function v_post_fields( $pid, $posted_from = '', $posted_to = '' ) {
	$p = wc_get_product( $pid );
	$f = array(
		'post_ID'                => $pid,
		'post_type'              => 'product',
		'post_title'             => $p->get_name(),
		'post_content'           => $p->get_description(),
		'post_excerpt'           => $p->get_short_description(),
		'product-type'           => $p->get_type(),
		'_regular_price'         => (string) $p->get_regular_price( 'edit' ),
		'_sale_price'            => (string) $p->get_sale_price( 'edit' ),
		'_sale_price_dates_from' => $posted_from,
		'_sale_price_dates_to'   => $posted_to,
		'_stock_status'          => 'instock',
		'_visibility'            => 'visible',
		'_tax_status'            => 'taxable',
		'_tax_class'             => '',
		'woocommerce_meta_nonce' => wp_create_nonce( 'woocommerce_save_data' ),
	);
	return $f;
}
function v_real_admin_save( $pid, $fields, $new_title = '' ) {
	$ref = new ReflectionProperty( 'WC_Admin_Meta_Boxes', 'saved_meta_boxes' );
	$ref->setAccessible( true );
	$ref->setValue( null, false );
	WC_Admin_Meta_Boxes::$meta_box_errors = array();
	$post = get_post( $pid );
	if ( '' !== $new_title ) {
		$fields['post_title'] = $new_title;
	}
	if ( ! isset( $fields['post_title'] ) ) {
		$fields['post_title'] = $post->post_title;
	}
	if ( ! isset( $fields['post_content'] ) ) {
		$fields['post_content'] = $post->post_content;
	}
	$_POST    = $fields;
	$_REQUEST = $fields;
	wp_update_post(
		array(
			'ID'           => $pid,
			'post_title'   => $fields['post_title'],
			'post_content' => $fields['post_content'],
		)
	);
	return WC_Admin_Meta_Boxes::$meta_box_errors;
}
function v_variation_fields( $parent, $variations, $posted_dates ) {
	$fields = array(
		'variable_post_id'   => array(),
		'variable_enabled'   => array(),
		'variation_menu_order' => array(),
		'variable_regular_price' => array(),
		'variable_sale_price' => array(),
		'variable_sale_price_dates_from' => array(),
		'variable_sale_price_dates_to' => array(),
		'variable_stock_status' => array(),
		'variable_description' => array(),
	);
	$index = 0;
	foreach ( $variations as $vid ) {
		$v = wc_get_product( $vid );
		$fields['variable_post_id'][ $index ]              = $vid;
		$fields['variable_enabled'][ $index ]              = '1';
		$fields['variation_menu_order'][ $index ]          = (string) $v->get_menu_order();
		$fields['variable_regular_price'][ $index ]        = (string) $v->get_regular_price( 'edit' );
		$fields['variable_sale_price'][ $index ]           = (string) $v->get_sale_price( 'edit' );
		$fields['variable_sale_price_dates_from'][ $index ] = isset( $posted_dates[ $vid ]['from'] ) ? $posted_dates[ $vid ]['from'] : '';
		$fields['variable_sale_price_dates_to'][ $index ]   = isset( $posted_dates[ $vid ]['to'] ) ? $posted_dates[ $vid ]['to'] : '';
		$fields['variable_stock_status'][ $index ]          = 'instock';
		$fields['variable_description'][ $index ]          = $v->get_description( 'edit' );
		$index++;
	}
	$fields['post_ID']    = $parent;
	$fields['product-type'] = 'variable';
	return $fields;
}
function v_reset_observers() {
	$GLOBALS['v_events']       = array();
	$GLOBALS['v_sched_fail']   = array();
	$GLOBALS['v_sched_calls']  = array();
	$GLOBALS['v_meta_writes']  = array();
	$GLOBALS['v_rocket']       = array();
	$GLOBALS['v_rocket_terms'] = array();
}

$alpha = v_cat( 'Alpha' );
$beta  = v_cat( 'Beta' );
$gamma = v_cat( 'Gamma' );
$delta = v_cat( 'Delta' );
$now   = time();
$site_today = wp_date( 'Y-m-d', $now );
$site_later = wp_date( 'Y-m-d', $now + 2 * 86400 );

echo "== V1 real classic admin save preserves active simple offer exact schedule ==\n";
$s1  = v_simple( 'V102 admin active', 100, 70, array( $alpha ) );
$s1s = v_local_minute( -1800 );
$s1e = v_local_minute( 5400 );
$r   = SITO_Lifecycle::apply_offer( $s1, array( 'start' => $s1s, 'end' => $s1e, 'category' => $gamma ), null );
v_ok( ! is_wp_error( $r ), 'V1 precondition offer applied' );
v_ok( v_widget( $s1 ) !== null, 'V1 precondition countdown visible' );
$exp_before = v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s1 );
$sched_before  = get_post_meta( $s1, SITO_Lifecycle::META_SCHEDULE, true );
$fields = array_merge(
	v_post_fields( $s1, wp_date( 'Y-m-d', $s1s ), wp_date( 'Y-m-d', $s1e ) ),
	v_offer_fields( $s1s, $s1e, $gamma )
);
$errs = v_real_admin_save( $s1, $fields, 'V102 admin active renamed' );
v_eq( $errs, array(), 'V1 no admin errors' );
v_eq( get_post_field( 'post_title', $s1 ), 'V102 admin active renamed', 'V1 ordinary post edit persisted' );
$w1 = v_fresh( $s1 );
v_eq( array( v_ts( $w1, 'from' ), v_ts( $w1, 'to' ) ), array( $s1s, $s1e ), 'V1 exact native timestamps survive admin save' );
v_eq( get_post_meta( $s1, SITO_Lifecycle::META_SCHEDULE, true ), $sched_before, 'V1 ownership schedule meta unchanged' );
v_ok( v_has_cat( $s1, $gamma ), 'V1 plugin category preserved' );
v_ok( v_widget( $s1 ) !== null, 'V1 countdown preserved' );
v_eq( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s1 ), $exp_before, 'V1 expire job timestamp unchanged and deduplicated' );
v_eq( v_pending_ts( SITO_Lifecycle::HOOK_EXPIRE, $s1 ), array( $s1e ), 'V1 expire job timestamp unchanged' );
v_price( $w1->get_price(), 70, 'V1 active offer price intact' );

echo "== V2 future offer exact 10:30-18:30 survives unrelated save; manual WC date change respected ==\n";
$s2  = v_simple( 'V102 future exact', 100, 70, array( $alpha ) );
$s2s = v_local( $site_later, '10:30' );
$s2e = v_local( $site_later, '18:30' );
$r   = SITO_Lifecycle::apply_offer( $s2, array( 'start' => $s2s, 'end' => $s2e, 'category' => $gamma ), null );
v_ok( ! is_wp_error( $r ) && empty( $r['schedule_error'] ), 'V2 precondition future offer saved' );
$start_before = v_pending( SITO_Lifecycle::HOOK_START, $s2 );
$exp_before   = v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s2 );
$widget_before = v_widget( $s2 );
$fields = array_merge(
	v_post_fields( $s2, wp_date( 'Y-m-d', $s2s ), wp_date( 'Y-m-d', $s2e ) ),
	v_offer_fields( $s2s, $s2e, $gamma )
);
$errs = v_real_admin_save( $s2, $fields, 'V102 future renamed' );
v_eq( $errs, array(), 'V2 no admin errors' );
$w2 = v_fresh( $s2 );
v_eq( array( v_ts( $w2, 'from' ), v_ts( $w2, 'to' ) ), array( $s2s, $s2e ), 'V2 exact 10:30/18:30 timestamps preserved' );
v_eq( wp_date( 'H:i:s', v_ts( $w2, 'from' ) ), '10:30:00', 'V2 start keeps exact hour/minute in site timezone' );
v_eq( wp_date( 'H:i:s', v_ts( $w2, 'to' ) ), '18:30:00', 'V2 end keeps exact hour/minute in site timezone' );
v_eq( get_post_meta( $s2, SITO_Lifecycle::META_SCHEDULE, true ), array( 'from' => $s2s, 'to' => $s2e ), 'V2 ownership meta exact' );
v_eq( v_pending( SITO_Lifecycle::HOOK_START, $s2 ), $start_before, 'V2 start job timestamp and count unchanged' );
v_eq( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s2 ), $exp_before, 'V2 expire job timestamp and count unchanged' );
v_eq( v_widget( $s2 ), $widget_before, 'V2 countdown data unchanged' );

// Genuine manual WooCommerce date change: date-only inputs differ from stored offer dates.
$manual_from = wp_date( 'Y-m-d', $now + 10 * 86400 );
$manual_to   = wp_date( 'Y-m-d', $now + 12 * 86400 );
$fields = array_merge(
	v_post_fields( $s2, $manual_from, $manual_to ),
	v_offer_fields( $s2s, $s2e, $gamma )
);
$errs = v_real_admin_save( $s2, $fields, 'V102 manual wc dates' );
v_eq( $errs, array(), 'V2 manual WC date save has no admin errors' );
$w2m = v_fresh( $s2 );
v_eq( wp_date( 'Y-m-d', v_ts( $w2m, 'from' ) ), $manual_from, 'V2 manual WC start date preserved' );
v_eq( wp_date( 'Y-m-d', v_ts( $w2m, 'to' ) ), $manual_to, 'V2 manual WC end date preserved' );
v_eq( wp_date( 'H:i:s', v_ts( $w2m, 'from' ) ), '00:00:00', 'V2 manual start uses WooCommerce start-of-day' );
v_eq( wp_date( 'H:i:s', v_ts( $w2m, 'to' ) ), '23:59:59', 'V2 manual end uses WooCommerce end-of-day' );
v_ok( ! metadata_exists( 'post', $s2, SITO_Lifecycle::META_SCHEDULE ), 'V2 manual change drops stale ownership meta' );
v_ok( ! v_has_cat( $s2, $gamma ), 'V2 manual change removes plugin-owned category' );
v_ok( null === v_widget( $s2 ), 'V2 manual change hides countdown' );
v_eq( (int) get_post_meta( $s2, SITO_Offer::META_START, true ), $s2s, 'V2 manual WC change not overwritten by stale offer form' );

echo "== V3 changing plugin offer fields applies new exact schedule after restore ==\n";
$s3  = v_simple( 'V102 change offer', 100, 70, array( $alpha ) );
$old_s = v_local_minute( -1800 );
$old_e = v_local_minute( 5400 );
SITO_Lifecycle::apply_offer( $s3, array( 'start' => $old_s, 'end' => $old_e, 'category' => $gamma ), null );
$new_day = wp_date( 'Y-m-d', $now + 3 * 86400 );
$new_s = v_local( $new_day, '11:15' );
$new_e = v_local( $new_day, '19:45' );
$old_start_ts = v_pending( SITO_Lifecycle::HOOK_START, $s3 );
$old_exp_ts   = v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s3 );
$fields = array_merge(
	v_post_fields( $s3, wp_date( 'Y-m-d', $old_s ), wp_date( 'Y-m-d', $old_e ) ),
	v_offer_fields( $new_s, $new_e, $delta )
);
$errs = v_real_admin_save( $s3, $fields, 'V102 changed offer fields' );
v_eq( $errs, array(), 'V3 changed plugin fields save cleanly' );
$w3 = v_fresh( $s3 );
v_eq( array( v_ts( $w3, 'from' ), v_ts( $w3, 'to' ) ), array( $new_s, $new_e ), 'V3 new exact timestamps applied' );
v_eq( wp_date( 'H:i:s', v_ts( $w3, 'from' ) ), '11:15:00', 'V3 new start hour/minute exact' );
v_eq( wp_date( 'H:i:s', v_ts( $w3, 'to' ) ), '19:45:00', 'V3 new end hour/minute exact' );
v_eq( get_post_meta( $s3, SITO_Lifecycle::META_SCHEDULE, true ), array( 'from' => $new_s, 'to' => $new_e ), 'V3 ownership meta updated' );
v_eq( v_pending_ts( SITO_Lifecycle::HOOK_START, $s3 ), array( $new_s ), 'V3 new start job exact' );
v_eq( v_pending_ts( SITO_Lifecycle::HOOK_EXPIRE, $s3 ), array( $new_e ), 'V3 new expire job exact' );
v_ok( ! array_intersect( v_pending( SITO_Lifecycle::HOOK_START, $s3 ), $old_start_ts ), 'V3 old start job removed' );
v_ok( ! array_intersect( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s3 ), $old_exp_ts ), 'V3 old expire job replaced' );
v_ok( ! v_has_cat( $s3, $gamma ) && ! v_has_cat( $s3, $delta ), 'V3 future offer not in old/new promo category yet' );

echo "== V4 variable parent real admin save preserves owned variations ==\n";
$var = v_variable( 'V102 variable parent', array( $alpha ) );
$v1  = v_variation( $var, 100, 70 );
$v2  = v_variation( $var, 120, 80 );
$vs  = v_local_minute( -1800 );
$ve  = v_local_minute( 5400 );
$r   = SITO_Lifecycle::apply_offer( $var, array( 'start' => $vs, 'end' => $ve, 'category' => $gamma ), null );
v_ok( ! is_wp_error( $r ) && empty( $r['schedule_error'] ), 'V4 precondition variable offer active' );
v_ok( v_has_cat( $var, $gamma ) && v_widget( $var ) !== null, 'V4 precondition category and countdown' );
$var_exp_before = v_pending( SITO_Lifecycle::HOOK_EXPIRE, $var );
$fields = array_merge(
	v_post_fields( $var, '', '' ),
	v_offer_fields( $vs, $ve, $gamma )
);
$errs = v_real_admin_save( $var, $fields, 'V102 variable parent renamed' );
v_eq( $errs, array(), 'V4 parent save no errors' );
v_eq( get_post_field( 'post_title', $var ), 'V102 variable parent renamed', 'V4 parent ordinary edit persisted' );
foreach ( array( $v1, $v2 ) as $vid ) {
	$v = v_fresh( $vid );
	v_eq( array( v_ts( $v, 'from' ), v_ts( $v, 'to' ) ), array( $vs, $ve ), "V4 variation {$vid} exact timestamps preserved" );
	v_eq( get_post_meta( $vid, SITO_Lifecycle::META_SCHEDULE, true ), array( 'from' => $vs, 'to' => $ve ), "V4 variation {$vid} ownership preserved" );
	v_eq( (int) get_post_meta( $vid, SITO_Lifecycle::META_APPLIED, true ), $var, "V4 variation {$vid} applied parent preserved" );
}
v_ok( v_has_cat( $var, $gamma ), 'V4 parent category preserved' );
v_ok( v_widget( $var ) !== null, 'V4 parent countdown preserved' );
v_eq( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $var ), $var_exp_before, 'V4 parent expire job unchanged' );

echo "== V5 variations AJAX save preserves exact times; manual variation date change respected ==\n";
$payload = v_variation_fields(
	$var,
	array( $v1, $v2 ),
	array(
		$v1 => array( 'from' => wp_date( 'Y-m-d', $vs ), 'to' => wp_date( 'Y-m-d', $ve ) ),
		$v2 => array( 'from' => wp_date( 'Y-m-d', $vs ), 'to' => wp_date( 'Y-m-d', $ve ) ),
	)
);
$payload['variable_description'][1] = 'V102 variation description updated';
$_POST = $_REQUEST = $payload;
WC_Admin_Meta_Boxes::$meta_box_errors = array();
WC_Meta_Box_Product_Data::save_variations( $var, get_post( $var ) );
v_eq( WC_Admin_Meta_Boxes::$meta_box_errors, array(), 'V5 variations AJAX save no errors' );
foreach ( array( $v1, $v2 ) as $vid ) {
	$v = v_fresh( $vid );
	v_eq( array( v_ts( $v, 'from' ), v_ts( $v, 'to' ) ), array( $vs, $ve ), "V5 AJAX variation {$vid} exact timestamps preserved" );
	v_eq( get_post_meta( $vid, SITO_Lifecycle::META_SCHEDULE, true ), array( 'from' => $vs, 'to' => $ve ), "V5 AJAX variation {$vid} ownership preserved" );
}
v_eq( wc_get_product( $v2 )->get_description( 'edit' ), 'V102 variation description updated', 'V5 variation edit persisted' );
v_ok( v_has_cat( $var, $gamma ) && v_widget( $var ) !== null, 'V5 parent category/countdown preserved' );
v_eq( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $var ), $var_exp_before, 'V5 parent job unchanged' );

// Manually change only the second variation's WooCommerce date inputs.
$manual_day = wp_date( 'Y-m-d', $now + 11 * 86400 );
$payload = v_variation_fields(
	$var,
	array( $v1, $v2 ),
	array(
		$v1 => array( 'from' => wp_date( 'Y-m-d', $vs ), 'to' => wp_date( 'Y-m-d', $ve ) ),
		$v2 => array( 'from' => $manual_day, 'to' => $manual_day ),
	)
);
$_POST = $_REQUEST = $payload;
WC_Admin_Meta_Boxes::$meta_box_errors = array();
WC_Meta_Box_Product_Data::save_variations( $var, get_post( $var ) );
$wv1 = v_fresh( $v1 );
$wv2 = v_fresh( $v2 );
v_eq( array( v_ts( $wv1, 'from' ), v_ts( $wv1, 'to' ) ), array( $vs, $ve ), 'V5 unchanged variation still exact' );
v_eq( wp_date( 'Y-m-d', v_ts( $wv2, 'from' ) ), $manual_day, 'V5 manual variation start date respected' );
v_eq( wp_date( 'Y-m-d', v_ts( $wv2, 'to' ) ), $manual_day, 'V5 manual variation end date respected' );
v_ok( ! metadata_exists( 'post', $v2, SITO_Lifecycle::META_SCHEDULE ) && ! metadata_exists( 'post', $v2, SITO_Lifecycle::META_APPLIED ), 'V5 manual variation ownership dropped' );
v_eq( (int) get_post_meta( $v2, SITO_Lifecycle::META_RELEASED, true ), $var, 'V5 manual variation marked released' );
v_ok( v_has_cat( $var, $gamma ) && v_widget( $var ) !== null, 'V5 remaining owned variation keeps parent offer active' );

echo "== V6 scheduling failures roll back and never leave promo category ==\n";
$s6 = v_simple( 'V102 schedule failure new', 100, 70, array( $alpha ) );
v_reset_observers();
$block_both = function ( $pre, $timestamp, $hook ) {
	if ( in_array( $hook, array( SITO_Lifecycle::HOOK_START, SITO_Lifecycle::HOOK_EXPIRE ), true ) ) {
		return 0;
	}
	return $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_both, 5, 3 );
$r6 = SITO_Lifecycle::apply_offer( $s6, array( 'start' => v_local_minute( -60 ), 'end' => v_local_minute( 3600 ), 'category' => $gamma ), null );
remove_filter( 'pre_as_schedule_single_action', $block_both, 5 );
v_ok( ! is_wp_error( $r6 ) && ! empty( $r6['schedule_error'] ), 'V6 both-fail reports schedule_error' );
v_ok( ! empty( $r6['rolled_back'] ) && ! empty( $r6['previous_restored'] ), 'V6 both-fail rollback flags set' );
v_ok( null === SITO_Offer::get_raw( $s6 ) && ! v_has_cat( $s6, $gamma ), 'V6 both-fail leaves no config or promo category' );
v_eq( v_pending_total( $s6 ), 0, 'V6 both-fail leaves no pending jobs' );
$w6 = v_fresh( $s6 );
v_ok( null === $w6->get_date_on_sale_from( 'edit' ) && null === $w6->get_date_on_sale_to( 'edit' ), 'V6 both-fail restores native dates' );
v_ok( count( $GLOBALS['v_sched_fail'] ) > 0, 'V6 schedule failure hook fired' );

$s6b = v_simple( 'V102 schedule failure expire', 100, 70, array( $alpha ) );
$block_expire = function ( $pre, $timestamp, $hook ) {
	return SITO_Lifecycle::HOOK_EXPIRE === $hook ? 0 : $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_expire, 5, 3 );
$r6b = SITO_Lifecycle::apply_offer( $s6b, array( 'start' => v_local_minute( 3600 ), 'end' => v_local_minute( 7200 ), 'category' => $gamma ), null );
remove_filter( 'pre_as_schedule_single_action', $block_expire, 5 );
v_ok( ! empty( $r6b['schedule_error'] ) && false !== strpos( $r6b['schedule_error'], SITO_Lifecycle::HOOK_EXPIRE ), 'V6 expire-only failure reported' );
v_eq( v_pending_total( $s6b ), 0, 'V6 start job removed when expire job fails' );
v_ok( null === SITO_Offer::get_raw( $s6b ) && ! v_has_cat( $s6b, $gamma ), 'V6 expire-fail leaves no config/category' );

$s6c = v_simple( 'V102 schedule failure start', 100, 70, array( $alpha ) );
$block_start = function ( $pre, $timestamp, $hook ) {
	return SITO_Lifecycle::HOOK_START === $hook ? 0 : $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_start, 5, 3 );
$r6c = SITO_Lifecycle::apply_offer( $s6c, array( 'start' => v_local_minute( 3600 ), 'end' => v_local_minute( 7200 ), 'category' => $gamma ), null );
remove_filter( 'pre_as_schedule_single_action', $block_start, 5 );
v_ok( ! empty( $r6c['schedule_error'] ) && false !== strpos( $r6c['schedule_error'], SITO_Lifecycle::HOOK_START ), 'V6 start-only failure reported' );
v_eq( v_pending_total( $s6c ), 0, 'V6 expire job removed when start job fails' );
v_ok( null === SITO_Offer::get_raw( $s6c ) && ! v_has_cat( $s6c, $gamma ), 'V6 start-fail leaves no config/category' );

echo "== V7 failed update restores previous valid offer or removes its category safely ==\n";
$s7 = v_simple( 'V102 update rollback', 100, 70, array( $alpha ) );
$s7s = v_local_minute( -1800 );
$s7e = v_local_minute( 5400 );
SITO_Lifecycle::apply_offer( $s7, array( 'start' => $s7s, 'end' => $s7e, 'category' => $gamma ), null );
v_ok( v_has_cat( $s7, $gamma ) && metadata_exists( 'post', $s7, SITO_Lifecycle::META_ASSIGNED ), 'V7 precondition previous active offer' );
$old_exp_before = v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s7 );
$new_s = v_local_minute( 7200 );
$new_e = v_local_minute( 10800 );
$fail_new_only = function ( $pre, $timestamp, $hook ) use ( $new_s, $new_e ) {
	if ( in_array( $hook, array( SITO_Lifecycle::HOOK_START, SITO_Lifecycle::HOOK_EXPIRE ), true ) && ( (int) $timestamp === $new_s || (int) $timestamp === $new_e ) ) {
		return 0;
	}
	return $pre;
};
add_filter( 'pre_as_schedule_single_action', $fail_new_only, 5, 3 );
$r7 = SITO_Lifecycle::apply_offer( $s7, array( 'start' => $new_s, 'end' => $new_e, 'category' => $delta ), null );
remove_filter( 'pre_as_schedule_single_action', $fail_new_only, 5 );
v_ok( ! empty( $r7['schedule_error'] ) && ! empty( $r7['rolled_back'] ) && ! empty( $r7['previous_restored'] ), 'V7 failed update restores previous offer' );
v_eq( (int) get_post_meta( $s7, SITO_Offer::META_START, true ), $s7s, 'V7 previous start config restored' );
v_eq( (int) get_post_meta( $s7, SITO_Offer::META_END, true ), $s7e, 'V7 previous end config restored' );
v_eq( (int) get_post_meta( $s7, SITO_Offer::META_CATEGORY, true ), $gamma, 'V7 previous category config restored' );
$w7 = v_fresh( $s7 );
v_eq( array( v_ts( $w7, 'from' ), v_ts( $w7, 'to' ) ), array( $s7s, $s7e ), 'V7 previous native schedule restored' );
v_ok( v_has_cat( $s7, $gamma ) && ! v_has_cat( $s7, $delta ), 'V7 previous category kept and failed new category absent' );
v_eq( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s7 ), $old_exp_before, 'V7 previous expire job restored at exact time' );
v_eq( v_pending( SITO_Lifecycle::HOOK_START, $s7 ), array(), 'V7 failed new start job absent' );
v_price( $w7->get_price(), 70, 'V7 previous offer price still active' );

// Previous offer exists, but Action Scheduler is unable to reschedule its job either.
$block_all = function ( $pre, $timestamp, $hook ) {
	return in_array( $hook, array( SITO_Lifecycle::HOOK_START, SITO_Lifecycle::HOOK_EXPIRE ), true ) ? 0 : $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_all, 5, 3 );
$r7b = SITO_Lifecycle::apply_offer( $s7, array( 'start' => $new_s, 'end' => $new_e, 'category' => $delta ), null );
remove_filter( 'pre_as_schedule_single_action', $block_all, 5 );
v_ok( ! empty( $r7b['rolled_back'] ) && empty( $r7b['previous_restored'] ), 'V7 total AS failure reports previous not restored' );
v_ok( ! v_has_cat( $s7, $gamma ) && ! v_has_cat( $s7, $delta ), 'V7 no promo category left when expiry cannot be scheduled' );
v_eq( v_pending_total( $s7 ), 0, 'V7 no pending jobs after total AS failure' );
v_eq( (int) get_post_meta( $s7, SITO_Offer::META_START, true ), $s7s, 'V7 previous configuration snapshot preserved after failed update' );
SITO_Lifecycle::apply_offer( $s7, null, null );

echo "== V8 missing scheduled actions are recovered; activation gating enforced ==\n";
$s8 = v_simple( 'V102 missing jobs', 100, 70, array( $alpha ) );
$s8s = v_local_minute( 3600 );
$s8e = v_local_minute( 7200 );
SITO_Lifecycle::apply_offer( $s8, array( 'start' => $s8s, 'end' => $s8e, 'category' => $gamma ), null );
$p_start_before = v_pending( SITO_Lifecycle::HOOK_START, $s8 );
$p_exp_before   = v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s8 );
SITO_Lifecycle::cancel( $s8 );
v_eq( v_pending_total( $s8 ), 0, 'V8 precondition jobs removed' );
SITO_Lifecycle::reconcile_product( $s8, 'v102_test' );
v_eq( v_pending_ts( SITO_Lifecycle::HOOK_START, $s8 ), array( $s8s ), 'V8 missing start job recovered at exact time' );
v_eq( v_pending_ts( SITO_Lifecycle::HOOK_EXPIRE, $s8 ), array( $s8e ), 'V8 missing expire job recovered at exact time' );
$recovered_start = v_pending( SITO_Lifecycle::HOOK_START, $s8 );
$recovered_exp = v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s8 );
SITO_Lifecycle::reconcile_product( $s8, 'v102_test' );
v_eq( v_pending( SITO_Lifecycle::HOOK_START, $s8 ), $recovered_start, 'V8 reconcile idempotent for start job' );
v_eq( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s8 ), $recovered_exp, 'V8 reconcile idempotent for expire job' );
SITO_Lifecycle::apply_offer( $s8, null, null );

$s8b = v_simple( 'V102 active missing job', 100, 70, array( $alpha ) );
$s8bs = v_local_minute( -1800 );
$s8be = v_local_minute( 5400 );
SITO_Lifecycle::apply_offer( $s8b, array( 'start' => $s8bs, 'end' => $s8be, 'category' => $gamma ), null );
as_unschedule_all_actions( SITO_Lifecycle::HOOK_EXPIRE, array( $s8b ), SITO_Lifecycle::GROUP );
v_ok( v_has_cat( $s8b, $gamma ) && 0 === count( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s8b ) ), 'V8 precondition active offer missing expiry job' );
SITO_Lifecycle::handle_start( $s8b );
v_eq( v_pending_ts( SITO_Lifecycle::HOOK_EXPIRE, $s8b ), array( $s8be ), 'V8 start handler recovers missing expiry job' );
v_ok( v_has_cat( $s8b, $gamma ), 'V8 category kept when expiry recovery succeeds' );
as_unschedule_all_actions( SITO_Lifecycle::HOOK_EXPIRE, array( $s8b ), SITO_Lifecycle::GROUP );
$block_expire2 = function ( $pre, $timestamp, $hook ) {
	return SITO_Lifecycle::HOOK_EXPIRE === $hook ? 0 : $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_expire2, 5, 3 );
SITO_Lifecycle::reconcile_product( $s8b, 'v102_test' );
remove_filter( 'pre_as_schedule_single_action', $block_expire2, 5 );
v_ok( ! v_has_cat( $s8b, $gamma ), 'V8 active category removed when expiry job cannot be scheduled' );
v_eq( v_pending_total( $s8b ), 0, 'V8 no pending jobs when scheduling fails' );
SITO_Lifecycle::reconcile_product( $s8b, 'v102_test' );
v_ok( v_has_cat( $s8b, $gamma ) && count( v_pending( SITO_Lifecycle::HOOK_EXPIRE, $s8b ) ) === 1, 'V8 category and job recovered once scheduler works again' );
SITO_Lifecycle::apply_offer( $s8b, null, null );

echo "== V9 ordinary products/variations early-return without plugin side effects ==\n";
$o1 = v_simple( 'V102 ordinary simple', 100, 80, array( $alpha ) );
v_reset_observers();
$fields = array_merge(
	v_post_fields( $o1, '', '' ),
	array( 'sito_offer_start' => '', 'sito_offer_end' => '', 'sito_offer_category' => '', 'sito_offer_nonce' => wp_create_nonce( 'sito_save_offer' ) )
);
$errs = v_real_admin_save( $o1, $fields, 'V102 ordinary renamed' );
v_eq( $errs, array(), 'V9 ordinary simple save no errors' );
v_eq( get_post_field( 'post_title', $o1 ), 'V102 ordinary renamed', 'V9 ordinary edit persisted' );
v_eq( $GLOBALS['v_meta_writes'], array(), 'V9 ordinary simple save: no plugin meta writes' );
v_eq( $GLOBALS['v_events'], array(), 'V9 ordinary simple save: no invalidation events' );
v_eq( $GLOBALS['v_sched_calls'], array(), 'V9 ordinary simple save: no AS schedule calls' );
v_eq( $GLOBALS['v_rocket'], array(), 'V9 ordinary simple save: no WP Rocket purges' );
v_price( v_fresh( $o1 )->get_price(), 80, 'V9 ordinary sale price intact' );
v_ok( ! metadata_exists( 'post', $o1, SITO_Offer::META_START ) && ! metadata_exists( 'post', $o1, SITO_Lifecycle::META_SCHEDULE ), 'V9 ordinary product has no offer meta' );
v_ok( false === strpos( v_widget( $o1 ) ?? '', 'data-sito-countdown' ), 'V9 ordinary product no countdown' );

$ov = v_variable( 'V102 ordinary variable', array( $alpha ) );
$ov1 = v_variation( $ov, 100, 70 );
$ov2 = v_variation( $ov, 100, 60 );
v_reset_observers();
$fields = array_merge(
	v_post_fields( $ov, '', '' ),
	array( 'sito_offer_start' => '', 'sito_offer_end' => '', 'sito_offer_category' => '', 'sito_offer_nonce' => wp_create_nonce( 'sito_save_offer' ) )
);
$errs = v_real_admin_save( $ov, $fields, 'V102 ordinary variable renamed' );
v_eq( $errs, array(), 'V9 ordinary variable save no errors' );
v_eq( $GLOBALS['v_meta_writes'], array(), 'V9 ordinary variable save: no plugin meta writes' );
v_eq( $GLOBALS['v_events'], array(), 'V9 ordinary variable save: no invalidation events' );
v_eq( $GLOBALS['v_sched_calls'], array(), 'V9 ordinary variable save: no AS schedule calls' );
v_eq( $GLOBALS['v_rocket'], array(), 'V9 ordinary variable save: no WP Rocket purges' );
v_eq( v_pending_total( $ov ), 0, 'V9 ordinary variable has no jobs' );
v_price( v_fresh( $ov )->get_price(), 60, 'V9 ordinary variable price intact' );

v_reset_observers();
$payload = v_variation_fields(
	$ov,
	array( $ov1, $ov2 ),
	array( $ov1 => array( 'from' => '', 'to' => '' ), $ov2 => array( 'from' => '', 'to' => '' ) )
);
$_POST = $_REQUEST = $payload;
WC_Admin_Meta_Boxes::$meta_box_errors = array();
WC_Meta_Box_Product_Data::save_variations( $ov, get_post( $ov ) );
v_eq( $GLOBALS['v_meta_writes'], array(), 'V9 ordinary variation AJAX save: no plugin meta writes' );
v_eq( $GLOBALS['v_events'], array(), 'V9 ordinary variation AJAX save: no invalidation events' );
v_eq( $GLOBALS['v_sched_calls'], array(), 'V9 ordinary variation AJAX save: no AS schedule calls' );
v_eq( $GLOBALS['v_rocket'], array(), 'V9 ordinary variation AJAX save: no WP Rocket purges' );
v_ok( null === v_fresh( $ov1 )->get_date_on_sale_from( 'edit' ), 'V9 ordinary variation dates stay empty' );

// Orphan ownership cleanup still runs for products that need it.
$orphan = v_simple( 'V102 orphan meta', 100, 80, array( $alpha, $gamma ) );
update_post_meta( $orphan, SITO_Lifecycle::META_ASSIGNED, array( $gamma ) );
update_post_meta( $orphan, SITO_Lifecycle::META_SCHEDULE, array( 'from' => $now + 500, 'to' => $now + 900 ) );
v_reset_observers();
$op = wc_get_product( $orphan );
$op->set_name( 'V102 orphan cleanup save' );
$op->save();
v_ok( ! v_has_cat( $orphan, $gamma ) && v_has_cat( $orphan, $alpha ), 'V9 orphan cleanup removes plugin category only' );
v_ok( ! metadata_exists( 'post', $orphan, SITO_Lifecycle::META_ASSIGNED ) && ! metadata_exists( 'post', $orphan, SITO_Lifecycle::META_SCHEDULE ), 'V9 orphan ownership meta deleted' );
v_ok( count( $GLOBALS['v_events'] ) > 0, 'V9 orphan cleanup invalidates cache' );

$orphanv = v_variable( 'V102 orphan variable', array( $alpha, $gamma ) );
$orphanv1 = v_variation( $orphanv, 100, 70 );
update_post_meta( $orphanv1, SITO_Lifecycle::META_APPLIED, $orphanv );
update_post_meta( $orphanv1, SITO_Lifecycle::META_SCHEDULE, array( 'from' => $now + 500, 'to' => $now + 900 ) );
$opv = wc_get_product( $orphanv );
$opv->set_name( 'V102 orphan variable save' );
$opv->save();
v_ok( ! metadata_exists( 'post', $orphanv1, SITO_Lifecycle::META_APPLIED ) && ! metadata_exists( 'post', $orphanv1, SITO_Lifecycle::META_SCHEDULE ), 'V9 variation-only orphan ownership meta cleaned via parent' );

// Legacy v1.0.0 active offer (config + matching native dates, no ownership meta) still adopts ownership.
$legacy = v_simple( 'V102 legacy offer', 100, 70, array( $alpha ) );
update_post_meta( $legacy, SITO_Offer::META_START, $s7s );
update_post_meta( $legacy, SITO_Offer::META_END, $s7e );
update_post_meta( $legacy, SITO_Offer::META_CATEGORY, $gamma );
$lp = wc_get_product( $legacy );
$lp->set_date_on_sale_from( SITO_Offer::wc_date( $s7s ) );
$lp->set_date_on_sale_to( SITO_Offer::wc_date( $s7e ) );
$lp->save();
v_ok( metadata_exists( 'post', $legacy, SITO_Lifecycle::META_SCHEDULE ) && v_has_cat( $legacy, $gamma ), 'V9 legacy v1.0.0 matching offer adopted' );

echo "== V10 WooCommerce minimum version gate present ==\n";
v_eq( SITO_Lifecycle::MIN_WC, '10.5.0', 'V10 minimum WooCommerce version declared' );
v_ok( SITO_Lifecycle::wc_supported(), 'V10 current test WooCommerce supported' );
$header = file_get_contents( plugin_dir_path( WP_PLUGIN_DIR . '/sibit-timed-offers/sibit-timed-offers.php' ) . 'sibit-timed-offers.php' );
v_ok( false !== strpos( $header, 'WC requires at least: 10.5' ), 'V10 plugin header declares minimum WooCommerce version' );
ob_start();
sito_unsupported_woocommerce_notice();
v_eq( ob_get_clean(), '', 'V10 no unsupported-version notice on supported WooCommerce' );

echo "\nRESULT pass={$GLOBALS['v102']['pass']} fail={$GLOBALS['v102']['fail']}\n";
if ( $GLOBALS['v102']['fail'] > 0 ) {
	echo "FAILURES:\n" . implode( "\n", $GLOBALS['v102']['fails'] ) . "\n";
	exit( 1 );
}
