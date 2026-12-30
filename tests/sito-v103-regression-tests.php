<?php
/**
 * v1.0.3 focused regression tests for Sibit Timed Offers (real WordPress + WooCommerce + Action Scheduler).
 * Run on a freshly installed test DB:
 *   php -d extension=pdo_sqlite -d extension=sqlite3 sito-v103-regression-tests.php
 */
ini_set( 'memory_limit', '512M' );
require __DIR__ . '/wp-load.php';
if ( ! class_exists( 'WC_Admin_Meta_Boxes' ) ) {
	require_once WC()->plugin_path() . '/includes/admin/class-wc-admin-meta-boxes.php';
}
wp_set_current_user( 1 );

$GLOBALS['w103'] = array( 'pass' => 0, 'fail' => 0, 'fails' => array() );

function w_ok( $cond, $label ) {
	if ( $cond ) { $GLOBALS['w103']['pass']++; } else { $GLOBALS['w103']['fail']++; $GLOBALS['w103']['fails'][] = $label; echo "FAIL: {$label}\n"; }
}
function w_eq( $actual, $expected, $label ) {
	w_ok( $actual === $expected, $label . ' (expected ' . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $actual ) . ')' );
}
function w_price( $actual, $expected, $label ) {
	w_ok( abs( (float) $actual - (float) $expected ) < 0.001, $label . ' (expected ' . $expected . ', got ' . $actual . ')' );
}
function w_cat( $name ) {
	$term = wp_insert_term( 'W103 ' . $name . ' ' . wp_generate_password( 5, false ), 'product_cat' );
	return (int) $term['term_id'];
}
function w_simple( $name, $regular, $sale = '', $cats = array() ) {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_regular_price( (string) $regular );
	$p->set_sale_price( '' === $sale ? '' : (string) $sale );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function w_variable( $name, $cats = array() ) {
	$p = new WC_Product_Variable();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_category_ids( $cats );
	return (int) $p->save();
}
function w_variation( $parent, $regular, $sale = '' ) {
	$v = new WC_Product_Variation();
	$v->set_parent_id( $parent );
	$v->set_status( 'publish' );
	$v->set_regular_price( (string) $regular );
	$v->set_sale_price( '' === $sale ? '' : (string) $sale );
	return (int) $v->save();
}
function w_ts( $product, $which ) {
	$d = 'from' === $which ? $product->get_date_on_sale_from( 'edit' ) : $product->get_date_on_sale_to( 'edit' );
	return $d ? (int) $d->getTimestamp() : 0;
}
function w_fresh( $id ) {
	wc_delete_product_transients( $id );
	$p = wc_get_product( $id );
	if ( $p && $p->is_type( 'variable' ) ) {
		WC_Product_Variable::sync( $id );
		$p = wc_get_product( $id );
	}
	return $p;
}
function w_cats( $id ) {
	return array_values( array_map( 'intval', wc_get_product( $id )->get_category_ids() ) );
}
function w_has_cat( $id, $cat ) {
	return in_array( (int) $cat, w_cats( $id ), true );
}
function w_pending( $hook, $pid ) {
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
function w_pending_total( $pid ) {
	return count( w_pending( SITO_Lifecycle::HOOK_START, $pid ) ) + count( w_pending( SITO_Lifecycle::HOOK_EXPIRE, $pid ) );
}
function w_local_ts( $offset_days, $time ) {
	$day = SITO_Offer::format_gregorian_date( time() + (int) $offset_days * 86400 );
	return (int) SITO_Offer::parse_local( $day . ' ' . $time );
}
function w_offer_fields( $start, $end, $cat, $clear = false ) {
	$f = array(
		'sito_offer_start'    => SITO_Offer::format_jalali_local( $start, true ),
		'sito_offer_end'      => SITO_Offer::format_jalali_local( $end, true ),
		'sito_offer_category' => (string) $cat,
		'sito_offer_nonce'    => wp_create_nonce( 'sito_save_offer' ),
	);
	if ( $clear ) { $f['sito_offer_clear'] = '1'; }
	return $f;
}
function w_post_fields( $pid, $posted_from = '', $posted_to = '', $regular = null, $sale = null ) {
	$p = wc_get_product( $pid );
	$f = array(
		'post_ID'                => $pid,
		'post_type'              => 'product',
		'post_title'             => $p->get_name(),
		'post_content'           => $p->get_description(),
		'post_excerpt'           => $p->get_short_description(),
		'product-type'           => $p->get_type(),
		'_regular_price'         => null === $regular ? (string) $p->get_regular_price( 'edit' ) : (string) $regular,
		'_sale_price'            => null === $sale ? (string) $p->get_sale_price( 'edit' ) : (string) $sale,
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
function w_real_admin_save( $pid, $fields, $new_title = '' ) {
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
function w_variation_fields( $parent, $variations, $regular, $sale, $posted_dates ) {
	$fields = array(
		'variable_post_id'                  => array(),
		'variable_enabled'                  => array(),
		'variation_menu_order'              => array(),
		'variable_regular_price'            => array(),
		'variable_sale_price'               => array(),
		'variable_sale_price_dates_from'    => array(),
		'variable_sale_price_dates_to'      => array(),
		'variable_stock_status'             => array(),
		'variable_description'              => array(),
	);
	$index = 0;
	foreach ( $variations as $vid ) {
		$v = wc_get_product( $vid );
		$fields['variable_post_id'][ $index ]                  = $vid;
		$fields['variable_enabled'][ $index ]                  = '1';
		$fields['variation_menu_order'][ $index ]              = (string) $v->get_menu_order();
		$fields['variable_regular_price'][ $index ]            = isset( $regular[ $vid ] ) ? (string) $regular[ $vid ] : (string) $v->get_regular_price( 'edit' );
		$fields['variable_sale_price'][ $index ]               = isset( $sale[ $vid ] ) ? (string) $sale[ $vid ] : (string) $v->get_sale_price( 'edit' );
		$fields['variable_sale_price_dates_from'][ $index ]    = isset( $posted_dates[ $vid ]['from'] ) ? $posted_dates[ $vid ]['from'] : '';
		$fields['variable_sale_price_dates_to'][ $index ]      = isset( $posted_dates[ $vid ]['to'] ) ? $posted_dates[ $vid ]['to'] : '';
		$fields['variable_stock_status'][ $index ]             = 'instock';
		$fields['variable_description'][ $index ]              = $v->get_description( 'edit' );
		$index++;
	}
	$fields['post_ID']      = $parent;
	$fields['product-type'] = 'variable';
	return $fields;
}
function w_cart_state( $pid, $variation_id = 0 ) {
	if ( function_exists( 'wc_load_cart' ) ) {
		wc_load_cart();
	}
	if ( ! WC()->cart ) {
		return null;
	}
	WC()->cart->empty_cart();
	$key = WC()->cart->add_to_cart( $pid, 1, (int) $variation_id );
	$item = $key ? WC()->cart->get_cart_item( $key ) : null;
	WC()->cart->calculate_totals();
	return array(
		'item_price'  => $item ? (float) $item['data']->get_price() : 0.0,
		'contents'    => (float) WC()->cart->get_cart_contents_total(),
		'total'       => (float) WC()->cart->get_total( 'edit' ),
		'display'     => (float) wc_get_price_to_display( wc_get_product( $variation_id ? $variation_id : $pid ) ),
	);
}

$alpha = w_cat( 'Alpha' );
$beta  = w_cat( 'Beta' );
$gamma = w_cat( 'Gamma' );
$delta = w_cat( 'Delta' );

echo "== J1 Jalali conversion, validation, numerals, timezone and filter isolation ==\n";
$tz = wp_timezone();
w_eq( $tz->getName(), 'Asia/Tehran', 'J1 site timezone is Asia/Tehran' );
w_eq( SITO_Jalali::to_gregorian( 1403, 1, 1 ), array( 2024, 3, 20 ), 'J1 1403/01/01 -> 2024-03-20' );
w_eq( SITO_Jalali::to_gregorian( 1403, 12, 30 ), array( 2025, 3, 20 ), 'J1 leap Esfand 30 -> 2025-03-20' );
w_eq( SITO_Jalali::to_gregorian( 1404, 1, 1 ), array( 2025, 3, 21 ), 'J1 1404/01/01 -> 2025-03-21' );
w_ok( SITO_Jalali::is_leap_year( 1403 ) && ! SITO_Jalali::is_leap_year( 1404 ), 'J1 1403 leap, 1404 not leap' );
w_eq( SITO_Jalali::month_length( 1403, 12 ), 30, 'J1 leap Esfand has 30 days' );
w_eq( SITO_Jalali::month_length( 1404, 12 ), 29, 'J1 non-leap Esfand has 29 days' );
w_eq( SITO_Jalali::month_length( 1405, 6 ), 31, 'J1 first six months have 31 days' );
w_eq( SITO_Jalali::month_length( 1405, 11 ), 30, 'J1 months 7-11 have 30 days' );
w_ok( false === SITO_Jalali::to_gregorian( 1404, 12, 30 ), 'J1 Esfand 30 rejected in non-leap year' );
w_ok( false === SITO_Jalali::to_gregorian( 1405, 12, 30 ), 'J1 1405/12/30 rejected' );
w_ok( false === SITO_Jalali::to_gregorian( 1405, 7, 31 ), 'J1 Mehr 31 rejected' );
w_ok( false === SITO_Jalali::to_gregorian( 1405, 13, 1 ), 'J1 month 13 rejected' );
w_ok( false === SITO_Jalali::to_gregorian( 1405, 1, 32 ), 'J1 day 32 rejected' );
$roundtrips = array( array( 1403, 1, 1 ), array( 1403, 6, 31 ), array( 1403, 7, 1 ), array( 1403, 12, 30 ), array( 1404, 1, 1 ), array( 1404, 12, 29 ), array( 1405, 1, 1 ), array( 1405, 6, 31 ), array( 1405, 10, 10 ), array( 1406, 1, 1 ) );
foreach ( $roundtrips as $j ) {
	$g = SITO_Jalali::to_gregorian( $j[0], $j[1], $j[2] );
	$back = $g ? SITO_Jalali::from_gregorian( $g[0], $g[1], $g[2] ) : false;
	w_eq( $back, $j, 'J1 round-trip ' . implode( '/', $j ) );
}

$expected = static function ( $gy, $gm, $gd, $h, $m ) {
	return ( new DateTimeImmutable( sprintf( '%04d-%02d-%02d %02d:%02d:00', $gy, $gm, $gd, $h, $m ), new DateTimeZone( 'Asia/Tehran' ) ) )->getTimestamp();
};
$ts_10_30 = SITO_Jalali::to_timestamp( 1405, 10, 10, 10, 30 );
w_eq( $ts_10_30, $expected( 2026, 12, 31, 10, 30 ), 'J1 Asia/Tehran 10:30 timestamp exact' );
w_eq( SITO_Jalali::to_timestamp( 1405, 10, 10, 0, 0 ), $expected( 2026, 12, 31, 0, 0 ), 'J1 midnight Asia/Tehran exact' );
w_eq( SITO_Jalali::to_timestamp( 1405, 10, 10, 23, 59 ), $expected( 2026, 12, 31, 23, 59 ), 'J1 23:59 Asia/Tehran exact' );
w_eq( gmdate( 'Y-m-d H:i', $ts_10_30 ), '2026-12-31 07:00', 'J1 10:30 Tehran is 07:00 UTC (no double conversion)' );
w_eq( SITO_Offer::parse_local( '۱۴۰۵/۱۰/۱۰ ۱۰:۳۰' ), $ts_10_30, 'J1 Persian digit Jalali input parsed' );
w_eq( SITO_Offer::parse_local( '1405/10/10 10:30' ), $ts_10_30, 'J1 ASCII slash Jalali input parsed' );
w_eq( SITO_Offer::parse_local( '1405-10-10T10:30' ), $ts_10_30, 'J1 dashed year 1405 treated as Jalali, not Gregorian' );
w_eq( SITO_Offer::parse_local( '۲۰۲۶-۱۲-۳۱ ۱۰:۳۰' ), $ts_10_30, 'J1 Gregorian input with Persian digits accepted' );
w_eq( SITO_Offer::parse_local( '2026-12-31 10:30' ), $ts_10_30, 'J1 Gregorian input equals Jalali timestamp' );
w_eq( SITO_Offer::parse_local( '1405/10/10 00:00' ), $expected( 2026, 12, 31, 0, 0 ), 'J1 server parse midnight exact' );
w_eq( SITO_Offer::parse_local( '1405/10/10 23:59' ), $expected( 2026, 12, 31, 23, 59 ), 'J1 server parse 23:59 exact' );
foreach ( array( '1404/12/30 10:00', '1405/13/01 10:00', '1405/01/32 10:00', '1405/07/31 10:00', '1405/10/10 24:00', '1405/10/10 10:60', '1405/10/10 25:00', '1605-10-10 10:00', '1405/10/10', 'not-a-date' ) as $bad ) {
	w_eq( SITO_Offer::parse_local( $bad ), 0, 'J1 invalid input rejected: ' . $bad );
}
$old_default = date_default_timezone_get();
date_default_timezone_set( 'America/New_York' );
w_eq( SITO_Offer::parse_local( '1405/10/10 10:30' ), $ts_10_30, 'J1 PHP default timezone does not affect site-timezone conversion' );
date_default_timezone_set( $old_default );
$expected_new_york = ( new DateTimeImmutable( '2026-12-31 10:30:00', new DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
w_ok( $ts_10_30 !== $expected_new_york, 'J1 formulation differs from browser/server New York timezone' );

$filter_broken = function () { return 'BROKEN-FILTERED-DATE'; };
add_filter( 'date_i18n', $filter_broken, 1 );
add_filter( 'pre_option_date_format', $filter_broken, 1 );
add_filter( 'pre_option_time_format', $filter_broken, 1 );
w_eq( SITO_Offer::format_local( $ts_10_30 ), '2026-12-31T10:30', 'J1 SITO_Offer::format_local isolated from date filters' );
w_eq( SITO_Offer::format_gregorian_date( $ts_10_30 ), '2026-12-31', 'J1 machine Gregorian date isolated from date filters' );
w_eq( SITO_Jalali::format_local( $ts_10_30, false ), '1405/10/10 10:30', 'J1 Jalali formatting isolated from date filters' );
remove_filter( 'date_i18n', $filter_broken, 1 );
remove_filter( 'pre_option_date_format', $filter_broken, 1 );
remove_filter( 'pre_option_time_format', $filter_broken, 1 );
$plugin_src = '';
foreach ( glob( SITO_DIR . 'includes/*.php' ) as $file ) {
	$plugin_src .= file_get_contents( $file );
}
w_ok( false === strpos( $plugin_src, 'wp_date(' ) && false === strpos( $plugin_src, 'date_i18n(' ) && false === strpos( $plugin_src, 'mysql2date(' ), 'J1 plugin source has no localized/filterable date formatting calls' );

echo "== J2 Jalali admin display, picker markup, timezone label and exact round-trip ==\n";
$disp = w_simple( 'W103 display offer', 100, 70, array( $alpha ) );
$fixed = SITO_Jalali::to_timestamp( 1403, 10, 10, 10, 30 );
update_post_meta( $disp, SITO_Offer::META_START, $fixed );
update_post_meta( $disp, SITO_Offer::META_END, $fixed + 3600 );
update_post_meta( $disp, SITO_Offer::META_CATEGORY, $gamma );
$GLOBALS['post'] = get_post( $disp );
ob_start();
SITO_Admin::render_fields();
$form = ob_get_clean();
w_ok( false !== strpos( $form, '۱۴۰۳/۱۰/۱۰ ۱۰:۳۰' ), 'J2 stored timestamp displayed as Jalali with Persian digits' );
w_ok( false === strpos( $form, '2025-12-31' ) && false === strpos( $form, '2026-01-01' ), 'J2 stored Gregorian not shown in admin fields' );
w_eq( 2, substr_count( $form, 'data-sito-picker-input' ), 'J2 exactly two scoped picker inputs' );
w_ok( false !== strpos( $form, 'dir="rtl"' ) && false !== strpos( $form, 'data-today-jy=' ), 'J2 picker markup is RTL with server-provided today' );
w_ok( false !== strpos( $form, 'Asia/Tehran' ) && false !== strpos( $form, 'UTC+03:30' ), 'J2 configured site timezone and offset shown' );
w_ok( false === strpos( $form, 'type="datetime-local"' ), 'J2 no native datetime-local field remains' );
w_ok( ! preg_match( '/<input[^>]+type="hidden"[^>]+name="sito_offer_(start|end)"/i', $form ) && false === strpos( $form, 'data-timestamp' ), 'J2 no hidden timestamp input posted from JS' );
w_ok( false !== strpos( $form, 'name="sito_offer_start"' ) && false !== strpos( $form, 'name="sito_offer_end"' ), 'J2 posted field names preserved' );
$seg = preg_match( '/id="sito_offer_start"[^>]*value="([^"]*)"/u', $form, $mm ) ? html_entity_decode( $mm[1], ENT_QUOTES, 'UTF-8' ) : '';
w_eq( SITO_Offer::parse_local( $seg ), $fixed, 'J2 displayed start Jalali parses back to exact timestamp' );
w_ok( false !== strpos( $form, 'Jalali (Solar Hijri)' ), 'J2 calendar type noted near fields' );

$j2 = w_simple( 'W103 admin roundtrip', 100, 70, array( $alpha ) );
$j2s = w_local_ts( 1, '10:30' );
$j2e = w_local_ts( 1, '18:30' );
SITO_Lifecycle::apply_offer( $j2, array( 'start' => $j2s, 'end' => $j2e, 'category' => $gamma ), null );
$GLOBALS['post'] = get_post( $j2 );
ob_start();
SITO_Admin::render_fields();
$j2form = ob_get_clean();
w_ok( false !== strpos( $j2form, SITO_Jalali::format_local( $j2s, true ) ) && false !== strpos( $j2form, SITO_Jalali::format_local( $j2e, true ) ), 'J2 future v1.0.2 offer renders its exact Jalali date/time' );
$j2_old_start = w_pending( SITO_Lifecycle::HOOK_START, $j2 );
$j2_old_exp   = w_pending( SITO_Lifecycle::HOOK_EXPIRE, $j2 );
add_filter( 'date_i18n', $filter_broken, 1 );
$fields = array_merge(
	w_post_fields( $j2, SITO_Offer::format_gregorian_date( $j2s ), SITO_Offer::format_gregorian_date( $j2e ) ),
	w_offer_fields( $j2s, $j2e, $gamma )
);
$errs = w_real_admin_save( $j2, $fields, 'W103 admin roundtrip saved unchanged' );
remove_filter( 'date_i18n', $filter_broken, 1 );
w_eq( $errs, array(), 'J2 real admin save with Jalali fields and simulated date filter has no errors' );
w_eq( get_post_field( 'post_title', $j2 ), 'W103 admin roundtrip saved unchanged', 'J2 unrelated title edit persisted' );
$wj2 = w_fresh( $j2 );
w_eq( array( w_ts( $wj2, 'from' ), w_ts( $wj2, 'to' ) ), array( $j2s, $j2e ), 'J2 exact hour/minute preserved across admin save/display round-trip' );
w_eq( wp_date( 'H:i', w_ts( $wj2, 'from' ) ) . '-' . wp_date( 'H:i', w_ts( $wj2, 'to' ) ), '10:30-18:30', 'J2 site timezone shows 10:30-18:30 after save' );
w_eq( w_pending( SITO_Lifecycle::HOOK_START, $j2 ), $j2_old_start, 'J2 unchanged offer keeps start job' );
w_eq( w_pending( SITO_Lifecycle::HOOK_EXPIRE, $j2 ), $j2_old_exp, 'J2 unchanged offer keeps expire job' );
SITO_Lifecycle::apply_offer( $j2, null, null );

echo "== P1 failed new offer with newly entered unrestricted discount (no prior discount) ==\n";
$p1 = w_simple( 'W103 new failure no prior', 100, '', array( $alpha ) );
$p1s = w_local_ts( 2, '11:15' );
$p1e = w_local_ts( 2, '19:45' );
$block_all = function ( $pre, $timestamp, $hook ) {
	return in_array( $hook, array( SITO_Lifecycle::HOOK_START, SITO_Lifecycle::HOOK_EXPIRE ), true ) ? 0 : $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_all, 5, 3 );
$fields = array_merge(
	w_post_fields( $p1, '', '', 100, 60 ),
	w_offer_fields( $p1s, $p1e, $gamma )
);
$errs = w_real_admin_save( $p1, $fields, 'W103 title persists with failed offer' );
remove_filter( 'pre_as_schedule_single_action', $block_all, 5 );
w_ok( ! empty( $errs ) && false !== strpos( implode( ' ', $errs ), 'Action Scheduler' ), 'P1 scheduling failure surfaced as admin error' );
w_eq( get_post_field( 'post_title', $p1 ), 'W103 title persists with failed offer', 'P1 unrelated title change preserved during rollback' );
$wp1 = w_fresh( $p1 );
w_eq( (string) $wp1->get_regular_price( 'edit' ), '100', 'P1 regular price restored' );
w_eq( (string) $wp1->get_sale_price( 'edit' ), '', 'P1 newly entered sale price rolled back' );
w_price( $wp1->get_price(), 100, 'P1 effective price is regular, not unrestricted 60 discount' );
w_ok( null === $wp1->get_date_on_sale_from( 'edit' ) && null === $wp1->get_date_on_sale_to( 'edit' ), 'P1 native dates cleared/restored empty' );
w_ok( null === SITO_Offer::get_raw( $p1 ), 'P1 no offer config left' );
w_ok( ! w_has_cat( $p1, $gamma ) && w_has_cat( $p1, $alpha ), 'P1 promo category absent, original category kept' );
w_eq( w_pending_total( $p1 ), 0, 'P1 no pending jobs left' );
$cart1 = w_cart_state( $p1 );
w_ok( null !== $cart1, 'P1 cart available for price verification' );
if ( $cart1 ) {
	w_price( $cart1['item_price'], 100, 'P1 cart item price after rollback 100' );
	w_price( $cart1['contents'], 100, 'P1 cart subtotal after rollback 100' );
	w_price( $cart1['total'], 100, 'P1 cart/checkout total after rollback 100' );
	w_price( $cart1['display'], 100, 'P1 displayed purchasable price after rollback 100' );
}

echo "== P2 failed new offer with existing ordinary discount and start/expire failure variants ==\n";
$p2 = w_simple( 'W103 new failure ordinary discount', 100, 80, array( $alpha ) );
$block_expire = function ( $pre, $timestamp, $hook ) {
	return SITO_Lifecycle::HOOK_EXPIRE === $hook ? 0 : $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_expire, 5, 3 );
$fields = array_merge(
	w_post_fields( $p2, '', '', 100, 60 ),
	w_offer_fields( $p1s, $p1e, $gamma )
);
$errs = w_real_admin_save( $p2, $fields );
remove_filter( 'pre_as_schedule_single_action', $block_expire, 5 );
w_ok( ! empty( $errs ), 'P2 expire-job failure reports error' );
$wp2 = w_fresh( $p2 );
w_eq( (string) $wp2->get_sale_price( 'edit' ), '80', 'P2 previous ordinary discount sale price restored (not new 60)' );
w_price( $wp2->get_price(), 80, 'P2 previous ordinary effective discount restored' );
w_ok( null === SITO_Offer::get_raw( $p2 ) && ! w_has_cat( $p2, $gamma ) && 0 === w_pending_total( $p2 ), 'P2 no offer/category/jobs left' );
$cart2 = w_cart_state( $p2 );
if ( $cart2 ) {
	w_price( $cart2['item_price'], 80, 'P2 cart item price restored to prior ordinary discount' );
	w_price( $cart2['contents'], 80, 'P2 cart subtotal restored to prior ordinary discount' );
	w_price( $cart2['total'], 80, 'P2 cart total restored to prior ordinary discount' );
	w_price( $cart2['display'], 80, 'P2 displayed price restored to prior ordinary discount' );
}

$p2b = w_simple( 'W103 start failure no prior', 100, '', array( $alpha ) );
$block_start = function ( $pre, $timestamp, $hook ) {
	return SITO_Lifecycle::HOOK_START === $hook ? 0 : $pre;
};
add_filter( 'pre_as_schedule_single_action', $block_start, 5, 3 );
$fields = array_merge(
	w_post_fields( $p2b, '', '', 100, 60 ),
	w_offer_fields( $p1s, $p1e, $gamma )
);
$errs = w_real_admin_save( $p2b, $fields );
remove_filter( 'pre_as_schedule_single_action', $block_start, 5 );
w_ok( ! empty( $errs ), 'P2b start-job failure reports error' );
$wp2b = w_fresh( $p2b );
w_eq( (string) $wp2b->get_sale_price( 'edit' ), '', 'P2b start failure rolls back newly entered sale price' );
w_price( $wp2b->get_price(), 100, 'P2b effective price 100 after start failure rollback' );
w_eq( w_pending_total( $p2b ), 0, 'P2b no pending jobs after start failure rollback' );

echo "== P3 failed modification of existing active offer restores previous pricing/schedule/jobs ==\n";
$p3 = w_simple( 'W103 modify failure', 100, 70, array( $alpha ) );
$p3s = time() - 1800;
$p3e = time() + 5400;
SITO_Lifecycle::apply_offer( $p3, array( 'start' => $p3s, 'end' => $p3e, 'category' => $gamma ), null );
$p3_old_start_jobs = w_pending( SITO_Lifecycle::HOOK_START, $p3 );
$p3_old_exp_jobs   = w_pending( SITO_Lifecycle::HOOK_EXPIRE, $p3 );
$p3ns = w_local_ts( 3, '11:15' );
$p3ne = w_local_ts( 3, '19:45' );
$fail_new_only = function ( $pre, $timestamp, $hook ) use ( $p3ns, $p3ne ) {
	if ( in_array( $hook, array( SITO_Lifecycle::HOOK_START, SITO_Lifecycle::HOOK_EXPIRE ), true ) && ( (int) $timestamp === $p3ns || (int) $timestamp === $p3ne ) ) {
		return 0;
	}
	return $pre;
};
add_filter( 'pre_as_schedule_single_action', $fail_new_only, 5, 3 );
$fields = array_merge(
	w_post_fields( $p3, SITO_Offer::format_gregorian_date( $p3s ), SITO_Offer::format_gregorian_date( $p3e ), 100, 60 ),
	w_offer_fields( $p3ns, $p3ne, $delta )
);
$errs = w_real_admin_save( $p3, $fields, 'W103 modify failure title kept' );
remove_filter( 'pre_as_schedule_single_action', $fail_new_only, 5 );
w_ok( ! empty( $errs ), 'P3 failed modification reports error' );
$wp3 = w_fresh( $p3 );
w_eq( (int) get_post_meta( $p3, SITO_Offer::META_START, true ), $p3s, 'P3 previous start config restored' );
w_eq( (int) get_post_meta( $p3, SITO_Offer::META_END, true ), $p3e, 'P3 previous end config restored' );
w_eq( (int) get_post_meta( $p3, SITO_Offer::META_CATEGORY, true ), $gamma, 'P3 previous category config restored' );
w_eq( array( w_ts( $wp3, 'from' ), w_ts( $wp3, 'to' ) ), array( $p3s, $p3e ), 'P3 previous native schedule restored' );
w_eq( (string) $wp3->get_sale_price( 'edit' ), '70', 'P3 previous sale price restored (new 60 not left as ordinary discount)' );
w_price( $wp3->get_price(), 70, 'P3 previous effective offer price restored' );
w_ok( w_has_cat( $p3, $gamma ) && ! w_has_cat( $p3, $delta ), 'P3 previous category kept, failed new category absent' );
w_eq( w_pending( SITO_Lifecycle::HOOK_START, $p3 ), $p3_old_start_jobs, 'P3 previous start job restored' );
w_eq( w_pending( SITO_Lifecycle::HOOK_EXPIRE, $p3 ), $p3_old_exp_jobs, 'P3 previous expire job restored' );
w_eq( get_post_field( 'post_title', $p3 ), 'W103 modify failure title kept', 'P3 unrelated title change kept' );
$cart3 = w_cart_state( $p3 );
if ( $cart3 ) {
	w_price( $cart3['item_price'], 70, 'P3 cart item price previous offer 70' );
	w_price( $cart3['contents'], 70, 'P3 cart subtotal previous offer 70' );
	w_price( $cart3['total'], 70, 'P3 cart total previous offer 70' );
	w_price( $cart3['display'], 70, 'P3 displayed price previous offer 70' );
}
SITO_Lifecycle::apply_offer( $p3, null, null );

echo "== P4 variable offer scheduling failure restores variation prices/dates and parent price sync ==\n";
$var = w_variable( 'W103 variable rollback', array( $alpha ) );
$v1  = w_variation( $var, 100, 70 );
$v2  = w_variation( $var, 120, 80 );
$vs  = time() - 1800;
$ve  = time() + 5400;
$r = SITO_Lifecycle::apply_offer( $var, array( 'start' => $vs, 'end' => $ve, 'category' => $gamma ), null );
w_ok( ! is_wp_error( $r ) && empty( $r['schedule_error'] ), 'P4 precondition variable active offer applied' );
w_ok( w_has_cat( $var, $gamma ), 'P4 precondition parent category assigned' );
$var_old_exp = w_pending( SITO_Lifecycle::HOOK_EXPIRE, $var );

// Change variation prices through the real variations AJAX handler in the same request, then save parent with a failing offer change.
$var_payload = w_variation_fields(
	$var,
	array( $v1, $v2 ),
	array( $v1 => 100, $v2 => 120 ),
	array( $v1 => 50, $v2 => 60 ),
	array(
		$v1 => array( 'from' => SITO_Offer::format_gregorian_date( $vs ), 'to' => SITO_Offer::format_gregorian_date( $ve ) ),
		$v2 => array( 'from' => SITO_Offer::format_gregorian_date( $vs ), 'to' => SITO_Offer::format_gregorian_date( $ve ) ),
	)
);
$_POST = $_REQUEST = $var_payload;
WC_Admin_Meta_Boxes::$meta_box_errors = array();
WC_Meta_Box_Product_Data::save_variations( $var, get_post( $var ) );
w_eq( WC_Admin_Meta_Boxes::$meta_box_errors, array(), 'P4 variation price edit precondition saved without error' );
$v1_changed = w_fresh( $v1 );
$v2_changed = w_fresh( $v2 );
w_eq( (string) $v1_changed->get_sale_price( 'edit' ), '50', 'P4 precondition variation 1 price changed to 50' );
w_eq( (string) $v2_changed->get_sale_price( 'edit' ), '60', 'P4 precondition variation 2 price changed to 60' );

$vns = w_local_ts( 3, '11:15' );
$vne = w_local_ts( 3, '19:45' );
$fail_var_new = function ( $pre, $timestamp, $hook ) use ( $vns, $vne ) {
	if ( in_array( $hook, array( SITO_Lifecycle::HOOK_START, SITO_Lifecycle::HOOK_EXPIRE ), true ) && ( (int) $timestamp === $vns || (int) $timestamp === $vne ) ) {
		return 0;
	}
	return $pre;
};
add_filter( 'pre_as_schedule_single_action', $fail_var_new, 5, 3 );
$fields = array_merge(
	w_post_fields( $var, '', '' ),
	w_offer_fields( $vns, $vne, $delta )
);
$errs = w_real_admin_save( $var, $fields, 'W103 variable failure title kept' );
remove_filter( 'pre_as_schedule_single_action', $fail_var_new, 5 );
w_ok( ! empty( $errs ), 'P4 variable scheduling failure reports admin error' );
w_eq( (int) get_post_meta( $var, SITO_Offer::META_START, true ), $vs, 'P4 previous variable start config restored' );
w_eq( (int) get_post_meta( $var, SITO_Offer::META_END, true ), $ve, 'P4 previous variable end config restored' );
w_eq( (int) get_post_meta( $var, SITO_Offer::META_CATEGORY, true ), $gamma, 'P4 previous variable category config restored' );
foreach ( array( $v1 => array( '70', 100 ), $v2 => array( '80', 120 ) ) as $vid => $expected_pair ) {
	$wv = w_fresh( $vid );
	w_eq( (string) $wv->get_sale_price( 'edit' ), $expected_pair[0], "P4 variation {$vid} sale price restored" );
	w_eq( (string) $wv->get_regular_price( 'edit' ), (string) $expected_pair[1], "P4 variation {$vid} regular price kept" );
	w_eq( array( w_ts( $wv, 'from' ), w_ts( $wv, 'to' ) ), array( $vs, $ve ), "P4 variation {$vid} exact dates restored" );
	w_eq( get_post_meta( $vid, SITO_Lifecycle::META_SCHEDULE, true ), array( 'from' => $vs, 'to' => $ve ), "P4 variation {$vid} ownership restored" );
	w_eq( (int) get_post_meta( $vid, SITO_Lifecycle::META_APPLIED, true ), $var, "P4 variation {$vid} applied parent restored" );
}
$wvar = w_fresh( $var );
w_price( $wvar->get_price(), 70, 'P4 parent effective price synced back to 70' );
$prices = $wvar->get_variation_prices( true );
w_ok( isset( $prices['price'][ $v1 ], $prices['price'][ $v2 ] ), 'P4 parent variation price map populated' );
if ( isset( $prices['price'][ $v1 ], $prices['price'][ $v2 ] ) ) {
	w_price( $prices['price'][ $v1 ], 70, 'P4 parent price map variation 1 restored to 70' );
	w_price( $prices['price'][ $v2 ], 80, 'P4 parent price map variation 2 restored to 80' );
}
w_ok( w_has_cat( $var, $gamma ) && ! w_has_cat( $var, $delta ), 'P4 parent previous category kept, failed category absent' );
w_eq( w_pending( SITO_Lifecycle::HOOK_EXPIRE, $var ), $var_old_exp, 'P4 previous parent expire job restored' );
w_eq( get_post_field( 'post_title', $var ), 'W103 variable failure title kept', 'P4 unrelated variable parent title kept' );
$var_cart = w_cart_state( $var, $v1 );
w_ok( null !== $var_cart && $var_cart['contents'] > 0, 'P4 variable cart available for price verification' );
if ( $var_cart && $var_cart['contents'] > 0 ) {
	w_price( $var_cart['item_price'], 70, 'P4 variable cart item price restored to 70' );
	w_price( $var_cart['contents'], 70, 'P4 variable cart subtotal restored to 70' );
	w_price( $var_cart['total'], 70, 'P4 variable cart total restored to 70' );
}
SITO_Lifecycle::apply_offer( $var, null, null );

echo "== C1 server-time endpoint, localized config and Persian digit markup ==\n";
w_ok( false !== has_action( 'wp_ajax_sito_countdown_time', array( 'SITO_Frontend', 'ajax_server_time' ) ), 'C1 AJAX action registered for logged-in users' );
w_ok( false !== has_action( 'wp_ajax_nopriv_sito_countdown_time', array( 'SITO_Frontend', 'ajax_server_time' ) ), 'C1 AJAX action registered for visitors' );
SITO_Frontend::register_assets();
$script_data = wp_scripts()->get_data( 'sito-countdown', 'data' );
w_ok( is_string( $script_data ) && false !== strpos( $script_data, 'SitoCountdownConfig' ) && false !== strpos( $script_data, 'sito_countdown_time' ) && false !== strpos( $script_data, 'admin-ajax.php' ), 'C1 countdown script localized with ajaxUrl/action' );
// The endpoint ends with wp_send_json() -> die in CLI, so its live output is verified
// in a separate process by sito-ajax-probe.php; here we verify registration and source.
$src = file_get_contents( SITO_DIR . 'includes/class-sito-frontend.php' );
w_ok( false !== strpos( $src, 'no-store' ) && false !== strpos( $src, 'nocache_headers' ), 'C1 endpoint sends non-cacheable headers' );
$now = time();
$html_persian = SITO_Frontend::get_markup( array( 'start' => $now - 10, 'end' => $now + 90061, 'persian_digits' => true ) );
w_ok( false !== strpos( $html_persian, 'data-sito-persian-digits="1"' ), 'C1 Persian digits markup flag emitted' );
w_ok( false !== strpos( $html_persian, 'data-sito-unit="days">۰۱<' ) && false !== strpos( $html_persian, 'data-sito-unit="hours">۰۱<' ), 'C1 initial countdown numbers use Persian digits' );
$html_ascii = SITO_Frontend::get_markup( array( 'start' => $now - 10, 'end' => $now + 90061 ) );
w_ok( false === strpos( $html_ascii, 'data-sito-persian-digits' ) && false !== strpos( $html_ascii, 'data-sito-unit="days">01<' ), 'C1 default countdown keeps ASCII digits without extra attribute' );
$html_persian_off = SITO_Frontend::get_markup( array( 'start' => $now - 10, 'end' => $now + 90061, 'persian_digits' => 'no' ) );
w_ok( false === strpos( $html_persian_off, 'data-sito-persian-digits' ), 'C1 persian_digits=no treated as off' );

echo "\nRESULT pass={$GLOBALS['w103']['pass']} fail={$GLOBALS['w103']['fail']}\n";
if ( $GLOBALS['w103']['fail'] > 0 ) {
	echo "FAILURES:\n" . implode( "\n", $GLOBALS['w103']['fails'] ) . "\n";
	exit( 1 );
}
